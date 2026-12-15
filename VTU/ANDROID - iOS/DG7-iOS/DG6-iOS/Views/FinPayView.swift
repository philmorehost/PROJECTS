import SwiftUI
import UIKit

@MainActor
struct FinPayView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared

    enum FinPayTab: String, CaseIterable, Identifiable {
        case va = "Virtual Accounts"
        case wire = "Global Wire"
        case china = "Pay to China"
        case stablecoin = "Stablecoin Pay"
        case link = "Payment Link"
        case fx = "FX Rates"
        var id: String { rawValue }
    }

    @State private var selectedTab: FinPayTab = .va
    @State private var hideBalances = false
    @State private var balances: [String: Double] = [:]
    @State private var virtualAccounts: [[String: Any]] = []
    @State private var cnyChannels: [(code: String, name: String)] = [
        ("ALIPAY", "Alipay (CNY)"),
        ("WECHAT", "WeChat Pay (CNY)")
    ]
    @State private var requests: [[String: Any]] = []
    @State private var ledgerHistory: [[String: Any]] = []

    @State private var routeSnapshot = ""
    @State private var requestKey = ""
    @State private var kycRequired = false
    @State private var pinRequired = true
    @State private var subNote = "Loading FinPay Multi-Currency..."
    @State private var isLoading = false
    @State private var isSubmitting = false
    @State private var message = ""
    @State private var isSuccess = false

    // Virtual Account state
    @State private var vaCurrency = "GHS"
    @State private var vaBvn = ""
    @State private var verifyRef = ""

    // Global Wire state
    @State private var wireName = ""
    @State private var wireAccount = ""
    @State private var wireBank = ""
    @State private var wireCurrency = "USD"
    @State private var wireAmount = ""

    // China CNY state
    @State private var chinaName = ""
    @State private var chinaAccount = ""
    @State private var chinaChannel = "ALIPAY"
    @State private var chinaAmount = ""

    // Stablecoin state
    @State private var scToken = "USDC"
    @State private var scNetwork = "TRC20"
    @State private var scAddress = ""
    @State private var scAmount = ""

    // Payment Link state
    @State private var linkCurrency = "GHS"
    @State private var linkAmount = ""
    @State private var linkResult = ""

    // FX Quote state
    @State private var fxFrom = "NGN"
    @State private var fxTo = "USD"
    @State private var fxAmount = "100"
    @State private var fxResult = ""

    @State private var pin = ""

    private let vaCurrencies = ["GHS", "USD", "NGN", "ZAR"]
    private let wireCurrencies = ["USD", "GBP", "EUR", "CAD"]
    private let scTokens = ["USDC", "USDT"]
    private let scNetworks = ["TRC20", "ERC20", "BEP20", "SOL"]
    private let fxFromList = ["NGN", "GHS", "USD", "ZAR", "CNY", "GBP", "EUR"]
    private let fxToList = ["GHS", "USD", "CNY", "NGN", "ZAR"]

    var body: some View {
        Form {
            if kycRequired {
                Section {
                    Text("KYC verification is required before activating FinPay multi-currency accounts and global payouts.")
                        .font(.subheadline)
                        .foregroundColor(.orange)
                    NavigationLink("Complete KYC Verification", destination: KYCView())
                        .foregroundColor(brandTheme.ink)
                }
            }

            Section(
                header: HStack {
                    Text("Multi-Currency Wallets · NEW")
                    Spacer()
                    Button(hideBalances ? "Show" : "Hide") { hideBalances.toggle() }
                        .font(.caption)
                },
                footer: Text(subNote)
            ) {
                ScrollView(.horizontal, showsIndicators: false) {
                    HStack(spacing: 10) {
                        ForEach(["NGN", "GHS", "USD", "ZAR", "USDC", "USDT"], id: \.self) { cur in
                            VStack(alignment: .leading, spacing: 4) {
                                Text(cur).font(.caption2).foregroundColor(.secondary)
                                Text(hideBalances ? "••••" : String(format: "%.2f", balances[cur] ?? 0.0))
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

            Section(header: Text("FinPay Service")) {
                Picker("Service", selection: $selectedTab) {
                    ForEach(FinPayTab.allCases) { tab in
                        Text("\(tab.rawValue) · NEW").tag(tab)
                    }
                }
            }

            switch selectedTab {
            case .va:
                virtualAccountsSection
            case .wire:
                wireSection
            case .china:
                chinaSection
            case .stablecoin:
                stablecoinSection
            case .link:
                paymentLinkSection
            case .fx:
                fxSection
            }

            if !message.isEmpty {
                Section {
                    Text(message).foregroundColor(isSuccess ? .green : .red)
                }
            }

            Section(header: Text("FinPay Multi-Currency Activity")) {
                if requests.isEmpty && ledgerHistory.isEmpty {
                    Text("No FinPay multi-currency activity yet.")
                        .font(.caption)
                        .foregroundColor(.secondary)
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
                    ForEach(Array(ledgerHistory.enumerated()), id: \.offset) { _, row in
                        VStack(alignment: .leading, spacing: 4) {
                            let cur = row["currency"] as? String ?? ""
                            let amt = MobileReceipt.number(row["amount"]) ?? 0.0
                            let dir = row["direction"] as? String ?? ""
                            Text("\(dir) \(cur) \(String(format: "%.2f", amt)) · \(row["reference"] as? String ?? "")")
                                .font(.subheadline).bold()
                            Text(row["narration"] as? String ?? "")
                                .font(.caption)
                            Text(row["created_at"] as? String ?? "")
                                .font(.caption2).foregroundColor(.secondary)
                        }
                        .padding(.vertical, 2)
                    }
                }
            }
        }
        .navigationTitle("FinPay Multi-Currency")
        .onAppear(perform: loadInfo)
        .blockingProgress(isVisible: isLoading, message: "Loading FinPay Multi-Currency...")
    }

    @ViewBuilder
    private var virtualAccountsSection: some View {
        Section(header: Text("Collection Virtual Accounts")) {
            if virtualAccounts.isEmpty {
                Text("No FinPay collection accounts yet. Provision one below.")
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
                Text("Provision \(vaCurrency) Account")
                    .bold()
                    .frame(maxWidth: .infinity)
                    .foregroundColor(brandTheme.onPrimary)
            }
            .listRowBackground(brandTheme.primary)
            .disabled(kycRequired || isSubmitting)
        }

        Section(header: Text("Verify Collection")) {
            TextField("Collection Reference (optional)", text: $verifyRef)
            Button("Verify & Reflect Funds") { verifyCollection() }
                .foregroundColor(brandTheme.ink)
                .disabled(isSubmitting)
        }
    }

    @ViewBuilder
    private var wireSection: some View {
        Section(header: Text("Global Wire Payout")) {
            TextField("Beneficiary Full Name", text: $wireName)
            TextField("Account Number / IBAN", text: $wireAccount)
            TextField("Bank Name / SWIFT / Routing", text: $wireBank)
            Picker("Destination Currency", selection: $wireCurrency) {
                ForEach(wireCurrencies, id: \.self) { cur in Text(cur).tag(cur) }
            }
            TextField("Amount (USD Equivalent)", text: $wireAmount)
                .keyboardType(.decimalPad)
            if pinRequired {
                SecureField("4-digit Transaction PIN", text: $pin)
                    .keyboardType(.numberPad)
            }
            Button(action: submitWire) {
                Text("Submit Global Wire")
                    .bold()
                    .frame(maxWidth: .infinity)
                    .foregroundColor(brandTheme.onPrimary)
            }
            .listRowBackground(brandTheme.primary)
            .disabled(kycRequired || isSubmitting)
        }
    }

    @ViewBuilder
    private var chinaSection: some View {
        Section(header: Text("Pay to China (CNY / RMB)")) {
            TextField("China Recipient Name", text: $chinaName)
            TextField("Alipay ID / WeChat ID / Bank Account", text: $chinaAccount)
            Picker("Channel / Bank", selection: $chinaChannel) {
                ForEach(cnyChannels, id: \.code) { ch in
                    Text(ch.name).tag(ch.code)
                }
            }
            TextField("Amount (USD)", text: $chinaAmount)
                .keyboardType(.decimalPad)
            if pinRequired {
                SecureField("4-digit Transaction PIN", text: $pin)
                    .keyboardType(.numberPad)
            }
            Button(action: submitChina) {
                Text("Send CNY / RMB Payout")
                    .bold()
                    .frame(maxWidth: .infinity)
                    .foregroundColor(brandTheme.onPrimary)
            }
            .listRowBackground(brandTheme.primary)
            .disabled(kycRequired || isSubmitting)
        }
    }

    @ViewBuilder
    private var stablecoinSection: some View {
        Section(header: Text("Stablecoin Payout (USDC / USDT)")) {
            Picker("Token", selection: $scToken) {
                ForEach(scTokens, id: \.self) { t in Text(t).tag(t) }
            }
            Picker("Network", selection: $scNetwork) {
                ForEach(scNetworks, id: \.self) { n in Text(n).tag(n) }
            }
            TextField("Destination Wallet Address", text: $scAddress)
            TextField("Amount (\(scToken))", text: $scAmount)
                .keyboardType(.decimalPad)
            if pinRequired {
                SecureField("4-digit Transaction PIN", text: $pin)
                    .keyboardType(.numberPad)
            }
            Button(action: submitStablecoin) {
                Text("Submit \(scToken) Payout")
                    .bold()
                    .frame(maxWidth: .infinity)
                    .foregroundColor(brandTheme.onPrimary)
            }
            .listRowBackground(brandTheme.primary)
            .disabled(kycRequired || isSubmitting)
        }
    }

    @ViewBuilder
    private var paymentLinkSection: some View {
        Section(header: Text("Generate Payment Link")) {
            Picker("Collection Currency", selection: $linkCurrency) {
                ForEach(vaCurrencies, id: \.self) { cur in Text(cur).tag(cur) }
            }
            TextField("Collection Amount", text: $linkAmount)
                .keyboardType(.decimalPad)
            Button(action: createPaymentLink) {
                Text("Generate Payment Link")
                    .bold()
                    .frame(maxWidth: .infinity)
                    .foregroundColor(brandTheme.onPrimary)
            }
            .listRowBackground(brandTheme.primary)
            .disabled(kycRequired || isSubmitting)
            if !linkResult.isEmpty {
                Text(linkResult)
                    .font(.caption)
                    .textSelection(.enabled)
            }
        }
    }

    @ViewBuilder
    private var fxSection: some View {
        Section(header: Text("Live Exchange Rates")) {
            Picker("From", selection: $fxFrom) {
                ForEach(fxFromList, id: \.self) { cur in Text(cur).tag(cur) }
            }
            Picker("To", selection: $fxTo) {
                ForEach(fxToList, id: \.self) { cur in Text(cur).tag(cur) }
            }
            TextField("Amount", text: $fxAmount)
                .keyboardType(.decimalPad)
            Button("Check Live FX Quote") { checkFxQuote() }
                .foregroundColor(brandTheme.ink)
            if !fxResult.isEmpty {
                Text(fxResult).font(.caption).foregroundColor(.secondary)
            }
        }
    }

    private func loadInfo() {
        isLoading = true
        AppNetworkService.shared.requestObject("finpay.php", params: ["action": "info"]) { result in
            isLoading = false
            switch result {
            case .success(let body):
                guard body["status"] as? String == "success" else {
                    subNote = body["message"] as? String ?? "FinPay temporarily unavailable."
                    return
                }
                routeSnapshot = body["route_snapshot"] as? String ?? ""
                requestKey = body["request_key"] as? String ?? ""
                kycRequired = (body["kyc_required"] as? Bool) ?? false
                pinRequired = (body["pin_required"] as? Bool) ?? true
                subNote = body["sub_note"] as? String ?? "Multi-currency accounts, Global Wire, China CNY & Stablecoin payouts."
                if let rawBal = body["balances"] as? [String: Any] {
                    var parsed: [String: Double] = [:]
                    for (k, v) in rawBal {
                        parsed[k] = MobileReceipt.number(v) ?? 0.0
                    }
                    balances = parsed
                }
                virtualAccounts = body["virtual_accounts"] as? [[String: Any]] ?? []
                if let banks = body["cny_banks"] as? [[String: Any]] {
                    var ch: [(code: String, name: String)] = [
                        ("ALIPAY", "Alipay (CNY)"),
                        ("WECHAT", "WeChat Pay (CNY)")
                    ]
                    for b in banks {
                        if let code = b["code"] as? String, let name = b["name"] as? String, !code.isEmpty {
                            ch.append((code: code, name: name))
                        }
                    }
                    cnyChannels = ch
                }
                requests = body["requests"] as? [[String: Any]] ?? []
                ledgerHistory = body["ledger_history"] as? [[String: Any]] ?? []
            case .failure:
                subNote = "Unable to connect. Please try again."
            }
        }
    }

    private func createVirtualAccount() {
        if vaCurrency == "NGN" && vaBvn.trimmingCharacters(in: .whitespaces).count != 11 {
            isSuccess = false; message = "Enter your 11-digit BVN for an NGN account."
            return
        }
        runMutation(["action": "create_va", "currency": vaCurrency, "bvn": vaBvn]) { _ in
            loadInfo()
        }
    }

    private func verifyCollection() {
        runMutation(["action": "verify_collection", "reference": verifyRef]) { _ in
            loadInfo()
        }
    }

    private func submitWire() {
        guard let amt = Double(wireAmount.trimmingCharacters(in: .whitespaces)), amt >= 1 else {
            isSuccess = false; message = "Enter a valid amount ($1+)."
            return
        }
        guard !wireName.isEmpty, !wireAccount.isEmpty, !wireBank.isEmpty else {
            isSuccess = false; message = "Fill in beneficiary name, IBAN/account, and bank."
            return
        }
        if pinRequired && pin.trimmingCharacters(in: .whitespaces).count != 4 {
            isSuccess = false; message = "Enter your 4-digit Transaction PIN."
            return
        }
        var params: [String: Any] = [
            "action": "submit_wire",
            "route_snapshot": routeSnapshot,
            "request_key": requestKey,
            "beneficiary_name": wireName,
            "account_number": wireAccount,
            "bank_name": wireBank,
            "currency": wireCurrency,
            "amount": amt
        ]
        if !pin.isEmpty { params["pin"] = pin }
        runMutation(params) { _ in
            wireName = ""; wireAccount = ""; wireBank = ""; wireAmount = ""; pin = ""
            loadInfo()
        }
    }

    private func submitChina() {
        guard let amt = Double(chinaAmount.trimmingCharacters(in: .whitespaces)), amt >= 1 else {
            isSuccess = false; message = "Enter a valid USD amount ($1+)."
            return
        }
        guard !chinaName.isEmpty, !chinaAccount.isEmpty else {
            isSuccess = false; message = "Fill in recipient name and Alipay/WeChat/Bank ID."
            return
        }
        if pinRequired && pin.trimmingCharacters(in: .whitespaces).count != 4 {
            isSuccess = false; message = "Enter your 4-digit Transaction PIN."
            return
        }
        var params: [String: Any] = [
            "action": "submit_china",
            "route_snapshot": routeSnapshot,
            "request_key": requestKey,
            "recipient_name": chinaName,
            "account_number": chinaAccount,
            "channel": chinaChannel,
            "amount_usd": amt
        ]
        if !pin.isEmpty { params["pin"] = pin }
        runMutation(params) { _ in
            chinaName = ""; chinaAccount = ""; chinaAmount = ""; pin = ""
            loadInfo()
        }
    }

    private func submitStablecoin() {
        guard let amt = Double(scAmount.trimmingCharacters(in: .whitespaces)), amt >= 1 else {
            isSuccess = false; message = "Enter a valid amount ($1+)."
            return
        }
        guard scAddress.trimmingCharacters(in: .whitespacesAndNewlines).count >= 10 else {
            isSuccess = false; message = "Enter a valid wallet address."
            return
        }
        if pinRequired && pin.trimmingCharacters(in: .whitespaces).count != 4 {
            isSuccess = false; message = "Enter your 4-digit Transaction PIN."
            return
        }
        var params: [String: Any] = [
            "action": "submit_stablecoin",
            "route_snapshot": routeSnapshot,
            "request_key": requestKey,
            "token": scToken,
            "network": scNetwork,
            "wallet_address": scAddress,
            "amount": amt
        ]
        if !pin.isEmpty { params["pin"] = pin }
        runMutation(params) { _ in
            scAddress = ""; scAmount = ""; pin = ""
            loadInfo()
        }
    }

    private func createPaymentLink() {
        guard let amt = Double(linkAmount.trimmingCharacters(in: .whitespaces)), amt > 0 else {
            isSuccess = false; message = "Enter a valid collection amount."
            return
        }
        runMutation(["action": "create_payment_link", "currency": linkCurrency, "amount": amt]) { body in
            let url = body["payment_link"] as? String ?? ""
            let ref = body["reference"] as? String ?? ""
            linkResult = url.isEmpty ? "Reference: \(ref)" : "Link: \(url)\nRef: \(ref)"
        }
    }

    private func checkFxQuote() {
        let amt = Double(fxAmount.trimmingCharacters(in: .whitespaces)) ?? 100
        fxResult = "Checking FX quote..."
        AppNetworkService.shared.requestObject("finpay.php", params: [
            "action": "fx_quote", "from": fxFrom, "to": fxTo, "amount": amt
        ]) { result in
            if case .success(let body) = result {
                fxResult = body["quote_note"] as? String ?? (body["message"] as? String ?? "Quote unavailable")
            } else {
                fxResult = "Quote unavailable"
            }
        }
    }

    private func runMutation(_ params: [String: Any], onSuccess: @escaping ([String: Any]) -> Void) {
        isSubmitting = true
        message = ""
        AppNetworkService.shared.requestObject("finpay.php", params: params) { result in
            isSubmitting = false
            switch result {
            case .success(let body):
                if body["status"] as? String == "success" {
                    isSuccess = true
                    message = body["message"] as? String ?? "Completed successfully."
                    requestKey = body["request_key"] as? String ?? requestKey
                    onSuccess(body)
                } else {
                    isSuccess = false
                    message = body["message"] as? String ?? "Request failed."
                }
            case .failure:
                isSuccess = false
                message = "Network error. Please retry."
            }
        }
    }
}
