import SwiftUI

@MainActor
struct VirtualCardView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var cards: [[String: Any]] = []
    @State private var rate: Double = 0.0
    @State private var issuanceFee: Double = 2.0
    @State private var fundingFeePct: Double = 3.0
    @State private var executionEnabled = true
    @State private var holdMessage = ""
    @State private var errorMessage = ""
    @State private var isLoading = false

    var body: some View {
        List {
            Section(header: Text("Rates & Fees")) {
                HStack {
                    Text("USD Exchange Rate")
                    Spacer()
                    Text(rate > 0 ? "₦\(String(format: "%.2f", rate))" : "₦—").bold()
                }
                HStack {
                    Text("Issuance Fee")
                    Spacer()
                    Text("$\(String(format: "%.2f", issuanceFee))").bold()
                }
                HStack {
                    Text("Funding Fee")
                    Spacer()
                    Text("\(String(format: "%.1f", fundingFeePct))%").bold()
                }
            }

            if !executionEnabled && !holdMessage.isEmpty {
                Section {
                    Text(holdMessage)
                        .font(.caption)
                        .foregroundColor(.orange)
                }
            }

            if !errorMessage.isEmpty {
                Section {
                    Text(errorMessage)
                        .font(.caption)
                        .foregroundColor(.red)
                }
            }

            Section(header: Text("My Virtual Cards")) {
                if isLoading {
                    ProgressView("Loading cards...")
                } else if cards.isEmpty {
                    Text("You have no active virtual cards.")
                        .foregroundColor(.secondary)
                } else {
                    ForEach(Array(cards.enumerated()), id: \.offset) { _, card in
                        let cardName = (card["card_name"] as? String).flatMap { $0.isEmpty ? nil : $0 } ?? "Virtual Card"
                        let maskedPan = card["masked_pan"] as? String ?? "**** **** **** ****"
                        let expiry = card["expiry"] as? String ?? "--/--"
                        let bal = MobileReceipt.number(card["balance_usd"]) ?? 0.0
                        let status = (card["status"] as? String ?? "active").uppercased()
                        VStack(alignment: .leading, spacing: 10) {
                            HStack {
                                Text(cardName).font(.headline)
                                Spacer()
                                Text(status)
                                    .font(.caption2.bold())
                                    .padding(.horizontal, 6)
                                    .padding(.vertical, 3)
                                    .background(brandTheme.onPrimary.opacity(0.18))
                                    .cornerRadius(4)
                            }
                            Text(maskedPan).font(.system(.title3, design: .monospaced))
                            HStack {
                                VStack(alignment: .leading) {
                                    Text("EXPIRY").font(.caption2)
                                    Text(expiry)
                                }
                                Spacer()
                                VStack(alignment: .trailing) {
                                    Text("BALANCE").font(.caption2)
                                    Text("$\(String(format: "%.2f", bal)) USD").bold()
                                }
                            }
                        }
                        .padding()
                        .background(brandTheme.primary)
                        .foregroundColor(brandTheme.onPrimary)
                        .cornerRadius(15)
                        .padding(.vertical, 4)
                    }
                }
            }

            Section {
                NavigationLink(destination: CreateCardView(
                    executionEnabled: executionEnabled,
                    holdMessage: holdMessage,
                    issuanceFee: issuanceFee,
                    rate: rate
                )) {
                    Text("Issue New Virtual Card")
                        .bold()
                        .foregroundColor(brandTheme.ink)
                }
            }
        }
        .navigationTitle("Virtual Cards")
        .onAppear(perform: fetchCards)
        .refreshable { fetchCards() }
    }

    func fetchCards() {
        isLoading = true
        errorMessage = ""
        AppNetworkService.shared.requestObject("virtual-card-info.php", params: ["action": "list_cards"]) { result in
            isLoading = false
            switch result {
            case .success(let body):
                if body["status"] as? String == "success" {
                    cards = body["cards"] as? [[String: Any]] ?? []
                    rate = MobileReceipt.number(body["rate"]) ?? 0.0
                    issuanceFee = MobileReceipt.number(body["issuance_fee"]) ?? 2.0
                    fundingFeePct = MobileReceipt.number(body["funding_fee_pct"]) ?? 3.0
                    executionEnabled = (body["execution_enabled"] as? Bool) ?? true
                    holdMessage = body["hold_message"] as? String ?? ""
                } else {
                    errorMessage = body["message"] as? String ?? "Could not load virtual card details."
                }
            case .failure(let error):
                errorMessage = error.localizedDescription
            }
        }
    }
}

@MainActor
struct CreateCardView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    let executionEnabled: Bool
    let holdMessage: String
    let issuanceFee: Double
    let rate: Double

    @State private var nameOnCard = ""
    @State private var amount = ""
    @State private var pin = ""
    @State private var isProcessing = false
    @State private var message = ""
    @State private var isSuccess = false

    var body: some View {
        Form {
            if !executionEnabled && !holdMessage.isEmpty {
                Section {
                    Text(holdMessage)
                        .font(.caption)
                        .foregroundColor(.orange)
                }
            }

            Section(header: Text("USD Virtual Card Details")) {
                TextField("Name on Card", text: $nameOnCard)
                TextField("Initial Funding ($5+ USD)", text: $amount)
                    .keyboardType(.decimalPad)
                SecureField("4-digit Transaction PIN", text: $pin)
                    .keyboardType(.numberPad)
                if let amt = Double(amount), amt > 0, rate > 0 {
                    let totalUsd = amt + issuanceFee
                    let totalNgn = totalUsd * rate
                    Text("Estimated Total: $\(String(format: "%.2f", totalUsd)) (≈ ₦\(String(format: "%.2f", totalNgn)))")
                        .font(.caption)
                        .foregroundColor(.secondary)
                }
            }

            Section {
                Button(action: createCard) {
                    Text("Issue USD Virtual Card")
                        .bold()
                        .frame(maxWidth: .infinity)
                        .foregroundColor(brandTheme.onPrimary)
                }
                .listRowBackground(brandTheme.primary)
                .disabled(!executionEnabled || isProcessing || nameOnCard.isEmpty || amount.isEmpty)
            }

            if !message.isEmpty {
                Section {
                    Text(message).foregroundColor(isSuccess ? .green : .red)
                }
            }
        }
        .navigationTitle("New Virtual Card")
        .blockingProgress(isVisible: isProcessing, message: "Issuing your card...")
    }

    func createCard() {
        guard pin.trimmingCharacters(in: .whitespaces).count == 4 else {
            isSuccess = false
            message = "Enter your 4-digit Transaction PIN."
            return
        }
        isProcessing = true
        message = ""
        let params: [String: Any] = [
            "action": "issue",
            "product_id": "flw_usd",
            "card_name": nameOnCard,
            "amount_usd": amount,
            "pin": pin
        ]
        AppNetworkService.shared.requestObject("virtual-card.php", params: params) { result in
            isProcessing = false
            pin = ""
            switch result {
            case .success(let body):
                isSuccess = (body["status"] as? String) == "success"
                message = body["message"] as? String ?? "Card request processed."
            case .failure(let error):
                isSuccess = false
                message = error.localizedDescription
            }
        }
    }
}
