import SwiftUI
import UIKit

@MainActor
struct ReceiveView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var amount = ""
    @State private var payerEmail = ""
    @State private var isLoading = false
    @State private var reference = ""
    @State private var paymentLink = ""
    @State private var feedbackMessage = ""
    @State private var showShare = false

    var body: some View {
        Form {
            Section(header: Text("Create NGN Payment Link"),
                    footer: Text("Share only the generated payment link. Never share your PIN, OTP, or password.")) {
                TextField("Amount (NGN)", text: $amount)
                    .keyboardType(.decimalPad)
                TextField("Payer Email Address", text: $payerEmail)
                    .keyboardType(.emailAddress)
                    .autocapitalization(.none)
            }

            Section {
                Button(action: createLink) {
                    if isLoading {
                        ProgressView().frame(maxWidth: .infinity)
                    } else {
                        Text("Create Payment Link")
                            .bold()
                            .frame(maxWidth: .infinity)
                            .foregroundColor(brandTheme.onPrimary)
                    }
                }
                .listRowBackground(brandTheme.primary)
                .disabled(isLoading)
            }

            if !paymentLink.isEmpty {
                Section(header: Text("Ready to Share")) {
                    Text("Reference: \(reference)").font(.subheadline.bold())
                    Text(paymentLink).font(.caption).foregroundColor(brandTheme.ink).textSelection(.enabled)
                    Button("Copy Payment Link") {
                        UIPasteboard.general.string = paymentLink
                        feedbackMessage = "Payment link copied to clipboard."
                    }
                    .foregroundColor(brandTheme.ink)
                    Button("Share Payment Link") {
                        showShare = true
                    }
                    .foregroundColor(brandTheme.ink)
                }
            }

            if !feedbackMessage.isEmpty {
                Section {
                    Text(feedbackMessage).font(.caption).foregroundColor(.secondary)
                }
            }
        }
        .navigationTitle("Receive by Link")
        .sheet(isPresented: $showShare) {
            BCShareSheet(items: ["Please pay using this secure link: \(paymentLink)"])
        }
    }

    private func createLink() {
        let amt = amount.trimmingCharacters(in: .whitespacesAndNewlines)
        let email = payerEmail.trimmingCharacters(in: .whitespacesAndNewlines)
        guard let num = Double(amt), num >= 1 else {
            feedbackMessage = "Enter a valid amount of at least NGN 1."
            return
        }
        guard email.contains("@"), email.contains(".") else {
            feedbackMessage = "Enter a valid payer email address."
            return
        }
        feedbackMessage = ""
        isLoading = true
        AppNetworkService.shared.requestObject("receive.php", params: [
            "action": "create",
            "amount": amt,
            "payer_email": email
        ]) { result in
            isLoading = false
            switch result {
            case .success(let body):
                if bcString(body["status"]).lowercased() == "success" {
                    reference = bcString(body["reference"])
                    paymentLink = bcString(body["payment_link"])
                    feedbackMessage = bcString(body["message"])
                } else {
                    feedbackMessage = bcString(body["message"]).isEmpty ? "Could not generate payment link." : bcString(body["message"])
                }
            case .failure(let err):
                feedbackMessage = err.localizedDescription
            }
        }
    }
}
