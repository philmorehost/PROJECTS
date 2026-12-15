import SwiftUI

private struct BankItem: Decodable, Identifiable, Hashable {
    var id: String { bankCode }
    let bankCode: String
    let bankName: String
}

@MainActor
struct ShareFundView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var recipient = ""
    @State private var amount = ""
    @State private var pin = ""
    @State private var otp = ""
    @State private var otpRequested = false
    @State private var isProcessing = false
    @State private var feedback = ""
    @State private var isSuccess = false

    var body: some View {
        Form {
            Section(header: Text("Transfer to Wallet User")) {
                TextField("Recipient Username", text: $recipient)
                    .autocapitalization(.none)
                TextField("Amount (NGN)", text: $amount)
                    .keyboardType(.decimalPad)
                SecureField("4-digit Transaction PIN", text: $pin)
                    .keyboardType(.numberPad)
            }

            if otpRequested {
                Section(header: Text("Email Verification Code")) {
                    TextField("6-digit Code from Email", text: $otp)
                        .keyboardType(.numberPad)
                }
            }

            Section {
                Button(action: otpRequested ? sendFunds : requestOtp) {
                    Text(otpRequested ? "Confirm & Send Funds" : "Send Verification Code")
                        .bold()
                        .frame(maxWidth: .infinity)
                        .foregroundColor(brandTheme.onPrimary)
                }
                .listRowBackground(brandTheme.primary)
                .disabled(isProcessing)
            }

            if !feedback.isEmpty {
                Section {
                    Text(feedback).foregroundColor(isSuccess ? .green : .red)
                }
            }
        }
        .navigationTitle("Share Fund")
        .blockingProgress(isVisible: isProcessing, message: otpRequested ? "Sending funds..." : "Requesting verification code...")
    }

    private func requestOtp() {
        let user = recipient.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !user.isEmpty, let amt = Double(amount), amt > 0, pin.count == 4 else {
            isSuccess = false
            feedback = "Enter recipient username, valid amount, and 4-digit PIN."
            return
        }
        isProcessing = true
        feedback = ""
        AppNetworkService.shared.requestObject("share-fund-otp.php", params: [
            "user": user,
            "amount": String(amt),
            "pin": pin
        ]) { result in
            isProcessing = false
            switch result {
            case .success(let body):
                let status = bcString(body["status"]).lowercased()
                let msg = bcString(body["message"]).isEmpty ? bcString(body["desc"]) : bcString(body["message"])
                if status.contains("success") {
                    otpRequested = true
                    isSuccess = true
                    feedback = msg.isEmpty ? "Verification code sent to your email." : msg
                } else {
                    isSuccess = false
                    feedback = msg
                }
            case .failure(let err):
                isSuccess = false
                feedback = err.localizedDescription
            }
        }
    }

    private func sendFunds() {
        guard otp.count == 6 else {
            isSuccess = false
            feedback = "Enter the 6-digit verification code sent to your email."
            return
        }
        isProcessing = true
        feedback = ""
        AppNetworkService.shared.requestObject("share-fund.php", params: [
            "user": recipient.trimmingCharacters(in: .whitespacesAndNewlines),
            "amount": amount.trimmingCharacters(in: .whitespacesAndNewlines),
            "pin": pin,
            "otp": otp
        ]) { result in
            isProcessing = false
            switch result {
            case .success(let body):
                let status = bcString(body["status"]).lowercased()
                let msg = bcString(body["message"]).isEmpty ? bcString(body["desc"]) : bcString(body["message"])
                isSuccess = status.contains("success")
                feedback = msg
                if isSuccess {
                    otpRequested = false
                    otp = ""
                    amount = ""
                }
            case .failure(let err):
                isSuccess = false
                feedback = err.localizedDescription
            }
        }
    }
}

@MainActor
struct WithdrawView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var banks: [BankItem] = []
    @State private var searchText = ""
    @State private var selectedBankCode = ""
    @State private var selectedBankName = ""
    @State private var accountNumber = ""
    @State private var verifiedName = ""
    @State private var verifiedBankCode = ""
    @State private var verifiedEnquiryId = ""
    @State private var amount = ""
    @State private var pin = ""
    @State private var stepUpMode = ""
    @State private var stepUpCode = ""
    @State private var isVerifying = false
    @State private var isProcessing = false
    @State private var feedback = ""
    @State private var isSuccess = false

    private var filteredBanks: [BankItem] {
        let q = searchText.trimmingCharacters(in: .whitespacesAndNewlines).lowercased()
        if q.isEmpty { return Array(banks.prefix(40)) }
        return Array(banks.filter { $0.bankName.lowercased().contains(q) }.prefix(40))
    }

    var body: some View {
        Form {
            Section(header: Text("Destination Bank")) {
                TextField("Search bank name...", text: $searchText)
                Picker("Bank", selection: $selectedBankCode) {
                    Text("Select bank").tag("")
                    ForEach(filteredBanks) { bank in
                        Text(bank.bankName).tag(bank.bankCode)
                    }
                }
                .onChange(of: selectedBankCode) { _ in
                    selectedBankName = banks.first(where: { $0.bankCode == selectedBankCode })?.bankName ?? ""
                    verifiedName = ""
                    verifiedBankCode = ""
                    verifiedEnquiryId = ""
                    stepUpMode = ""
                    stepUpCode = ""
                }

                TextField("10-digit Account Number", text: $accountNumber)
                    .keyboardType(.numberPad)
                    .onChange(of: accountNumber) { val in
                        verifiedName = ""
                        verifiedBankCode = ""
                        verifiedEnquiryId = ""
                        stepUpMode = ""
                        stepUpCode = ""
                        if val.count == 10 && !selectedBankCode.isEmpty {
                            verifyBank()
                        }
                    }

                Button(action: verifyBank) {
                    HStack {
                        if isVerifying { ProgressView() }
                        Text("Verify Bank Account").foregroundColor(brandTheme.ink)
                    }
                }
                .disabled(selectedBankCode.isEmpty || accountNumber.count != 10 || isVerifying)

                if !verifiedName.isEmpty {
                    Text("Verified: \(verifiedName)")
                        .font(.subheadline.bold())
                        .foregroundColor(.green)
                }
            }

            Section(header: Text("Withdrawal Amount")) {
                TextField("Amount (NGN)", text: $amount)
                    .keyboardType(.decimalPad)
                SecureField("4-digit Transaction PIN", text: $pin)
                    .keyboardType(.numberPad)
                if !stepUpMode.isEmpty {
                    TextField(stepUpMode == "totp" ? "6-digit Authenticator Code" : "6-digit Email OTP", text: $stepUpCode)
                        .keyboardType(.numberPad)
                }
            }

            Section {
                Button(action: submitWithdraw) {
                    Text("Withdraw to Bank")
                        .bold()
                        .frame(maxWidth: .infinity)
                        .foregroundColor(brandTheme.onPrimary)
                }
                .listRowBackground(brandTheme.primary)
                .disabled(verifiedName.isEmpty || isProcessing)
            }

            if !feedback.isEmpty {
                Section {
                    Text(feedback).foregroundColor(isSuccess ? .green : .red)
                }
            }
        }
        .navigationTitle("Bank Withdrawal")
        .blockingProgress(isVisible: isProcessing, message: "Processing withdrawal...")
        .onAppear(perform: loadBanks)
    }

    private func loadBanks() {
        guard banks.isEmpty else { return }
        if let url = Bundle.main.url(forResource: "banks", withExtension: "json"),
           let data = try? Data(contentsOf: url),
           let decoded = try? JSONDecoder().decode([BankItem].self, from: data), !decoded.isEmpty {
            banks = decoded
            return
        }
        banks = [
            BankItem(bankCode: "044", bankName: "Access Bank"),
            BankItem(bankCode: "058", bankName: "GTBank"),
            BankItem(bankCode: "011", bankName: "First Bank"),
            BankItem(bankCode: "033", bankName: "UBA"),
            BankItem(bankCode: "057", bankName: "Zenith Bank"),
            BankItem(bankCode: "090267", bankName: "Kuda Microfinance Bank"),
            BankItem(bankCode: "999992", bankName: "OPay"),
            BankItem(bankCode: "999991", bankName: "PalmPay")
        ]
    }

    private func verifyBank() {
        isVerifying = true
        feedback = ""
        verifiedName = ""
        verifiedBankCode = ""
        verifiedEnquiryId = ""
        AppNetworkService.shared.requestObject("verify-bank.php", params: [
            "bank_code": selectedBankCode,
            "account_number": accountNumber.trimmingCharacters(in: .whitespacesAndNewlines)
        ]) { result in
            isVerifying = false
            switch result {
            case .success(let body):
                let name = bcString(body["account_name"]).isEmpty ? bcString(body["name"]) : bcString(body["account_name"])
                let mapped = bcString(body["mapped_bank_code"]).isEmpty ? bcString(body["bank_code"]) : bcString(body["mapped_bank_code"])
                let enqId = bcString(body["enquiry_id"])
                if !name.isEmpty {
                    verifiedName = name
                    verifiedBankCode = mapped.isEmpty ? selectedBankCode : mapped
                    verifiedEnquiryId = enqId
                } else {
                    isSuccess = false
                    let errMsg = bcString(body["message"]).isEmpty ? bcString(body["desc"]) : bcString(body["message"])
                    feedback = errMsg.isEmpty ? "Account could not be verified." : errMsg
                }
            case .failure(let err):
                isSuccess = false
                feedback = err.localizedDescription
            }
        }
    }

    private func submitWithdraw() {
        guard let amt = Double(amount), amt > 0, pin.count == 4 else {
            isSuccess = false
            feedback = "Enter a valid amount and 4-digit Transaction PIN."
            return
        }
        isProcessing = true
        feedback = ""
        var params: [String: String] = [
            "bank_code": verifiedBankCode.isEmpty ? selectedBankCode : verifiedBankCode,
            "account_number": accountNumber.trimmingCharacters(in: .whitespacesAndNewlines),
            "account_name": verifiedName,
            "enquiry_id": verifiedEnquiryId,
            "narration": "Wallet Withdrawal",
            "amount": String(amt),
            "pin": pin
        ]
        let trimmedStepUp = stepUpCode.trimmingCharacters(in: .whitespacesAndNewlines)
        if !trimmedStepUp.isEmpty {
            if stepUpMode == "totp" {
                params["totp_code"] = trimmedStepUp
            } else {
                params["otp_code"] = trimmedStepUp
            }
        }
        AppNetworkService.shared.requestObject("withdrawal.php", params: params) { result in
            isProcessing = false
            switch result {
            case .success(let body):
                let status = bcString(body["status"]).lowercased()
                let code = bcString(body["code"]).lowercased()
                let msg = bcString(body["message"]).isEmpty ? bcString(body["desc"]) : bcString(body["message"])
                isSuccess = status.contains("success")
                if !isSuccess && (code == "otp_required" || code == "otp_invalid" || code == "totp_required" || code == "totp_invalid") {
                    stepUpMode = code.hasPrefix("totp") ? "totp" : "otp"
                }
                feedback = msg
            case .failure(let err):
                isSuccess = false
                feedback = err.localizedDescription
            }
        }
    }
}
