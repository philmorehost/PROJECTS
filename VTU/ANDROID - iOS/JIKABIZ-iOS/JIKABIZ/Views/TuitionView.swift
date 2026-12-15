import SwiftUI

@MainActor
struct TuitionView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var universities: [String] = []
    @State private var selectedQuickUniversity = ""
    @State private var university = ""
    @State private var feeTypes: [String] = [
        "Tuition Fee",
        "Accommodation / Housing",
        "Application / Acceptance Deposit",
        "Health Insurance / Student Levy"
    ]
    @State private var selectedFeeType = "Tuition Fee"
    @State private var settlementCurrencies: [String] = ["USD", "NGN", "GHS", "USDC"]
    @State private var selectedSettlementCurrency = "USD"
    @State private var balances: [String: Double] = [:]

    @State private var studentName = ""
    @State private var studentId = ""
    @State private var amountUsd = ""
    @State private var pin = ""
    @State private var routeSnapshot = ""
    @State private var requestKey = ""
    @State private var providerInfo = "Loading institutions..."
    @State private var routingAvailable = false
    @State private var kycRequired = false
    @State private var pinRequired = true
    @State private var isLoading = false
    @State private var isSubmitting = false
    @State private var message = ""
    @State private var isSuccess = false
    @State private var requests: [[String: Any]] = []

    var body: some View {
        Form {
            if kycRequired {
                Section {
                    Text("KYC verification is required before submitting tuition payments.")
                        .font(.subheadline)
                        .foregroundColor(.orange)
                    NavigationLink("Complete KYC Verification", destination: KYCView())
                        .foregroundColor(brandTheme.ink)
                }
            }

            Section(header: Text("Tuition Settlement Wallets")) {
                ScrollView(.horizontal, showsIndicators: false) {
                    HStack(spacing: 10) {
                        ForEach(["NGN", "USD", "GHS", "USDC"], id: \.self) { cur in
                            VStack(alignment: .leading, spacing: 4) {
                                Text(cur).font(.caption2).foregroundColor(.secondary)
                                Text(String(format: "%.2f", balances[cur] ?? 0.0))
                                    .font(.subheadline.bold())
                            }
                            .padding(.horizontal, 12)
                            .padding(.vertical, 8)
                            .background(brandTheme.surface)
                            .cornerRadius(10)
                        }
                    }
                    .padding(.vertical, 4)
                }
            }

            Section(header: Text("Institution & Student Details"), footer: Text(providerInfo)) {
                if !universities.isEmpty {
                    Picker("University / Institution", selection: $selectedQuickUniversity) {
                        Text("Other Institution (Type Below)").tag("")
                        ForEach(universities, id: \.self) { uni in
                            Text(uni).tag(uni)
                        }
                    }
                    .onChange(of: selectedQuickUniversity) { chosen in
                        if !chosen.isEmpty { university = chosen }
                    }
                }
                if selectedQuickUniversity.isEmpty {
                    TextField("Institution Name", text: $university)
                }
                Picker("Fee Category", selection: $selectedFeeType) {
                    ForEach(feeTypes, id: \.self) { ft in Text(ft).tag(ft) }
                }
                Picker("Settlement Wallet", selection: $selectedSettlementCurrency) {
                    ForEach(settlementCurrencies, id: \.self) { cur in Text(cur).tag(cur) }
                }
                TextField("Student Full Name", text: $studentName)
                TextField("Student ID / Matric No.", text: $studentId)
                TextField("Tuition Amount (USD Equivalent)", text: $amountUsd)
                    .keyboardType(.decimalPad)
                if pinRequired {
                    SecureField("4-digit Transaction PIN", text: $pin)
                        .keyboardType(.numberPad)
                }
            }

            Section {
                Button(action: submit) {
                    if isSubmitting {
                        ProgressView().frame(maxWidth: .infinity)
                    } else {
                        Text("Submit Tuition Request")
                            .bold()
                            .frame(maxWidth: .infinity)
                            .foregroundColor(brandTheme.onPrimary)
                    }
                }
                .listRowBackground(brandTheme.primary)
                .disabled(!routingAvailable || kycRequired || isSubmitting)
            }

            if !message.isEmpty {
                Section {
                    Text(message).foregroundColor(isSuccess ? .green : .red)
                }
            }

            Section(header: Text("My Tuition Requests")) {
                if requests.isEmpty {
                    Text("No tuition requests yet.").font(.caption).foregroundColor(.secondary)
                } else {
                    ForEach(Array(requests.enumerated()), id: \.offset) { _, row in
                        VStack(alignment: .leading, spacing: 4) {
                            Text("\(row["reference"] as? String ?? "") · \((row["status"] as? String ?? "pending").uppercased())")
                                .font(.subheadline).bold()
                            Text(row["summary"] as? String ?? "")
                                .font(.caption)
                            Text(row["created_at"] as? String ?? "")
                                .font(.caption2).foregroundColor(.secondary)
                        }
                        .padding(.vertical, 2)
                    }
                }
            }
        }
        .navigationTitle("Pay Tuition Worldwide")
        .onAppear(perform: loadInfo)
        .blockingProgress(isVisible: isLoading, message: "Loading tuition service...")
    }

    private func loadInfo() {
        isLoading = true
        AppNetworkService.shared.requestObject("tuition.php", params: ["action": "info"]) { result in
            isLoading = false
            switch result {
            case .success(let body):
                guard body["status"] as? String == "success" else {
                    providerInfo = body["message"] as? String ?? "Tuition service unavailable."
                    routingAvailable = false
                    return
                }
                routeSnapshot = body["route_snapshot"] as? String ?? ""
                requestKey = body["request_key"] as? String ?? ""
                kycRequired = (body["kyc_required"] as? Bool) ?? false
                pinRequired = (body["pin_required"] as? Bool) ?? true
                routingAvailable = (body["routing_available"] as? Bool) ?? false
                let subNote = body["sub_note"] as? String ?? ""
                providerInfo = routingAvailable
                    ? (subNote.isEmpty ? "Pay university tuition & accommodation directly." : subNote)
                    : "Tuition payment routing is temporarily unavailable."

                if let rawBal = body["balances"] as? [String: Any] {
                    var parsed: [String: Double] = [:]
                    for (k, v) in rawBal {
                        parsed[k] = MobileReceipt.number(v) ?? 0.0
                    }
                    balances = parsed
                }

                if let uniRaw = body["universities"] as? [[String: Any]] {
                    universities = uniRaw.compactMap { row in
                        guard let name = row["name"] as? String, !name.isEmpty else { return nil }
                        let country = row["country"] as? String ?? ""
                        return country.isEmpty ? name : "\(name) (\(country))"
                    }
                } else if let strUnis = body["universities"] as? [String] {
                    universities = strUnis
                }

                if let ft = body["fee_types"] as? [String], !ft.isEmpty {
                    feeTypes = ft
                    if !feeTypes.contains(selectedFeeType) { selectedFeeType = feeTypes.first ?? "Tuition Fee" }
                }
                if let sc = body["settlement_currencies"] as? [String], !sc.isEmpty {
                    settlementCurrencies = sc
                    if !settlementCurrencies.contains(selectedSettlementCurrency) {
                        selectedSettlementCurrency = settlementCurrencies.first ?? "USD"
                    }
                }
                requests = body["requests"] as? [[String: Any]] ?? []
            case .failure:
                providerInfo = "Unable to connect. Please try again."
                routingAvailable = false
            }
        }
    }

    private func submit() {
        let chosen = selectedQuickUniversity.isEmpty ? university : selectedQuickUniversity
        let uni = chosen.trimmingCharacters(in: .whitespacesAndNewlines)
        let sName = studentName.trimmingCharacters(in: .whitespacesAndNewlines)
        let sId = studentId.trimmingCharacters(in: .whitespacesAndNewlines)
        guard let amt = Double(amountUsd.trimmingCharacters(in: .whitespaces)), amt >= 1 else {
            isSuccess = false; message = "Enter a valid tuition amount ($1+ USD)."
            return
        }
        guard !uni.isEmpty, !sName.isEmpty, !sId.isEmpty else {
            isSuccess = false; message = "Enter institution, student name, and student ID."
            return
        }
        if pinRequired && pin.trimmingCharacters(in: .whitespaces).count != 4 {
            isSuccess = false; message = "Enter your 4-digit Transaction PIN."
            return
        }

        isSubmitting = true
        message = ""
        var params: [String: Any] = [
            "action": "submit",
            "route_snapshot": routeSnapshot,
            "request_key": requestKey,
            "university": uni,
            "fee_type": selectedFeeType,
            "settlement_currency": selectedSettlementCurrency,
            "student_name": sName,
            "student_id": sId,
            "amount_usd": amt
        ]
        if !pin.isEmpty { params["pin"] = pin }

        AppNetworkService.shared.requestObject("tuition.php", params: params) { result in
            isSubmitting = false
            pin = ""
            switch result {
            case .success(let body):
                if body["status"] as? String == "success" {
                    isSuccess = true
                    message = body["message"] as? String ?? "Tuition request received."
                    requestKey = body["request_key"] as? String ?? requestKey
                    requests = body["requests"] as? [[String: Any]] ?? requests
                    studentName = ""; studentId = ""; amountUsd = ""
                } else {
                    isSuccess = false
                    message = body["message"] as? String ?? "Tuition submission failed."
                    if body["code"] as? String == "ROUTE_CHANGED" { loadInfo() }
                }
            case .failure:
                isSuccess = false
                message = "Network error. Retry safely without changing fields."
            }
        }
    }
}
