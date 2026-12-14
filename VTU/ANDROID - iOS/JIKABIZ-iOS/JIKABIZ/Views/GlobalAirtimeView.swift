import SwiftUI

@MainActor
struct GlobalAirtimeView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared

    @State private var allCountries: [[String: Any]] = []
    @State private var countrySearch = ""
    @State private var selectedCountryCode = ""
    @State private var operators: [[String: Any]] = []
    @State private var selectedOperatorId = ""
    @State private var packages: [[String: Any]] = []
    @State private var selectedPackageIndex = 0
    @State private var customSendAmount = ""
    @State private var phone = ""
    @State private var lastAutoPrefix = ""
    @State private var pin = ""

    @State private var quotePayNgn: Double = 0
    @State private var quoteFaceNgn: Double = 0
    @State private var quoteDiscountPct: Double = 0
    @State private var quoteTier = "personal"
    @State private var hasQuote = false

    @State private var routeSnapshot = ""
    @State private var requestKey = ""
    @State private var coverageInfo = "Loading Global Airtime..."
    @State private var discountBadge = ""
    @State private var kycRequired = false
    @State private var pinRequired = true
    @State private var isLoading = false
    @State private var isSubmitting = false
    @State private var message = ""
    @State private var isSuccess = false
    @State private var requests: [[String: Any]] = []

    private var filteredCountries: [[String: Any]] {
        let q = countrySearch.trimmingCharacters(in: .whitespacesAndNewlines)
            .lowercased()
            .replacingOccurrences(of: "+", with: "")
        if q.isEmpty { return allCountries }
        return allCountries.filter { c in
            let name = (c["name"] as? String ?? "").lowercased()
            let code = (c["code"] as? String ?? "").lowercased()
            let prefix = (c["prefix"] as? String ?? "").lowercased()
            return name.contains(q) || code.contains(q) || prefix.contains(q)
        }
    }

    private var selectedCountry: [String: Any]? {
        filteredCountries.first(where: { ($0["code"] as? String) == selectedCountryCode }) ?? filteredCountries.first
    }

    private var selectedOperator: [String: Any]? {
        operators.first(where: { ($0["id"] as? String) == selectedOperatorId }) ?? operators.first
    }

    private var selectedPackage: [String: Any]? {
        guard selectedPackageIndex >= 0, selectedPackageIndex < packages.count else { return nil }
        return packages[selectedPackageIndex]
    }

    private func asDouble(_ val: Any?, default def: Double = 0) -> Double {
        if let n = val as? NSNumber { return n.doubleValue }
        if let s = val as? String, let d = Double(s) { return d }
        return def
    }

    private func formatNaira(_ amount: Double) -> String {
        let f = NumberFormatter()
        f.numberStyle = .decimal
        f.minimumFractionDigits = 2
        f.maximumFractionDigits = 2
        return "₦" + (f.string(from: NSNumber(value: amount)) ?? String(format: "%.2f", amount))
    }

    var body: some View {
        Form {
            if kycRequired {
                Section {
                    Text("KYC verification is required before sending Global Airtime.")
                        .font(.subheadline)
                        .foregroundColor(.orange)
                    NavigationLink("Complete KYC Verification", destination: KYCView())
                        .foregroundColor(brandTheme.ink)
                }
            }

            Section(header: Text("Destination & Package"), footer: VStack(alignment: .leading, spacing: 2) {
                Text(coverageInfo)
                if !discountBadge.isEmpty {
                    Text(discountBadge).foregroundColor(.green).bold()
                }
            }) {
                TextField("Search Country or Dial Code (e.g. Ghana, +44)", text: $countrySearch)
                    .autocapitalization(.none)
                    .onChange(of: countrySearch) { _ in
                        if let first = filteredCountries.first,
                           let code = first["code"] as? String,
                           !filteredCountries.contains(where: { ($0["code"] as? String) == selectedCountryCode }) {
                            selectedCountryCode = code
                        }
                    }

                if !filteredCountries.isEmpty {
                    Picker("Country", selection: $selectedCountryCode) {
                        ForEach(Array(filteredCountries.enumerated()), id: \.offset) { _, c in
                            let emoji = c["emoji"] as? String ?? ""
                            let name = c["name"] as? String ?? ""
                            let prefix = c["prefix"] as? String ?? ""
                            let code = c["code"] as? String ?? ""
                            let pfx = prefix.isEmpty ? "" : " (+\(prefix))"
                            Text("\(emoji) \(name)\(pfx)".trimmingCharacters(in: .whitespaces)).tag(code)
                        }
                    }
                    .onChange(of: selectedCountryCode) { code in
                        applyPrefixAndLoadOperators(countryCode: code)
                    }
                }

                if !operators.isEmpty {
                    Picker("Network", selection: $selectedOperatorId) {
                        ForEach(Array(operators.enumerated()), id: \.offset) { _, op in
                            let oid = op["id"] as? String ?? ""
                            let oname = op["name"] as? String ?? "Operator"
                            Text(oname).tag(oid)
                        }
                    }
                    .onChange(of: selectedOperatorId) { oid in
                        if !selectedCountryCode.isEmpty && !oid.isEmpty {
                            loadProducts(countryCode: selectedCountryCode, operatorKey: oid)
                        }
                    }
                }

                if !packages.isEmpty {
                    Picker("Package", selection: $selectedPackageIndex) {
                        ForEach(0..<packages.count, id: \.self) { idx in
                            let p = packages[idx]
                            let name = p["name"] as? String ?? "Package"
                            let type = p["type"] as? String ?? "fixed"
                            if type == "range" {
                                Text(name).tag(idx)
                            } else {
                                let q = p["quote"] as? [String: Any] ?? [:]
                                let ngn = asDouble(q["user_ngn"])
                                Text("\(name) · \(formatNaira(ngn))").tag(idx)
                            }
                        }
                    }
                    .onChange(of: selectedPackageIndex) { _ in
                        handlePackageSelected()
                    }
                }

                if let pkg = selectedPackage, (pkg["type"] as? String) == "range" {
                    let minS = asDouble(pkg["min_send"], default: 1)
                    let maxS = asDouble(pkg["max_send"], default: 500)
                    let cur = pkg["send_currency"] as? String ?? "USD"
                    TextField("Custom Amount (\(cur))", text: $customSendAmount)
                        .keyboardType(.decimalPad)
                        .onChange(of: customSendAmount) { _ in
                            refreshRangeQuote()
                        }
                    Text("Allowed range: \(String(format: "%.2f", minS)) – \(String(format: "%.2f", maxS)) \(cur)")
                        .font(.caption)
                        .foregroundColor(.secondary)
                }

                TextField("Recipient International Phone (e.g. 233241234567)", text: $phone)
                    .keyboardType(.phonePad)

                if pinRequired {
                    SecureField("4-digit Transaction PIN", text: $pin)
                        .keyboardType(.numberPad)
                }
            }

            if hasQuote {
                Section(header: Text("Wallet Debit Quote")) {
                    VStack(alignment: .leading, spacing: 4) {
                        Text(formatNaira(quotePayNgn))
                            .font(.title2).bold()
                        Text("Standard Value: \(formatNaira(quoteFaceNgn))")
                            .font(.caption).foregroundColor(.secondary)
                        Text(quoteDiscountPct > 0
                             ? "Includes \(String(format: "%.2f", quoteDiscountPct))% \(quoteTier.capitalized) discount"
                             : "\(quoteTier.capitalized) tier rate")
                            .font(.caption).foregroundColor(.blue)
                    }
                    .padding(.vertical, 2)
                }
            }

            Section {
                Button(action: submit) {
                    if isSubmitting {
                        ProgressView().frame(maxWidth: .infinity)
                    } else {
                        Text("Send Global Airtime")
                            .bold()
                            .frame(maxWidth: .infinity)
                            .foregroundColor(brandTheme.onPrimary)
                    }
                }
                .listRowBackground(brandTheme.primary)
                .disabled(selectedPackage == nil || kycRequired || isSubmitting)
            }

            if !message.isEmpty {
                Section {
                    Text(message).foregroundColor(isSuccess ? .green : .red)
                }
            }

            Section(header: Text("Recent Global Airtime Orders")) {
                if requests.isEmpty {
                    Text("No Global Airtime orders yet.").font(.caption).foregroundColor(.secondary)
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
        .navigationTitle("Global Airtime")
        .onAppear(perform: loadInfo)
        .blockingProgress(isVisible: isLoading, message: "Loading Global Airtime...")
    }

    private func loadInfo() {
        isLoading = true
        AppNetworkService.shared.requestObject("global-airtime.php", params: ["action": "info"]) { result in
            isLoading = false
            switch result {
            case .success(let body):
                guard body["status"] as? String == "success" else {
                    coverageInfo = body["message"] as? String ?? "Global Airtime is unavailable right now."
                    return
                }
                routeSnapshot = body["route_snapshot"] as? String ?? ""
                requestKey = body["request_key"] as? String ?? ""
                kycRequired = (body["kyc_required"] as? Bool) ?? false
                pinRequired = (body["pin_required"] as? Bool) ?? true
                coverageInfo = body["coverage"] as? String ?? "Send airtime to 170+ countries in Naira."
                discountBadge = body["discount_label"] as? String ?? ""
                requests = body["requests"] as? [[String: Any]] ?? []
                allCountries = body["countries"] as? [[String: Any]] ?? []

                if let err = body["countries_error"] as? String, !err.isEmpty, allCountries.isEmpty {
                    coverageInfo = err
                }
                if let first = allCountries.first, let code = first["code"] as? String {
                    selectedCountryCode = code
                }
            case .failure:
                coverageInfo = "Unable to connect. Please try again."
            }
        }
    }

    private func applyPrefixAndLoadOperators(countryCode: String) {
        guard !countryCode.isEmpty else { return }
        if let c = allCountries.first(where: { ($0["code"] as? String) == countryCode }) {
            let pfx = c["prefix"] as? String ?? ""
            let trimmed = phone.trimmingCharacters(in: .whitespacesAndNewlines)
            if !pfx.isEmpty && (trimmed.isEmpty || trimmed == lastAutoPrefix) {
                phone = pfx
                lastAutoPrefix = pfx
            }
        }
        loadOperators(countryCode: countryCode)
    }

    private func loadOperators(countryCode: String) {
        operators = []
        selectedOperatorId = ""
        packages = []
        hasQuote = false
        AppNetworkService.shared.requestObject("global-airtime.php", params: [
            "action": "operators",
            "country": countryCode
        ]) { result in
            if case .success(let body) = result, body["status"] as? String == "success" {
                let ops = body["operators"] as? [[String: Any]] ?? []
                operators = ops
                if let firstId = ops.first?["id"] as? String {
                    selectedOperatorId = firstId
                }
            }
        }
    }

    private func loadProducts(countryCode: String, operatorKey: String) {
        packages = []
        hasQuote = false
        AppNetworkService.shared.requestObject("global-airtime.php", params: [
            "action": "products",
            "country": countryCode,
            "operator": operatorKey
        ]) { result in
            if case .success(let body) = result, body["status"] as? String == "success" {
                packages = body["packages"] as? [[String: Any]] ?? []
                selectedPackageIndex = 0
                handlePackageSelected()
            }
        }
    }

    private func handlePackageSelected() {
        guard let pkg = selectedPackage else {
            hasQuote = false
            return
        }
        if (pkg["type"] as? String) == "range" {
            let minS = asDouble(pkg["min_send"], default: 1)
            if customSendAmount.trimmingCharacters(in: .whitespaces).isEmpty {
                customSendAmount = String(format: "%.2f", minS)
            }
            refreshRangeQuote()
        } else {
            applyQuote(pkg["quote"] as? [String: Any] ?? [:])
        }
    }

    private func refreshRangeQuote() {
        guard let pkg = selectedPackage, (pkg["type"] as? String) == "range" else { return }
        guard let amt = Double(customSendAmount.trimmingCharacters(in: .whitespaces)), amt > 0 else {
            hasQuote = false
            return
        }
        let unitRate = asDouble(pkg["unit_ngn_rate"], default: 1)
        let faceNgn = amt * unitRate
        var params: [String: Any] = ["action": "quote", "face_ngn": faceNgn]
        if let comm = pkg["live_commission_pct"] {
            params["live_commission"] = comm
        }
        AppNetworkService.shared.requestObject("global-airtime.php", params: params) { result in
            if case .success(let body) = result,
               body["status"] as? String == "success",
               let q = body["quote"] as? [String: Any] {
                applyQuote(q)
            }
        }
    }

    private func applyQuote(_ q: [String: Any]) {
        quotePayNgn = asDouble(q["user_ngn"])
        quoteFaceNgn = asDouble(q["face_ngn"])
        quoteDiscountPct = asDouble(q["user_discount_pct"])
        quoteTier = q["user_tier"] as? String ?? "personal"
        hasQuote = quotePayNgn > 0
    }

    private func submit() {
        guard let country = selectedCountry,
              let op = selectedOperator,
              let pkg = selectedPackage else {
            isSuccess = false; message = "Select country, operator, and package."
            return
        }

        let phoneDigits = phone.replacingOccurrences(of: "[^0-9]", with: "", options: .regularExpression)
        guard phoneDigits.count >= 7 && phoneDigits.count <= 16 else {
            isSuccess = false; message = "Enter a valid international phone number (7–16 digits with country code)."
            return
        }

        var sendAmt = asDouble(pkg["face_send"])
        if (pkg["type"] as? String) == "range" {
            let minS = asDouble(pkg["min_send"], default: 1)
            let maxS = asDouble(pkg["max_send"], default: 500)
            guard let entered = Double(customSendAmount.trimmingCharacters(in: .whitespaces)),
                  entered >= minS && entered <= maxS else {
                isSuccess = false; message = "Custom amount must be between \(minS) and \(maxS)."
                return
            }
            sendAmt = entered
        }

        if pinRequired && pin.trimmingCharacters(in: .whitespaces).count != 4 {
            isSuccess = false; message = "Enter your 4-digit Transaction PIN."
            return
        }

        isSubmitting = true
        message = ""
        var params: [String: Any] = [
            "action": "purchase",
            "request_key": requestKey,
            "route_snapshot": routeSnapshot,
            "country": country["code"] as? String ?? "",
            "country_name": country["name"] as? String ?? "",
            "operator": op["id"] as? String ?? "",
            "operator_name": op["name"] as? String ?? "",
            "variation_code": pkg["variation_code"] as? String ?? "",
            "send_amount": sendAmt,
            "phone": phoneDigits
        ]
        if !pin.isEmpty { params["pin"] = pin }

        AppNetworkService.shared.requestObject("global-airtime.php", params: params) { result in
            isSubmitting = false
            pin = ""
            switch result {
            case .success(let body):
                if let nextKey = body["request_key"] as? String, !nextKey.isEmpty {
                    requestKey = nextKey
                }
                if let rows = body["requests"] as? [[String: Any]] {
                    requests = rows
                }
                if body["status"] as? String == "success" {
                    isSuccess = true
                    message = body["message"] as? String ?? "Global Airtime delivered!"
                } else {
                    isSuccess = false
                    message = body["message"] as? String ?? "Global Airtime failed."
                }
            case .failure:
                isSuccess = false
                message = "Network error. Retry safely."
            }
        }
    }
}
