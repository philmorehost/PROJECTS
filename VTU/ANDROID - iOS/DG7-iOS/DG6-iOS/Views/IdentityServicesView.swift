import SwiftUI

@MainActor
struct NINCardView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var nin = ""
    @State private var isProcessing = false
    @State private var result: [String: Any] = [:]
    @State private var errorMessage = ""

    var body: some View {
        Form {
            Section(header: Text("NIN Slip Lookup"),
                    footer: Text("A verification fee applies when retrieving official NIN details.")) {
                TextField("11-digit NIN", text: $nin)
                    .keyboardType(.numberPad)
            }

            Section {
                Button(action: lookup) {
                    Text("Retrieve NIN Details")
                        .bold()
                        .frame(maxWidth: .infinity)
                        .foregroundColor(brandTheme.onPrimary)
                }
                .listRowBackground(brandTheme.primary)
                .disabled(isProcessing)
            }

            if !errorMessage.isEmpty {
                Section {
                    Text(errorMessage).foregroundColor(.red).font(.caption)
                }
            }

            if !result.isEmpty {
                Section(header: Text("NIN Record")) {
                    let full = [bcString(result["firstname"]), bcString(result["middlename"]), bcString(result["lastname"])]
                        .filter { !$0.isEmpty }.joined(separator: " ")
                    Text("Name: \(full)").font(.headline)
                    Text("Date of Birth: \(bcString(result["birthdate"]))").font(.caption)
                    Text("Gender: \(bcString(result["gender"]))").font(.caption)
                    Text("Phone: \(bcString(result["phone"]))").font(.caption)
                    Text("Address: \(bcString(result["address"]))").font(.caption)
                    Text("Origin: \(bcString(result["state_of_origin"]))").font(.caption)
                }
            }
        }
        .navigationTitle("NIN Card Slip")
        .blockingProgress(isVisible: isProcessing, message: "Fetching NIN details...")
    }

    private func lookup() {
        let trimmed = nin.trimmingCharacters(in: .whitespacesAndNewlines)
        guard trimmed.count == 11 else {
            errorMessage = "Enter a valid 11-digit NIN."
            return
        }
        errorMessage = ""
        isProcessing = true
        AppNetworkService.shared.requestObject("nin-card.php", params: ["nin": trimmed]) { resp in
            isProcessing = false
            switch resp {
            case .success(let body):
                if bcString(body["status"]).lowercased() == "success" {
                    result = bcDict(body["data"])
                } else {
                    errorMessage = bcString(body["desc"]).isEmpty ? "NIN lookup failed." : bcString(body["desc"])
                }
            case .failure(let err):
                errorMessage = err.localizedDescription
            }
        }
    }
}

@MainActor
struct BVNVerifyView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var bvn = ""
    @State private var isProcessing = false
    @State private var result: [String: Any] = [:]
    @State private var errorMessage = ""

    var body: some View {
        Form {
            Section(header: Text("BVN Verification"),
                    footer: Text("A verification fee applies when validating a 11-digit BVN.")) {
                TextField("11-digit BVN", text: $bvn)
                    .keyboardType(.numberPad)
            }

            Section {
                Button(action: verify) {
                    Text("Verify BVN")
                        .bold()
                        .frame(maxWidth: .infinity)
                        .foregroundColor(brandTheme.onPrimary)
                }
                .listRowBackground(brandTheme.primary)
                .disabled(isProcessing)
            }

            if !errorMessage.isEmpty {
                Section {
                    Text(errorMessage).foregroundColor(.red).font(.caption)
                }
            }

            if !result.isEmpty {
                Section(header: Text("BVN Record")) {
                    let full = [bcString(result["firstname"]), bcString(result["middlename"]), bcString(result["lastname"])]
                        .filter { !$0.isEmpty }.joined(separator: " ")
                    Text("Name: \(full)").font(.headline)
                    Text("Date of Birth: \(bcString(result["date_of_birth"]))").font(.caption)
                    Text("Gender: \(bcString(result["gender"]))").font(.caption)
                    Text("Phone: \(bcString(result["phone"]))").font(.caption)
                    Text("Bank: \(bcString(result["bank_of_enrolment"]))").font(.caption)
                    Text("Level: \(bcString(result["level_of_account"]))").font(.caption)
                }
            }
        }
        .navigationTitle("BVN Verification")
        .blockingProgress(isVisible: isProcessing, message: "Verifying BVN...")
    }

    private func verify() {
        let trimmed = bvn.trimmingCharacters(in: .whitespacesAndNewlines)
        guard trimmed.count == 11 else {
            errorMessage = "Enter a valid 11-digit BVN."
            return
        }
        errorMessage = ""
        isProcessing = true
        AppNetworkService.shared.requestObject("bvn-verify.php", params: ["bvn": trimmed]) { resp in
            isProcessing = false
            switch resp {
            case .success(let body):
                if bcString(body["status"]).lowercased() == "success" {
                    result = body
                } else {
                    errorMessage = bcString(body["desc"]).isEmpty ? "BVN verification failed." : bcString(body["desc"])
                }
            case .failure(let err):
                errorMessage = err.localizedDescription
            }
        }
    }
}
