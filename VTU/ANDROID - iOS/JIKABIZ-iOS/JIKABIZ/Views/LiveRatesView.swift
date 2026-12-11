import SwiftUI

@MainActor
struct LiveRatesView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var currencies = ["USD", "NGN", "GBP", "EUR", "GHS", "ZAR", "CAD", "KES", "AED"]
    @State private var fromCurrency = "USD"
    @State private var toCurrency = "NGN"
    @State private var amount = "100"
    @State private var isLoading = false
    @State private var quoteResult = ""
    @State private var quoteRate = ""
    @State private var errorMessage = ""

    var body: some View {
        Form {
            Section(header: Text("Currency Pair"), footer: Text("Indicative conversion quote only. No wallet funds are moved.")) {
                Picker("From", selection: $fromCurrency) {
                    ForEach(currencies, id: \.self) { Text($0).tag($0) }
                }
                Picker("To", selection: $toCurrency) {
                    ForEach(currencies, id: \.self) { Text($0).tag($0) }
                }
                Button("Swap Currencies") {
                    let prev = fromCurrency
                    fromCurrency = toCurrency
                    toCurrency = prev
                }
                .foregroundColor(brandTheme.ink)
                TextField("Amount", text: $amount)
                    .keyboardType(.decimalPad)
            }

            Section {
                Button(action: fetchQuote) {
                    if isLoading {
                        ProgressView().frame(maxWidth: .infinity)
                    } else {
                        Text("Get Live Rate")
                            .bold()
                            .frame(maxWidth: .infinity)
                            .foregroundColor(brandTheme.onPrimary)
                    }
                }
                .listRowBackground(brandTheme.primary)
                .disabled(isLoading)
            }

            if !quoteResult.isEmpty {
                Section(header: Text("Indicative Quote")) {
                    Text(quoteResult).font(.title2.bold()).foregroundColor(brandTheme.ink)
                    if !quoteRate.isEmpty {
                        Text(quoteRate).font(.caption).foregroundColor(.secondary)
                    }
                }
            }

            if !errorMessage.isEmpty {
                Section {
                    Text(errorMessage).foregroundColor(.red).font(.caption)
                }
            }
        }
        .navigationTitle("Live Currency Converter")
        .onAppear(perform: loadCurrencies)
    }

    private func loadCurrencies() {
        AppNetworkService.shared.requestObject("live-rates.php", params: [:]) { result in
            if case .success(let body) = result,
               bcString(body["status"]).lowercased() == "success",
               let list = body["currencies"] as? [String], !list.isEmpty {
                currencies = list
            }
        }
    }

    private func fetchQuote() {
        let trimmed = amount.trimmingCharacters(in: .whitespacesAndNewlines)
        guard let val = Double(trimmed), val > 0 else {
            errorMessage = "Enter a valid amount greater than zero."
            return
        }
        errorMessage = ""
        isLoading = true
        AppNetworkService.shared.requestObject("live-rates.php", params: [
            "action": "quote",
            "from": fromCurrency,
            "to": toCurrency,
            "amount": String(val)
        ]) { result in
            isLoading = false
            switch result {
            case .success(let body):
                if bcString(body["status"]).lowercased() == "success" {
                    let rate = bcDouble(body["rate"])
                    let res = bcDouble(body["result"])
                    let asOf = bcString(body["as_of"])
                    quoteResult = String(format: "%.2f %@", res, toCurrency)
                    quoteRate = String(format: "1 %@ = %.4f %@ (%@)", fromCurrency, rate, toCurrency, asOf)
                } else {
                    errorMessage = bcString(body["message"]).isEmpty ? "Live rate unavailable." : bcString(body["message"])
                }
            case .failure(let err):
                errorMessage = err.localizedDescription
            }
        }
    }
}
