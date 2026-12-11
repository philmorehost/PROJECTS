import SwiftUI

@MainActor
struct ExamView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @State private var examBody = "WAEC"
    @State private var productsByExam: [String: [[String: Any]]] = [:]
    @State private var selectedExamType = ""
    @State private var selectedPrice = ""
    @State private var isLoading = true
    @State private var isProcessing = false
    @State private var resultMessage = ""
    @State private var isSuccess = false

    let examBodies = ["WAEC", "NECO", "NABTEB", "JAMB"]

    var currentProducts: [[String: Any]] {
        productsByExam[examBody.uppercased()] ?? []
    }

    var body: some View {
        Form {
            Section(header: Text("Exam Body")) {
                Picker("Exam", selection: $examBody) {
                    ForEach(examBodies, id: \.self) { Text($0).tag($0) }
                }
                .pickerStyle(SegmentedPickerStyle())
                .onChange(of: examBody) { _ in
                    syncFirstProduct()
                }
            }

            Section(header: Text("PIN Type")) {
                if isLoading {
                    ProgressView()
                } else if currentProducts.isEmpty {
                    Text("No products available for \(examBody)").font(.caption).foregroundColor(.secondary)
                } else {
                    Picker("Select PIN", selection: $selectedExamType) {
                        ForEach(currentProducts.indices, id: \.self) { idx in
                            let row = currentProducts[idx]
                            let type = bcString(row["EXAM_TYPE"]).isEmpty ? bcString(row["PRODUCT_CODE"]) : bcString(row["EXAM_TYPE"])
                            let amt = bcDouble(row["AMOUNT"])
                            Text("\(type) – \(bcNaira(amt))").tag(type)
                        }
                    }
                    .onChange(of: selectedExamType) { newVal in
                        if let match = currentProducts.first(where: { bcString($0["EXAM_TYPE"]) == newVal }) {
                            selectedPrice = bcString(match["AMOUNT"])
                        }
                    }
                    if !selectedPrice.isEmpty {
                        Text("Price: \(bcNaira(bcDouble(selectedPrice)))").font(.caption).foregroundColor(brandTheme.ink)
                    }
                }
            }

            Section {
                Button(action: purchase) {
                    Text("Buy Exam PIN")
                        .bold()
                        .frame(maxWidth: .infinity)
                        .foregroundColor(brandTheme.onPrimary)
                }
                .listRowBackground(brandTheme.primary)
                .disabled(selectedExamType.isEmpty || isProcessing)
            }

            if !resultMessage.isEmpty {
                Section(header: Text("Result")) {
                    Text(resultMessage)
                        .foregroundColor(isSuccess ? .green : .red)
                        .textSelection(.enabled)
                }
            }
        }
        .navigationTitle("Exam PINs")
        .blockingProgress(isVisible: isProcessing, message: "Purchasing Exam PIN...")
        .onAppear(perform: loadPlans)
    }

    private func loadPlans() {
        isLoading = true
        AppNetworkService.shared.requestObject("exam-plans.php", params: [:]) { result in
            isLoading = false
            if case .success(let body) = result {
                var mapped: [String: [[String: Any]]] = [:]
                for (k, v) in body {
                    if let arr = v as? [[String: Any]] {
                        mapped[k.uppercased()] = arr
                    }
                }
                if let nested = body["EXAM_TYPE"] as? [String: [[String: Any]]] {
                    for (k, v) in nested { mapped[k.uppercased()] = v }
                }
                productsByExam = mapped
                syncFirstProduct()
            }
        }
    }

    private func syncFirstProduct() {
        if let first = currentProducts.first {
            selectedExamType = bcString(first["EXAM_TYPE"]).isEmpty ? bcString(first["PRODUCT_CODE"]) : bcString(first["EXAM_TYPE"])
            selectedPrice = bcString(first["AMOUNT"])
        } else {
            selectedExamType = ""
            selectedPrice = ""
        }
    }

    private func purchase() {
        isProcessing = true
        resultMessage = ""
        AppNetworkService.shared.requestObject("exam.php", params: [
            "type": examBody.lowercased(),
            "quantity": selectedExamType
        ]) { result in
            isProcessing = false
            switch result {
            case .success(let body):
                let status = bcString(body["status"]).lowercased()
                let desc = bcString(body["response_desc"]).isEmpty ? bcString(body["desc"]) : bcString(body["response_desc"])
                let ref = bcString(body["ref"])
                isSuccess = status.contains("success") || status.contains("pending")
                resultMessage = ref.isEmpty ? desc : "Ref: \(ref)\n\(desc)"
            case .failure(let err):
                isSuccess = false
                resultMessage = err.localizedDescription
            }
        }
    }
}
