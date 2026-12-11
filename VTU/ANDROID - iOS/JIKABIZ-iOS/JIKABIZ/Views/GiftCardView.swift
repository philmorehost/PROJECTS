import SwiftUI

@MainActor
struct GiftCardView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var tab = 0
    @State private var products: [[String: Any]] = []
    @State private var selectedIndex = 0
    @State private var amount = ""
    @State private var pin = ""
    @State private var myCards: [[String: Any]] = []
    @State private var marketCards: [[String: Any]] = []
    @State private var isProcessing = false
    @State private var feedback = ""
    @State private var isSuccess = false

    var body: some View {
        VStack(spacing: 0) {
            Picker("Section", selection: $tab) {
                Text("Buy Card").tag(0)
                Text("My Cards").tag(1)
                Text("P2P Market").tag(2)
            }
            .pickerStyle(SegmentedPickerStyle())
            .padding()
            .onChange(of: tab) { idx in
                if idx == 1 { loadMyCards() }
                if idx == 2 { loadMarket() }
            }

            Form {
                if tab == 0 {
                    Section(header: Text("Gift Card Store")) {
                        if products.isEmpty {
                            Text("No gift card products loaded yet.").font(.caption).foregroundColor(.secondary)
                        } else {
                            Picker("Product", selection: $selectedIndex) {
                                ForEach(products.indices, id: \.self) { idx in
                                    let p = products[idx]
                                    let title = bcString(p["productName"]).isEmpty ? bcString(p["name"]) : bcString(p["productName"])
                                    Text(title).tag(idx)
                                }
                            }
                            TextField("Card Value / Amount", text: $amount)
                                .keyboardType(.decimalPad)
                            SecureField("4-digit Transaction PIN", text: $pin)
                                .keyboardType(.numberPad)
                            Button("Purchase Gift Card") { purchase() }
                                .foregroundColor(brandTheme.ink)
                        }
                    }
                } else if tab == 1 {
                    Section(header: Text("My Gift Cards")) {
                        if myCards.isEmpty {
                            Text("No purchased gift cards yet.").font(.caption).foregroundColor(.secondary)
                        } else {
                            ForEach(myCards.indices, id: \.self) { idx in
                                let c = myCards[idx]
                                VStack(alignment: .leading, spacing: 4) {
                                    Text(bcString(c["product_name"])).font(.subheadline.bold())
                                    Text("Code: \(bcString(c["card_code"])) · Status: \(bcString(c["status"]))")
                                        .font(.caption).textSelection(.enabled)
                                }
                            }
                        }
                    }
                } else {
                    Section(header: Text("P2P Gift Card Marketplace")) {
                        if marketCards.isEmpty {
                            Text("No P2P gift cards listed right now.").font(.caption).foregroundColor(.secondary)
                        } else {
                            ForEach(marketCards.indices, id: \.self) { idx in
                                let m = marketCards[idx]
                                HStack {
                                    VStack(alignment: .leading, spacing: 2) {
                                        Text(bcString(m["product_name"])).font(.subheadline.bold())
                                        Text("Price: \(bcNaira(bcDouble(m["asking_price"])))").font(.caption)
                                    }
                                    Spacer()
                                    Button("Buy") { buyP2P(listingId: bcString(m["id"])) }
                                        .foregroundColor(brandTheme.ink)
                                }
                            }
                        }
                    }
                }

                if !feedback.isEmpty {
                    Section {
                        Text(feedback).foregroundColor(isSuccess ? .green : .red).textSelection(.enabled)
                    }
                }
            }
        }
        .navigationTitle("Gift Cards")
        .blockingProgress(isVisible: isProcessing, message: "Processing gift card request...")
        .onAppear(perform: loadProducts)
    }

    private func loadProducts() {
        AppNetworkService.shared.requestObject("gift-card.php", params: ["action": "list_products"]) { result in
            if case .success(let body) = result {
                products = bcArray(body["products"])
            }
        }
    }

    private func loadMyCards() {
        AppNetworkService.shared.requestObject("gift-card.php", params: ["action": "my_cards"]) { result in
            if case .success(let body) = result {
                myCards = bcArray(body["cards"])
            }
        }
    }

    private func loadMarket() {
        AppNetworkService.shared.requestObject("gift-card.php", params: ["action": "p2p_market"]) { result in
            if case .success(let body) = result {
                marketCards = bcArray(body["listings"])
            }
        }
    }

    private func purchase() {
        guard products.indices.contains(selectedIndex), let amt = Double(amount), amt > 0, pin.count == 4 else {
            isSuccess = false
            feedback = "Select a product, enter a valid amount, and enter your 4-digit PIN."
            return
        }
        let pid = bcString(products[selectedIndex]["productId"]).isEmpty
            ? bcString(products[selectedIndex]["id"])
            : bcString(products[selectedIndex]["productId"])
        isProcessing = true
        feedback = ""
        AppNetworkService.shared.requestObject("gift-card.php", params: [
            "action": "purchase",
            "product_id": pid,
            "amount": String(amt),
            "pin": pin
        ]) { result in
            isProcessing = false
            switch result {
            case .success(let body):
                let status = bcString(body["status"]).lowercased()
                let msg = bcString(body["message"])
                let code = bcString(body["card_code"])
                isSuccess = status.contains("success")
                feedback = code.isEmpty ? msg : "\(msg)\nCode: \(code)"
            case .failure(let err):
                isSuccess = false
                feedback = err.localizedDescription
            }
        }
    }

    private func buyP2P(listingId: String) {
        guard !listingId.isEmpty, pin.count == 4 else {
            isSuccess = false
            feedback = "Enter your 4-digit PIN on the Buy tab to purchase a P2P listing."
            return
        }
        isProcessing = true
        AppNetworkService.shared.requestObject("gift-card.php", params: [
            "action": "buy_p2p",
            "listing_id": listingId,
            "pin": pin
        ]) { result in
            isProcessing = false
            switch result {
            case .success(let body):
                isSuccess = bcString(body["status"]).lowercased().contains("success")
                feedback = bcString(body["message"])
                if isSuccess { loadMarket() }
            case .failure(let err):
                isSuccess = false
                feedback = err.localizedDescription
            }
        }
    }
}
