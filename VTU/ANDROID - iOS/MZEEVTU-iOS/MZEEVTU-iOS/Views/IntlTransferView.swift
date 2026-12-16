import SwiftUI
import UIKit

@MainActor
struct IntlTransferView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var services: [(slug: String, label: String)] = []
    @State private var selectedService = ""
    @State private var currencies: [String] = ["USD", "GBP", "EUR", "USDC", "RLUSD", "USDT", "CNY", "CAD"]
    @State private var selectedCurrency = "USD"
    @State private var networks: [String] = ["XRPL", "ERC20", "TRC20", "BEP20", "SOL"]
    @State private var selectedNetwork = "XRPL"
    @State private var balances: [String: Double] = [:]
    @State private var virtualAccounts: [[String: Any]] = []
    @State private var vaCurrencies: [String] = ["NGN", "GHS", "KES", "EGP"]
    @State private var vaCurrency = "NGN"
    @State private var vaBvn = ""

    @State private var amountUsd = ""
    @State private var recipientName = ""
    @State private var recipientCountry = ""
    @State private var recipientAccount = ""
    @State private var pin = ""
    @State private var routeSnapshot = ""
    @State private var requestKey = ""
    @State private var providerInfo = "Loading transfer corridors..."
    @State private var quoteNote = ""
    @State private var routingAvailable = false
    @State private var kycRequired = false
    @State private var pinRequired = true
    @State private var isLoading = false
    @State private var isSubmitting = false
    @State private var message = ""
    @State private var isSuccess = false
    @State private var requests: [[String: Any]] = []

    private var isStablecoinMode: Bool {
        selectedService == "stablecoins" || ["USDC", "RLUSD", "USDT"].contains(selectedCurrency)
    }

    var body: some View {
        Form {
            if kycRequired {
                Section {
                    Text("KYC verification is required before sending money abroad.")
                        .font(.subheadline)
                        .foregroundColor(.orange)
                    NavigationLink("Complete KYC Verification", destination: KYCView())
                        .foregroundColor(brandTheme.ink)
                }
            }

            Section(header: Text("Multi-Currency & Digital Dollar Wallets")) {
                ScrollView(.horizontal, showsIndicators: false) {
                    HStack(spacing: 10) {
                        ForEach(["NGN", "USD", "GBP", "EUR", "USDC", "RLUSD"], id: \.self) { cur in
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

            Section(header: Text("Transfer Corridor"), footer: Text(providerInfo)) {
                if !services.isEmpty {
                    Picker("Corridor", selection: $selectedService) {
                        ForEach(services, id: \.slug) { item in
                            Text(item.label).tag(item.slug)
                        }
                    }
                    .onChange(of: selectedService) { newSlug in
                        if newSlug == "stablecoins" && !["USDC", "RLUSD", "USDT"].contains(selectedCurrency) {
                            selectedCurrency = currencies.contains("USDC") ? "USDC" : "RLUSD"
                        }
                    }
                }
            }

            if selectedService == "virtual_accounts" || selectedService == "fixed_va" {
                Section(header: Text("Fixed Receiving Accounts (NGN, GHS, KES, EGP)")) {
                    if virtualAccounts.isEmpty {
                        Text("No fixed receiving accounts yet. Provision one below.")
                            .font(.caption)
                            .foregroundColor(.secondary)
                    } else {
                        ForEach(Array(virtualAccounts.enumerated()), id: \.offset) { _, va in
                            let cur = va["currency"] as? String ?? ""
                            let acct = va["account_number"] as? String ?? ""
                            let bank = va["bank_name"] as? String ?? ""
                            HStack {
                                VStack(alignment: .leading, spacing: 2) {
                                    Text("\(cur) · \(acct)").font(.subheadline.bold())
                                    Text(bank).font(.caption).foregroundColor(.secondary)
                                }
                                Spacer()
                                Button("Copy") {
                                    UIPasteboard.general.string = acct
                                    isSuccess = true
                                    message = "Copied \(cur) account number"
                                }
                                .font(.caption.bold())
                                .foregroundColor(brandTheme.ink)
                            }
                        }
                    }
                    Picker("Account Currency", selection: $vaCurrency) {
                        ForEach(vaCurrencies, id: \.self) { cur in Text(cur).tag(cur) }
                    }
                    if vaCurrency == "NGN" {
                        TextField("11-digit BVN (NGN Only)", text: $vaBvn)
                            .keyboardType(.numberPad)
                    }
                    Button(action: createVirtualAccount) {
                        Text("Create \(vaCurrency) Virtual Account")
                            .bold()
                            .frame(maxWidth: .infinity)
                            .foregroundColor(brandTheme.onPrimary)
                    }
                    .listRowBackground(brandTheme.primary)
                    .disabled(kycRequired || isSubmitting)
                }
            } else {
                Section(header: Text("Amount & Currency")) {
                    Picker("Destination Currency", selection: $selectedCurrency) {
                        ForEach(currencies, id: \.self) { cur in
                            Text(cur).tag(cur)
                        }
                    }
                    if isStablecoinMode {
                        Picker("Settlement Network", selection: $selectedNetwork) {
                            ForEach(networks, id: \.self) { net in
                                Text(net).tag(net)
                            }
                        }
                    }
                    TextField("Amount (USD Equivalent)", text: $amountUsd)
                        .keyboardType(.decimalPad)
                    Button("Check Indicative Quote") { fetchQuote() }
                        .foregroundColor(brandTheme.ink)
                    if !quoteNote.isEmpty {
                        Text(quoteNote).font(.caption).foregroundColor(.secondary)
                    }
                }

                Section(header: Text("Recipient Details")) {
                    TextField("Recipient Full Name", text: $recipientName)
                    TextField("Recipient Country (e.g. China, UK, USA)", text: $recipientCountry)
                    TextField(isStablecoinMode ? "Wallet Address (\(selectedNetwork))" : "Account / IBAN / Routing ID", text: $recipientAccount)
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
                            Text("Submit Transfer Request")
                                .bold()
                                .frame(maxWidth: .infinity)
                                .foregroundColor(brandTheme.onPrimary)
                        }
                    }
                    .listRowBackground(brandTheme.primary)
                    .disabled(!routingAvailable || kycRequired || isSubmitting)
                }
            }

            if !message.isEmpty {
                Section {
                    Text(message).foregroundColor(isSuccess ? .green : .red)
                }
            }

            Section(header: Text("Recent Transfer Requests")) {
                if requests.isEmpty {
                    Text("No transfer requests yet.").font(.caption).foregroundColor(.secondary)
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
        .navigationTitle("Send Abroad & Digital Dollars")
        .onAppear(perform: loadInfo)
        .blockingProgress(isVisible: isLoading, message: "Loading transfer corridors...")
    }

    private func loadInfo() {
        isLoading = true
        AppNetworkService.shared.requestObject("intl-transfer.php", params: ["action": "info"]) { result in
            isLoading = false
            switch result {
            case .success(let body):
                guard body["status"] as? String == "success" else {
                    providerInfo = body["message"] as? String ?? "Transfer service unavailable."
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
                    ? (subNote.isEmpty ? "Global transfers, multi-currency receiving accounts & USDC / RLUSD." : subNote)
                    : "Transfer routing is temporarily unavailable."

                if let rawBal = body["balances"] as? [String: Any] {
                    var parsed: [String: Double] = [:]
                    for (k, v) in rawBal {
                        parsed[k] = MobileReceipt.number(v) ?? 0.0
                    }
                    balances = parsed
                }
                virtualAccounts = body["virtual_accounts"] as? [[String: Any]] ?? []

                let rawServices = body["services"] as? [[String: Any]] ?? []
                services = rawServices.compactMap { row in
                    guard let slug = row["slug"] as? String, let label = row["label"] as? String else { return nil }
                    let badge = row["badge"] as? String ?? ""
                    return (slug: slug, label: badge.isEmpty ? label : "\(label) · \(badge)")
                }
                if selectedService.isEmpty || !services.contains(where: { $0.slug == selectedService }) {
                    selectedService = services.first?.slug ?? ""
                }
                if let rawVaCur = body["va_currencies"] as? [String], !rawVaCur.isEmpty {
                    vaCurrencies = rawVaCur
                    if !vaCurrencies.contains(vaCurrency) { vaCurrency = vaCurrencies.first ?? "NGN" }
                }
                if let rawCur = body["currencies"] as? [String], !rawCur.isEmpty {
                    currencies = rawCur
                }
                if let rawNet = body["networks"] as? [String], !rawNet.isEmpty {
                    networks = rawNet
                    if !networks.contains(selectedNetwork) { selectedNetwork = networks.first ?? "XRPL" }
                }
                requests = body["requests"] as? [[String: Any]] ?? []
            case .failure:
                providerInfo = "Unable to connect. Please try again."
                routingAvailable = false
            }
        }
    }

    private func createVirtualAccount() {
        isSubmitting = true
        message = ""
        AppNetworkService.shared.requestObject("intl-transfer.php", params: [
            "action": "create_va",
            "currency": vaCurrency,
            "bvn": vaBvn
        ]) { result in
            isSubmitting = false
            switch result {
            case .success(let body):
                if body["status"] as? String == "success" {
                    isSuccess = true
                    message = body["message"] as? String ?? "\(vaCurrency) receiving account ready."
                    loadInfo()
                } else {
                    isSuccess = false
                    message = body["message"] as? String ?? "Could not create virtual account."
                }
            case .failure:
                isSuccess = false
                message = "Network error. Please retry."
            }
        }
    }

    private func fetchQuote() {
        guard let amt = Double(amountUsd.trimmingCharacters(in: .whitespaces)), amt > 0 else {
            quoteNote = "Enter a valid USD amount first."
            return
        }
        quoteNote = "Checking quote..."
        AppNetworkService.shared.requestObject("intl-transfer.php", params: [
            "action": "quote",
            "amount_usd": amt,
            "currency": selectedCurrency
        ]) { result in
            if case .success(let body) = result {
                quoteNote = body["quote_note"] as? String ?? (body["message"] as? String ?? "Quote unavailable")
            } else {
                quoteNote = "Quote unavailable"
            }
        }
    }

    private func submit() {
        guard let amt = Double(amountUsd.trimmingCharacters(in: .whitespaces)), amt >= 1 else {
            isSuccess = false; message = "Enter a valid amount ($1+ USD)."
            return
        }
        let name = recipientName.trimmingCharacters(in: .whitespacesAndNewlines)
        var country = recipientCountry.trimmingCharacters(in: .whitespacesAndNewlines)
        if country.isEmpty && isStablecoinMode {
            country = "Digital Dollar (\(selectedNetwork))"
        }
        let account = recipientAccount.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !selectedService.isEmpty, !name.isEmpty, !country.isEmpty, !account.isEmpty else {
            isSuccess = false; message = "Fill in corridor, recipient name, country, and account/wallet ID."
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
            "service": selectedService,
            "currency": selectedCurrency,
            "amount_usd": amt,
            "recipient_name": name,
            "recipient_country": country,
            "recipient_account": account
        ]
        if isStablecoinMode { params["network"] = selectedNetwork }
        if !pin.isEmpty { params["pin"] = pin }

        AppNetworkService.shared.requestObject("intl-transfer.php", params: params) { result in
            isSubmitting = false
            pin = ""
            switch result {
            case .success(let body):
                if body["status"] as? String == "success" {
                    isSuccess = true
                    message = body["message"] as? String ?? "Transfer request submitted."
                    requestKey = body["request_key"] as? String ?? requestKey
                    requests = body["requests"] as? [[String: Any]] ?? requests
                    amountUsd = ""; recipientName = ""; recipientCountry = ""; recipientAccount = ""
                } else {
                    isSuccess = false
                    message = body["message"] as? String ?? "Transfer request failed."
                    if body["code"] as? String == "ROUTE_CHANGED" { loadInfo() }
                }
            case .failure:
                isSuccess = false
                message = "Network error. Retry safely without changing fields."
            }
        }
    }
}
