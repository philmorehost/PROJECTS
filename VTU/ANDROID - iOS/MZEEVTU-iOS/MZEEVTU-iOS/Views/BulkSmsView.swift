import SwiftUI

@MainActor
struct BulkSmsView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var senderIds: [String] = []
    @State private var selectedSender = ""
    @State private var selectedNetwork = "mtn"
    @State private var recipients = ""
    @State private var textBody = ""
    @State private var showNewSender = false
    @State private var newSenderId = ""
    @State private var sampleMessage = ""
    @State private var isProcessing = false
    @State private var feedback = ""
    @State private var isSuccess = false

    let networks = ["mtn", "airtel", "glo", "9mobile"]

    var body: some View {
        Form {
            Section(header: Text("Sender & Network")) {
                if senderIds.isEmpty {
                    Text("No approved Sender IDs loaded yet.").font(.caption).foregroundColor(.secondary)
                } else {
                    Picker("Sender ID", selection: $selectedSender) {
                        ForEach(senderIds, id: \.self) { Text($0).tag($0) }
                    }
                }
                Button("Register New Sender ID") { showNewSender = true }
                    .foregroundColor(brandTheme.ink)
                Picker("Network", selection: $selectedNetwork) {
                    ForEach(networks, id: \.self) { Text($0.uppercased()).tag($0) }
                }
                .pickerStyle(SegmentedPickerStyle())
            }

            Section(header: Text("Recipients & Message"),
                    footer: Text("Characters: \(textBody.count) (max 459 across 3 pages)")) {
                TextField("Phone numbers (comma-separated)", text: $recipients)
                TextEditor(text: $textBody)
                    .frame(minHeight: 90)
            }

            Section {
                Button(action: sendSms) {
                    Text("Send Bulk SMS")
                        .bold()
                        .frame(maxWidth: .infinity)
                        .foregroundColor(brandTheme.onPrimary)
                }
                .listRowBackground(brandTheme.primary)
                .disabled(isProcessing || selectedSender.isEmpty)
            }

            if !feedback.isEmpty {
                Section {
                    Text(feedback).foregroundColor(isSuccess ? .green : .red)
                }
            }
        }
        .navigationTitle("Bulk SMS")
        .blockingProgress(isVisible: isProcessing, message: "Sending SMS...")
        .onAppear(perform: loadSenderIds)
        .sheet(isPresented: $showNewSender) {
            NavigationView {
                Form {
                    Section(header: Text("Submit Sender ID for Approval")) {
                        TextField("Sender ID (max 11 chars)", text: $newSenderId)
                        TextField("Sample Message", text: $sampleMessage)
                    }
                    Section {
                        Button("Submit") { submitSenderId() }
                            .foregroundColor(brandTheme.ink)
                    }
                }
                .navigationTitle("New Sender ID")
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) {
                        Button("Cancel") { showNewSender = false }
                    }
                }
            }
        }
    }

    private func loadSenderIds() {
        AppNetworkService.shared.requestObject("sms-sender-ids.php", params: [:]) { result in
            if case .success(let body) = result {
                var list: [String] = []
                if let arr = body["sender_ids"] as? [[String: Any]] {
                    list = arr.compactMap { bcString($0["sender_id"]) }
                } else if let strArr = body["sender_ids"] as? [String] {
                    list = strArr
                } else if let arr = body["data"] as? [[String: Any]] {
                    list = arr.compactMap { bcString($0["sender_id"]) }
                }
                list = list.filter { !$0.isEmpty }
                senderIds = list
                if selectedSender.isEmpty { selectedSender = list.first ?? "" }
            }
        }
    }

    private func submitSenderId() {
        let sid = newSenderId.trimmingCharacters(in: .whitespacesAndNewlines)
        let sample = sampleMessage.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !sid.isEmpty, !sample.isEmpty else { return }
        showNewSender = false
        AppNetworkService.shared.requestObject("submit-sender-id.php", params: [
            "sender_id": sid,
            "sample_message": sample
        ]) { result in
            switch result {
            case .success(let body):
                isSuccess = bcString(body["status"]).lowercased() == "success"
                feedback = bcString(body["message"])
                if isSuccess { loadSenderIds() }
            case .failure(let err):
                isSuccess = false
                feedback = err.localizedDescription
            }
        }
    }

    private func sendSms() {
        guard !recipients.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty,
              !textBody.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty else {
            isSuccess = false
            feedback = "Enter recipients and message body."
            return
        }
        isProcessing = true
        feedback = ""
        AppNetworkService.shared.requestObject("sms.php", params: [
            "sender_id": selectedSender,
            "network": selectedNetwork,
            "phone_number": recipients,
            "message": textBody,
            "type": "standard_sms"
        ]) { result in
            isProcessing = false
            switch result {
            case .success(let body):
                let status = bcString(body["status"]).lowercased()
                let desc = bcString(body["desc"]).isEmpty ? bcString(body["message"]) : bcString(body["desc"])
                isSuccess = status.contains("success")
                feedback = desc.isEmpty ? "SMS processed." : desc
            case .failure(let err):
                isSuccess = false
                feedback = err.localizedDescription
            }
        }
    }
}
