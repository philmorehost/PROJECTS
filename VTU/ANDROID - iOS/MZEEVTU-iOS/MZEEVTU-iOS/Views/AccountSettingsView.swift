import SwiftUI

@MainActor
struct AccountSettingsView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @EnvironmentObject var session: SessionManager
    @State private var firstname = ""
    @State private var lastname = ""
    @State private var homeAddress = ""
    @State private var metaLine = ""
    @State private var supportContact = ""
    @State private var chatEnabled = false
    @State private var deletionPending = false
    @State private var messages: [[String: Any]] = []
    @State private var draftMessage = ""
    @State private var deleteReason = ""
    @State private var deletePin = ""
    @State private var showDeleteConfirm = false
    @State private var feedback = ""
    @State private var isLoading = false

    var body: some View {
        Form {
            Section(header: Text("Profile Details")) {
                if !metaLine.isEmpty {
                    Text(metaLine).font(.caption).foregroundColor(.secondary)
                }
                TextField("First Name", text: $firstname)
                TextField("Last Name", text: $lastname)
                TextField("Home Address", text: $homeAddress)
                Button("Save Profile") { saveProfile() }
                    .foregroundColor(brandTheme.ink)
            }

            Section(header: Text("Security")) {
                NavigationLink("Identity Verification (KYC)", destination: KYCView())
                NavigationLink("Update Transaction PIN", destination: PinSetupView(onComplete: {
                    feedback = "Transaction PIN updated."
                }, onLogout: {
                    session.logout()
                }))
            }

            if chatEnabled {
                Section(header: Text("Live Support Chat"), footer: Text(supportContact)) {
                    if messages.isEmpty {
                        Text("Start a conversation with support.").font(.caption).foregroundColor(.secondary)
                    } else {
                        ForEach(Array(messages.suffix(10).enumerated()), id: \.offset) { _, row in
                            let sender = bcString(row["sender_name"]).isEmpty ? bcString(row["sender_type"]) : bcString(row["sender_name"])
                            let body = bcString(row["body"])
                            VStack(alignment: .leading, spacing: 2) {
                                Text(sender).font(.caption2.bold()).foregroundColor(brandTheme.ink)
                                Text(body).font(.caption)
                            }
                        }
                    }
                    TextField("Type a support message...", text: $draftMessage)
                    HStack {
                        Button("Send") { sendChat() }
                            .foregroundColor(brandTheme.ink)
                        Spacer()
                        Button("Human Agent") { escalateChat() }
                            .foregroundColor(.orange)
                    }
                }
            }

            Section(header: Text("Account Closure"),
                    footer: Text("Deleting your account submits a closure request reviewed by an administrator.")) {
                if deletionPending {
                    Text("Your account deletion request is pending review.")
                        .font(.caption).foregroundColor(.orange)
                } else {
                    Button("Request Account Deletion", role: .destructive) {
                        showDeleteConfirm = true
                    }
                }
            }

            if !feedback.isEmpty {
                Section {
                    Text(feedback).font(.caption).foregroundColor(.secondary)
                }
            }
        }
        .navigationTitle("Account Settings")
        .blockingProgress(isVisible: isLoading, message: "Updating account...")
        .onAppear(perform: loadOverview)
        .sheet(isPresented: $showDeleteConfirm) {
            NavigationView {
                Form {
                    Section(header: Text("Confirm Account Deletion")) {
                        TextField("Optional reason", text: $deleteReason)
                        SecureField("4-digit Transaction PIN", text: $deletePin)
                            .keyboardType(.numberPad)
                    }
                    Section {
                        Button("Submit Deletion Request", role: .destructive) {
                            submitDeletion()
                        }
                    }
                }
                .navigationTitle("Delete Account")
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) {
                        Button("Cancel") { showDeleteConfirm = false }
                    }
                }
            }
        }
    }

    private func loadOverview() {
        AppNetworkService.shared.requestObject("account-settings.php", params: [:]) { result in
            if case .success(let body) = result, bcString(body["status"]).lowercased() == "success" {
                let data = bcDict(body["data"])
                firstname = bcString(data["firstname"])
                lastname = bcString(data["lastname"])
                homeAddress = bcString(data["home_address"])
                let uname = bcString(data["username"])
                let email = bcString(data["email"])
                let pinSet = bcBool(data["security_pin_set"])
                let totp = bcBool(data["totp_enabled"])
                metaLine = "@\(uname) · \(email) · PIN: \(pinSet ? "Set" : "Unset") · 2FA: \(totp ? "On" : "Off")"
                let sEmail = bcString(data["support_email"])
                let sWa = bcString(data["support_whatsapp"])
                supportContact = [sEmail.isEmpty ? nil : "Email: \(sEmail)", sWa.isEmpty ? nil : "WhatsApp: \(sWa)"]
                    .compactMap { $0 }.joined(separator: " · ")
                chatEnabled = bcBool(data["chat_enabled"])
                deletionPending = bcBool(data["deletion_pending"])
                if chatEnabled { loadChat() }
            }
        }
    }

    private func saveProfile() {
        isLoading = true
        AppNetworkService.shared.requestObject("account-settings.php", params: [
            "action": "update_profile",
            "firstname": firstname,
            "lastname": lastname,
            "home_address": homeAddress
        ]) { result in
            isLoading = false
            switch result {
            case .success(let body):
                feedback = bcString(body["message"]).isEmpty ? "Updated." : bcString(body["message"])
            case .failure(let err):
                feedback = err.localizedDescription
            }
        }
    }

    private func loadChat() {
        AppNetworkService.shared.requestObject("account-settings.php", params: ["action": "support_open"]) { result in
            if case .success(let body) = result {
                messages = bcArray(body["messages"])
            }
        }
    }

    private func sendChat() {
        let msg = draftMessage.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !msg.isEmpty else { return }
        AppNetworkService.shared.requestObject("account-settings.php", params: [
            "action": "support_send",
            "message": msg
        ]) { result in
            if case .success(let body) = result, bcString(body["status"]).lowercased() == "success" {
                draftMessage = ""
                messages = bcArray(body["messages"])
            }
        }
    }

    private func escalateChat() {
        AppNetworkService.shared.requestObject("account-settings.php", params: ["action": "support_escalate"]) { result in
            if case .success(let body) = result {
                messages = bcArray(body["messages"])
                feedback = "Support team notified."
            }
        }
    }

    private func submitDeletion() {
        showDeleteConfirm = false
        isLoading = true
        AppNetworkService.shared.requestObject("account-settings.php", params: [
            "action": "delete_request",
            "reason": deleteReason,
            "pin": deletePin
        ]) { result in
            isLoading = false
            switch result {
            case .success(let body):
                feedback = bcString(body["message"])
                if bcString(body["status"]).lowercased() == "success" {
                    deletionPending = true
                }
            case .failure(let err):
                feedback = err.localizedDescription
            }
        }
    }
}
