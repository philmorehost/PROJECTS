import SwiftUI
import UIKit
import WebKit

private struct GatewayWebCheckoutSheet: UIViewRepresentable {
    let url: URL

    func makeUIView(context: Context) -> WKWebView {
        let cfg = WKWebViewConfiguration()
        cfg.websiteDataStore = .nonPersistent()
        cfg.preferences.javaScriptCanOpenWindowsAutomatically = false
        let web = WKWebView(frame: .zero, configuration: cfg)
        web.load(URLRequest(url: url))
        return web
    }

    func updateUIView(_ uiView: WKWebView, context: Context) {}
}

@MainActor
struct FundWalletView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var tab = 0
    @State private var virtualBanks: [[String: Any]] = []
    @State private var virtualBankNote = ""
    @State private var gateways: [[String: Any]] = []
    @State private var selectedGateway = ""
    @State private var checkoutAmount = ""
    @State private var checkoutURL: URL?
    @State private var checkoutRef = ""
    @State private var platformBanks: [[String: Any]] = []
    @State private var manualAmount = ""
    @State private var manualNote = ""
    @State private var feedback = ""
    @State private var isLoading = false

    init(initialTab: Int = 0) {
        _tab = State(initialValue: initialTab)
    }

    var body: some View {
        VStack(spacing: 0) {
            Picker("Funding Method", selection: $tab) {
                Text("Virtual Banks").tag(0)
                Text("Card / Online").tag(1)
                Text("Manual Deposit").tag(2)
            }
            .pickerStyle(SegmentedPickerStyle())
            .padding()

            Form {
                if tab == 0 {
                    Section(header: Text("Dedicated Virtual Accounts"),
                            footer: Text(virtualBankNote.isEmpty ? "Transfer NGN to any account below for instant wallet credit." : virtualBankNote)) {
                        Button("Refresh / Resync Accounts") { loadVirtualBanks(resync: true) }
                            .foregroundColor(brandTheme.ink)
                        if virtualBanks.isEmpty {
                            Text("No virtual bank accounts assigned yet.").font(.caption).foregroundColor(.secondary)
                        } else {
                            ForEach(virtualBanks.indices, id: \.self) { idx in
                                let row = virtualBanks[idx]
                                let bank = bcString(row["bank_name"])
                                let acctName = bcString(row["account_name"])
                                let acctNo = bcString(row["account_number"])
                                VStack(alignment: .leading, spacing: 4) {
                                    Text(bank).font(.headline)
                                    Text(acctName).font(.caption).foregroundColor(.secondary)
                                    HStack {
                                        Text(acctNo).font(.title3.bold()).foregroundColor(brandTheme.ink)
                                        Spacer()
                                        Button("Copy") {
                                            UIPasteboard.general.string = acctNo
                                            feedback = "Account number copied."
                                        }
                                        .font(.caption)
                                    }
                                }
                            }
                        }
                    }
                } else if tab == 1 {
                    Section(header: Text("Online Gateway Checkout")) {
                        if gateways.isEmpty {
                            Text("No online payment gateways are active right now.").font(.caption).foregroundColor(.secondary)
                        } else {
                            Picker("Gateway", selection: $selectedGateway) {
                                ForEach(gateways.indices, id: \.self) { idx in
                                    let name = bcString(gateways[idx]["name"])
                                    Text(name.capitalized).tag(name)
                                }
                            }
                            TextField("Amount (NGN)", text: $checkoutAmount)
                                .keyboardType(.decimalPad)
                            Button("Proceed to Checkout") { startCheckout() }
                                .foregroundColor(brandTheme.ink)
                        }
                    }
                } else {
                    Section(header: Text("Platform Bank Accounts")) {
                        if platformBanks.isEmpty {
                            Text("No manual deposit accounts listed.").font(.caption).foregroundColor(.secondary)
                        } else {
                            ForEach(platformBanks.indices, id: \.self) { idx in
                                let row = platformBanks[idx]
                                VStack(alignment: .leading, spacing: 2) {
                                    Text(bcString(row["bank_name"])).font(.subheadline.bold())
                                    Text("\(bcString(row["account_name"])) · \(bcString(row["account_number"]))").font(.caption)
                                }
                            }
                        }
                    }
                    Section(header: Text("Notify Admin of Transfer")) {
                        TextField("Amount Sent (NGN)", text: $manualAmount)
                            .keyboardType(.decimalPad)
                        TextField("Bank / Sender Note", text: $manualNote)
                        Button("Submit Deposit Notification") { submitManual() }
                            .foregroundColor(brandTheme.ink)
                    }
                }

                if !feedback.isEmpty {
                    Section {
                        Text(feedback).font(.caption).foregroundColor(.secondary)
                    }
                }
            }
        }
        .navigationTitle("Fund Wallet")
        .blockingProgress(isVisible: isLoading, message: "Please wait...")
        .onAppear {
            loadVirtualBanks(resync: false)
            loadFundingConfig()
            loadPlatformBanks()
        }
        .sheet(isPresented: Binding(get: { checkoutURL != nil }, set: { if !$0 { verifyCheckoutIfNeeded() } })) {
            if let url = checkoutURL {
                NavigationView {
                    GatewayWebCheckoutSheet(url: url)
                        .navigationTitle("Payment Checkout")
                        .toolbar {
                            ToolbarItem(placement: .cancellationAction) {
                                Button("Done") { verifyCheckoutIfNeeded() }
                            }
                        }
                }
            }
        }
    }

    private func loadVirtualBanks(resync: Bool) {
        var params: [String: Any] = [:]
        if resync { params["resync"] = "1" }
        AppNetworkService.shared.requestObject("virtual-banks.php", params: params) { result in
            if case .success(let body) = result {
                virtualBanks = bcArray(body["data"])
                virtualBankNote = bcString(body["message"])
            }
        }
    }

    private func loadFundingConfig() {
        AppNetworkService.shared.requestObject("funding-config.php", params: [:]) { result in
            if case .success(let body) = result {
                let gws = bcArray(body["gateways"])
                gateways = gws
                if selectedGateway.isEmpty {
                    selectedGateway = bcString(gws.first?["name"])
                }
            }
        }
    }

    private func loadPlatformBanks() {
        AppNetworkService.shared.requestObject("platform-banks.php", params: [:]) { result in
            if case .success(let body) = result {
                platformBanks = bcArray(body["data"])
            }
        }
    }

    private func startCheckout() {
        guard let amt = Double(checkoutAmount), amt >= 10, !selectedGateway.isEmpty else {
            feedback = "Enter a valid amount (NGN 10+) and select a gateway."
            return
        }
        let ref = "APP_\(Int(Date().timeIntervalSince1970))_\(Int.random(in: 100...999))"
        isLoading = true
        AppNetworkService.shared.requestObject("create-checkout.php", params: [
            "reference": ref,
            "amount": String(amt),
            "gateway": selectedGateway,
            "fee_mode": "customer_pays"
        ]) { result in
            isLoading = false
            switch result {
            case .success(let body):
                let authUrl = bcString(body["authorization_url"])
                let serverRef = bcString(body["payhub_reference"]).isEmpty ? bcString(body["reference"]) : bcString(body["payhub_reference"])
                if let url = URL(string: authUrl), url.scheme == "https" {
                    checkoutRef = serverRef.isEmpty ? ref : serverRef
                    checkoutURL = url
                } else {
                    feedback = bcString(body["message"]).isEmpty ? "Gateway checkout URL unavailable for \(selectedGateway)." : bcString(body["message"])
                }
            case .failure(let err):
                feedback = err.localizedDescription
            }
        }
    }

    private func verifyCheckoutIfNeeded() {
        let ref = checkoutRef
        checkoutURL = nil
        checkoutRef = ""
        guard !ref.isEmpty else { return }
        AppNetworkService.shared.requestObject("verify-funding.php", params: [
            "reference": ref,
            "gateway": selectedGateway
        ]) { result in
            if case .success(let body) = result {
                feedback = bcString(body["message"]).isEmpty ? "Payment status checked." : bcString(body["message"])
            }
        }
    }

    private func submitManual() {
        guard let amt = Double(manualAmount), amt > 0 else {
            feedback = "Enter a valid deposit amount."
            return
        }
        isLoading = true
        AppNetworkService.shared.requestObject("fund-manual.php", params: [
            "amount": String(amt),
            "gateway": manualNote.isEmpty ? "Manual Bank Deposit" : manualNote
        ]) { result in
            isLoading = false
            switch result {
            case .success(let body):
                feedback = bcString(body["message"]).isEmpty ? "Deposit notification submitted." : bcString(body["message"])
            case .failure(let err):
                feedback = err.localizedDescription
            }
        }
    }
}
