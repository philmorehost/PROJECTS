import SwiftUI

@MainActor
struct CryptoView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var tab = 0
    @State private var wallets: [[String: Any]] = []
    @State private var buyAssets: [[String: Any]] = []
    @State private var sellAssets: [[String: Any]] = []
    @State private var selectedAsset = ""
    @State private var amount = ""
    @State private var amountUnit = "NGN"
    @State private var deliveryMode = "internal"
    @State private var destinationAddress = ""
    @State private var txHash = ""
    @State private var swapFrom = "USDT"
    @State private var swapTo = "NGN"
    @State private var pin = ""
    @State private var history: [[String: Any]] = []
    @State private var isProcessing = false
    @State private var feedback = ""
    @State private var isSuccess = false

    var body: some View {
        VStack(spacing: 0) {
            Picker("Mode", selection: $tab) {
                Text("Buy").tag(0)
                Text("Sell").tag(1)
                Text("Swap").tag(2)
                Text("History").tag(3)
            }
            .pickerStyle(SegmentedPickerStyle())
            .padding()

            Form {
                if !wallets.isEmpty {
                    Section(header: Text("Crypto Wallets")) {
                        ForEach(wallets.indices, id: \.self) { idx in
                            let w = wallets[idx]
                            HStack {
                                Text(bcString(w["currency"])).bold()
                                Spacer()
                                Text(bcString(w["balance"])).foregroundColor(brandTheme.ink)
                            }
                        }
                        if !UserDefaults.standard.bool(forKey: "cached_mobile_services_loaded")
                            || (UserDefaults.standard.stringArray(forKey: "cached_mobile_service_slugs") ?? []).contains("international") {
                            NavigationLink("Send Money Abroad", destination: IntlTransferView())
                                .foregroundColor(brandTheme.ink)
                        }
                    }
                }

                if tab == 0 {
                    Section(header: Text("A2P Buy Crypto")) {
                        Picker("Asset", selection: $selectedAsset) {
                            ForEach(buyAssets.indices, id: \.self) { idx in
                                let code = bcString(buyAssets[idx]["currency"])
                                Text(code).tag(code)
                            }
                        }
                        Picker("Amount Unit", selection: $amountUnit) {
                            Text("Pay in NGN").tag("NGN")
                            Text("Crypto Quantity").tag("CRYPTO")
                        }
                        TextField("Amount", text: $amount).keyboardType(.decimalPad)
                        Picker("Delivery", selection: $deliveryMode) {
                            Text("My CryptoHub Wallet").tag("internal")
                            Text("External Wallet Address").tag("external")
                        }
                        if deliveryMode == "external" {
                            TextField("Destination Wallet Address", text: $destinationAddress)
                        }
                        SecureField("4-digit Transaction PIN", text: $pin).keyboardType(.numberPad)
                        Button("Submit Buy Order") { submitBuy() }
                            .foregroundColor(brandTheme.ink)
                    }
                } else if tab == 1 {
                    Section(header: Text("P2A Sell Crypto")) {
                        Picker("Asset", selection: $selectedAsset) {
                            ForEach(sellAssets.indices, id: \.self) { idx in
                                let code = bcString(sellAssets[idx]["currency"])
                                Text(code).tag(code)
                            }
                        }
                        TextField("Crypto Quantity to Sell", text: $amount).keyboardType(.decimalPad)
                        Picker("Source", selection: $deliveryMode) {
                            Text("My CryptoHub Wallet").tag("internal")
                            Text("External Wallet (with TX Hash)").tag("external")
                        }
                        if deliveryMode == "external" {
                            TextField("Blockchain TX Hash", text: $txHash)
                        }
                        SecureField("4-digit Transaction PIN", text: $pin).keyboardType(.numberPad)
                        Button("Submit Sell Order") { submitSell() }
                            .foregroundColor(brandTheme.ink)
                    }
                } else if tab == 2 {
                    Section(header: Text("Instant Swap")) {
                        TextField("From Asset (e.g. USDT)", text: $swapFrom)
                        TextField("To Asset (e.g. NGN)", text: $swapTo)
                        TextField("Amount", text: $amount).keyboardType(.decimalPad)
                        SecureField("4-digit Transaction PIN", text: $pin).keyboardType(.numberPad)
                        Button("Swap Now") { submitSwap() }
                            .foregroundColor(brandTheme.ink)
                    }
                } else {
                    Section(header: Text("Recent Crypto Activity")) {
                        if history.isEmpty {
                            Text("No crypto orders yet.").font(.caption).foregroundColor(.secondary)
                        } else {
                            ForEach(history.indices, id: \.self) { idx in
                                let h = history[idx]
                                VStack(alignment: .leading, spacing: 2) {
                                    Text("\(bcString(h["type"]).uppercased()) · \(bcString(h["asset"]))").font(.subheadline.bold())
                                    Text("\(bcString(h["amount"])) · \(bcString(h["status"]))").font(.caption).foregroundColor(.secondary)
                                }
                            }
                        }
                    }
                }

                if !feedback.isEmpty {
                    Section {
                        Text(feedback).foregroundColor(isSuccess ? .green : .red)
                    }
                }
            }
        }
        .navigationTitle("CryptoHub")
        .blockingProgress(isVisible: isProcessing, message: "Submitting order...")
        .onAppear(perform: loadDesk)
    }

    private func loadDesk() {
        AppNetworkService.shared.requestObject("crypto.php", params: ["action": "a2p_desk"]) { result in
            if case .success(let body) = result {
                wallets = bcArray(body["wallets"])
                let desk = bcDict(body["desk"])
                buyAssets = bcArray(desk["buy_assets"])
                sellAssets = bcArray(desk["sell_assets"])
                if selectedAsset.isEmpty {
                    selectedAsset = bcString(buyAssets.first?["currency"]).isEmpty
                        ? bcString(sellAssets.first?["currency"])
                        : bcString(buyAssets.first?["currency"])
                }
            }
        }
        AppNetworkService.shared.requestObject("crypto.php", params: ["action": "history"]) { result in
            if case .success(let body) = result {
                history = bcArray(body["data"])
            }
        }
    }

    private func submitBuy() {
        guard let amt = Double(amount), amt > 0, pin.count == 4, !selectedAsset.isEmpty else {
            isSuccess = false
            feedback = "Select an asset, enter a valid amount, and enter your 4-digit PIN."
            return
        }
        isProcessing = true
        AppNetworkService.shared.requestObject("crypto.php", params: [
            "action": "a2p_buy",
            "asset": selectedAsset,
            "amount": String(amt),
            "amount_unit": amountUnit,
            "delivery_mode": deliveryMode,
            "destination_address": destinationAddress,
            "pin": pin
        ]) { handleOrderResult($0) }
    }

    private func submitSell() {
        guard let amt = Double(amount), amt > 0, pin.count == 4, !selectedAsset.isEmpty else {
            isSuccess = false
            feedback = "Select an asset, enter a valid quantity, and enter your 4-digit PIN."
            return
        }
        isProcessing = true
        AppNetworkService.shared.requestObject("crypto.php", params: [
            "action": "p2a_sell",
            "asset": selectedAsset,
            "amount": String(amt),
            "sell_source": deliveryMode,
            "tx_hash": txHash,
            "pin": pin
        ]) { handleOrderResult($0) }
    }

    private func submitSwap() {
        guard let amt = Double(amount), amt > 0, pin.count == 4, !swapFrom.isEmpty, !swapTo.isEmpty else {
            isSuccess = false
            feedback = "Enter assets, valid amount, and 4-digit PIN."
            return
        }
        isProcessing = true
        AppNetworkService.shared.requestObject("crypto.php", params: [
            "action": "a2p_swap",
            "swap_from": swapFrom.uppercased(),
            "swap_to": swapTo.uppercased(),
            "amount": String(amt),
            "pin": pin
        ]) { handleOrderResult($0) }
    }

    private func handleOrderResult(_ result: Result<[String: Any], Error>) {
        isProcessing = false
        switch result {
        case .success(let body):
            let status = bcString(body["status"]).lowercased()
            isSuccess = status.contains("success")
            feedback = bcString(body["message"]).isEmpty ? bcString(body["desc"]) : bcString(body["message"])
            if isSuccess { loadDesk() }
        case .failure(let err):
            isSuccess = false
            feedback = err.localizedDescription
        }
    }
}
