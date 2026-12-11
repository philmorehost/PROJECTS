import SwiftUI

@MainActor
struct BettingView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var providers: [String] = []
    @State private var selectedProvider = ""
    @State private var customerId = ""
    @State private var verifiedName = ""
    @State private var amount = ""
    @State private var isVerifying = false
    @State private var isProcessing = false
    @State private var message = ""
    @State private var isSuccess = false

    var body: some View {
        Form {
            Section(header: Text("Betting Platform")) {
                if providers.isEmpty {
                    ProgressView()
                } else {
                    Picker("Platform", selection: $selectedProvider) {
                        ForEach(providers, id: \.self) { p in
                            Text(p.uppercased()).tag(p)
                        }
                    }
                    .onChange(of: selectedProvider) { _ in verifiedName = "" }
                }

                TextField("Customer / User ID", text: $customerId)
                    .onChange(of: customerId) { _ in verifiedName = "" }

                Button(action: verifyAccount) {
                    HStack {
                        if isVerifying { ProgressView() }
                        Text("Verify Customer ID").foregroundColor(brandTheme.ink)
                    }
                }
                .disabled(selectedProvider.isEmpty || customerId.isEmpty || isVerifying)

                if !verifiedName.isEmpty {
                    Text("Verified: \(verifiedName)")
                        .font(.subheadline.bold())
                        .foregroundColor(.green)
                }
            }

            Section(header: Text("Amount")) {
                TextField("Amount (NGN)", text: $amount)
                    .keyboardType(.decimalPad)
            }

            Section {
                Button(action: fundAccount) {
                    Text("Fund Betting Wallet")
                        .bold()
                        .frame(maxWidth: .infinity)
                        .foregroundColor(brandTheme.onPrimary)
                }
                .listRowBackground(brandTheme.primary)
                .disabled(verifiedName.isEmpty || isProcessing)
            }

            if !message.isEmpty {
                Section {
                    Text(message).foregroundColor(isSuccess ? .green : .red)
                }
            }
        }
        .navigationTitle("Betting")
        .blockingProgress(isVisible: isProcessing, message: "Funding betting wallet...")
        .onAppear(perform: loadPlatforms)
    }

    private func loadPlatforms() {
        AppNetworkService.shared.requestObject("betting-plans.php", params: [:]) { result in
            if case .success(let body) = result {
                var list: [String] = []
                if let arr = body["BETTING_PROVIDERS"] as? [[String: Any]] {
                    list = arr.compactMap { bcString($0["PRODUCT_CODE"]).isEmpty ? bcString($0["provider"]) : bcString($0["PRODUCT_CODE"]) }
                } else if let arr = body["data"] as? [[String: Any]] {
                    list = arr.compactMap { bcString($0["provider"]).isEmpty ? bcString($0["name"]) : bcString($0["provider"]) }
                } else if let strArr = body["providers"] as? [String] {
                    list = strArr
                }
                list = list.filter { !$0.isEmpty }
                if list.isEmpty {
                    list = ["bet9ja", "sportybet", "1xbet", "betking", "msport", "bangbet"]
                }
                providers = list
                if selectedProvider.isEmpty { selectedProvider = list.first ?? "" }
            }
        }
    }

    private func verifyAccount() {
        isVerifying = true
        message = ""
        AppNetworkService.shared.requestObject("verify-betting.php", params: [
            "provider": selectedProvider,
            "customer_id": customerId.trimmingCharacters(in: .whitespacesAndNewlines)
        ]) { result in
            isVerifying = false
            switch result {
            case .success(let body):
                let name = bcString(body["Customer_Name"]).isEmpty
                    ? (bcString(body["name"]).isEmpty ? bcString(body["customer_name"]) : bcString(body["name"]))
                    : bcString(body["Customer_Name"])
                if !name.isEmpty {
                    verifiedName = name
                } else {
                    message = bcString(body["desc"]).isEmpty ? bcString(body["message"]) : bcString(body["desc"])
                    if message.isEmpty { message = "Could not verify betting customer ID." }
                    isSuccess = false
                }
            case .failure(let err):
                isSuccess = false
                message = err.localizedDescription
            }
        }
    }

    private func fundAccount() {
        guard let amt = Double(amount), amt > 0 else {
            isSuccess = false
            message = "Enter a valid amount."
            return
        }
        isProcessing = true
        message = ""
        AppNetworkService.shared.requestObject("betting.php", params: [
            "provider": selectedProvider,
            "customer_id": customerId.trimmingCharacters(in: .whitespacesAndNewlines),
            "amount": String(amt)
        ]) { result in
            isProcessing = false
            switch result {
            case .success(let body):
                let status = bcString(body["status"]).lowercased()
                let desc = bcString(body["desc"]).isEmpty ? bcString(body["message"]) : bcString(body["desc"])
                isSuccess = status.contains("success") || status.contains("pending")
                message = desc.isEmpty ? "Betting request processed." : desc
            case .failure(let err):
                isSuccess = false
                message = err.localizedDescription
            }
        }
    }
}
