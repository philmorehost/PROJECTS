import SwiftUI
import WebKit
import LocalAuthentication

struct MobileService: Identifiable, Codable {
    let id: String
    let title: String
    let group: String
}
private struct HomeShortcutTile: Identifiable {
    let id: String
    let title: String
    let icon: String
    let destination: AnyView
}
struct MobileWallet: Identifiable {
    var id: String { code }
    let code: String
    let balance: String
}
@MainActor
struct DashboardView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    @ObservedObject private var complianceGate = ComplianceGateState.shared
    @ObservedObject private var onboarding = OnboardingState.shared
    @EnvironmentObject var session: SessionManager
    @Environment(\.scenePhase) private var scenePhase
    @State private var name = ""
    @State private var wallets: [MobileWallet] = []
    @State private var services: [MobileService] = {
        guard let data = UserDefaults.standard.data(forKey: "cached_mobile_services"),
              let decoded = try? JSONDecoder().decode([MobileService].self, from: data) else { return [] }
        return decoded
    }()
    @State private var servicesLoaded = UserDefaults.standard.bool(forKey: "cached_mobile_services_loaded")
    @State private var manualFundingEnabled: Bool? = UserDefaults.standard.object(forKey: "cached_manual_funding_enabled") as? Bool
    @State private var selectedCurrency = "NGN"
    @State private var balanceVisible = true
    @State private var profileBalance: Double = UserDefaults.standard.double(forKey: "cached_ngn_balance")
    @State private var hasAuthoritativeWallets = false
    @State private var recent: [[String: Any]] = []
    @State private var error = ""
    @State private var portal: MobileService?
    @State private var showLiveRates = false
    @State private var receipt: MobileReceipt?
    @State private var showNotifications = false
    @State private var showBiometricOptInAlert = false
    @State private var locked = UserDefaults.standard.bool(forKey: "mobile_biometric_lock")
    @State private var promoAd: PromoAdData?
    @State private var promoTargetSlug = ""
    @State private var showPromoDestination = false
    @State private var spendMilestone: [String: Any]?
    private static var lastShownPromoKey = ""
    private var orange: Color { brandTheme.ink }

    var body: some View {
        ZStack {
            TabView {
                NavigationView {
                    ScrollView {
                        VStack(spacing: 18) {
                            hero
                            NavigationLink(destination: LiveRatesView(), isActive: $showLiveRates) { EmptyView() }
                            NavigationLink(destination: Group { if let v = nativeView(for: promoTargetSlug) { v } else { EmptyView() } }, isActive: $showPromoDestination) { EmptyView() }
                            if !enabledHomeTiles.isEmpty {
                                LazyVGrid(
                                    columns: Array(repeating: GridItem(.flexible(), spacing: 8), count: min(enabledHomeTiles.count, 4)),
                                    spacing: 8
                                ) {
                                    ForEach(enabledHomeTiles) { item in
                                        NavigationLink(destination: item.destination) {
                                            tile(item.title, item.icon, item.id)
                                        }
                                    }
                                }
                            }
                            if hasService("intl_airtime") {
                                NavigationLink(destination: GlobalAirtimeView()) {
                                    HStack(spacing: 10) {
                                        Image(systemName: "phone.arrow.up.right")
                                            .foregroundColor(brandTheme.ink)
                                        Text("Global Airtime · Top up 170+ countries in Naira")
                                            .font(.caption.bold())
                                            .foregroundColor(brandTheme.onSurface)
                                        Spacer()
                                        Image(systemName: "chevron.right")
                                            .font(.caption2)
                                            .foregroundColor(.secondary)
                                    }
                                    .padding(.horizontal, 14)
                                    .padding(.vertical, 12)
                                    .background(brandTheme.surface)
                                    .cornerRadius(16)
                                }
                            }
                            if let ms = spendMilestone {
                                NavigationLink(destination: PointsHistoryView()) {
                                    SpendMilestoneCard(data: ms)
                                }
                            }
                            transactionCard
                            if !error.isEmpty { Text(error).font(.caption).foregroundColor(.orange).padding() }
                        }.padding(16)
                    }
                    .background(brandTheme.background.ignoresSafeArea())
                    .navigationBarHidden(true)
                    .refreshable { reload() }
                }.tabItem { Label("Home", systemImage: "house.fill") }
                if !servicesLoaded || !services.isEmpty {
                    NavigationView { serviceList(group: nil).navigationTitle("All services") }
                        .tabItem { Label("Services", systemImage: "square.grid.2x2") }
                }
                NavigationView { TransactionHistoryView() }
                    .tabItem { Label("History", systemImage: "clock") }
                NavigationView { account }
                    .tabItem { Label("Account", systemImage: "person.crop.circle") }
            }.accentColor(orange)
            if locked {
                Color.black.ignoresSafeArea()
                VStack(spacing: 24) {
                    Image(systemName: "faceid").font(.system(size: 54)).foregroundColor(orange)
                    Text("Unlock your account").foregroundColor(.white).font(.title2.bold())
                    Button("Unlock securely") { authenticate(enable: false) }.buttonStyle(.borderedProminent)
                    Button("Sign out") { session.logout() }
                }
            }
            if !locked, let activeAd = promoAd {
                PromoAdOverlayView(
                    ad: activeAd,
                    onClose: { promoAd = nil },
                    onCta: { slug in
                        promoAd = nil
                        if nativeView(for: slug) != nil {
                            promoTargetSlug = slug
                            showPromoDestination = true
                        } else {
                            open(slug)
                        }
                    }
                )
            }
        }
        .sheet(item: $portal, onDismiss: { reload() }) { service in MobilePortalView(service: service) }
        .sheet(item: $receipt) { item in MobileReceiptView(receipt: item) }
        .sheet(isPresented: $showNotifications) { ComplianceNotificationsSheet() }
        .alert("Enable Face ID / Touch ID Sign-In?", isPresented: $showBiometricOptInAlert) {
            Button("Enable") {
                onboarding.markBiometricPromptNeeded(false)
                authenticate(enable: true)
            }
            Button("Not Now", role: .cancel) {
                onboarding.markBiometricPromptNeeded(false)
                UserDefaults.standard.set(true, forKey: "biometric_prompt_dismissed")
            }
        } message: {
            Text("Use Face ID or Touch ID on this device for faster sign-in and wallet lock.")
        }
        .onAppear {
            reload()
            ComplianceGateState.shared.refresh()
            if locked { authenticate(enable: false) }
            else if onboarding.biometricPromptNeeded
                && !AppNetworkService.shared.biometricEnabled
                && !UserDefaults.standard.bool(forKey: "biometric_prompt_dismissed") {
                var err: NSError?
                if LAContext().canEvaluatePolicy(.deviceOwnerAuthenticationWithBiometrics, error: &err) {
                    showBiometricOptInAlert = true
                } else {
                    onboarding.markBiometricPromptNeeded(false)
                }
            }
        }
        .onChange(of: scenePhase) { phase in
            if phase == .background && UserDefaults.standard.bool(forKey: "mobile_biometric_lock") { locked = true }
            if phase == .active && locked { authenticate(enable: false) }
        }
    }
    private var hero: some View {
        VStack(alignment: .leading, spacing: 20) {
            HStack {
                Image(systemName: "person.crop.circle.fill").font(.title)
                Text(name.isEmpty ? "Welcome back" : "Hello, \(name)").font(.headline)
                Spacer()
                Button { showNotifications = true } label: {
                    ZStack(alignment: .topTrailing) {
                        Image(systemName: "bell").padding(12).background(brandTheme.primary).clipShape(Circle())
                        if complianceGate.unreadNotifications > 0 {
                            Circle().fill(Color.red).frame(width: 10, height: 10).offset(x: -2, y: 2)
                        }
                    }
                }.accessibilityLabel("Account and notifications")
            }
            HStack {
                Button { balanceVisible.toggle() } label: { Label("Wallet balance", systemImage: balanceVisible ? "eye" : "eye.slash").font(.caption) }
                Spacer()
                Menu {
                    ForEach(wallets) { wallet in Button(wallet.code) { selectedCurrency = wallet.code } }
                    if hasService("fx") {
                        Button("Live currency conversion") { showLiveRates = true }
                    }
                } label: { HStack { Text(selectedCurrency); Image(systemName: "chevron.down") }.font(.caption.bold()).padding(10).background(brandTheme.primary).clipShape(Capsule()) }
                .accessibilityLabel("Switch existing currency wallet")
            }
            Text(balanceText).font(.system(size: 39, weight: .bold, design: .rounded)).minimumScaleFactor(0.5).lineLimit(1).padding(.vertical, 8)
            if balanceVisible && selectedCurrency == "NGN" && recent.count > 1 {
                MobileBalanceLine(values: recent.reversed().compactMap { MobileReceipt.number($0["balance_after"]) })
                    .stroke(brandTheme.onPrimary, style: StrokeStyle(lineWidth: 2.5, lineCap: .round))
                    .frame(height: 62).accessibilityLabel("Recent recorded naira balance trend")
            } else { Text("Your money. Your next move.").font(.caption).frame(height: 40) }
            HStack(spacing: 8) {
                if hasGroup("Send") {
                    NavigationLink(destination: serviceList(group: "Send")) { quick("Send", "arrow.up.right").frame(maxWidth: .infinity) }
                }
                if hasService("invoice") {
                    NavigationLink(destination: ReceiveView()) { quick("Receive", "arrow.down.left").frame(maxWidth: .infinity) }
                }
                if !servicesLoaded || hasService("fund") || hasService("accounts") {
                    NavigationLink(destination: FundWalletView()) { quick("Top up", "plus").frame(maxWidth: .infinity) }
                }
                if !services.isEmpty {
                    NavigationLink(destination: serviceList(group: nil)) { quick("More", "ellipsis").frame(maxWidth: .infinity) }
                }
            }
        }
        .foregroundColor(brandTheme.onPrimary).tint(brandTheme.onPrimary).padding(24)
        .background(brandTheme.primary)
        .cornerRadius(32)
    }
    private func hasService(_ slug: String) -> Bool {
        servicesLoaded && services.contains(where: { $0.id == slug })
    }
    private func hasGroup(_ group: String) -> Bool {
        servicesLoaded && services.contains(where: { $0.group == group })
    }
    private var enabledHomeTiles: [HomeShortcutTile] {
        guard servicesLoaded else { return [] }
        var items: [HomeShortcutTile] = []
        if hasService("crypto") {
            items.append(HomeShortcutTile(id: "crypto", title: "Crypto", icon: "bitcoinsign.circle", destination: AnyView(CryptoView())))
        }
        if hasService("cards") || hasService("giftcards") {
            items.append(HomeShortcutTile(id: "cards_group", title: "Cards", icon: "creditcard", destination: AnyView(serviceList(group: "Cards"))))
        }
        if hasService("finpay") {
            items.append(HomeShortcutTile(id: "finpay", title: "FinPay", icon: "arrow.left.arrow.right.circle", destination: AnyView(FinPayView())))
        }
        if hasService("airtime") || hasService("intl_airtime") {
            items.append(HomeShortcutTile(id: "airtime_group", title: "Airtime", icon: "phone.fill", destination: AnyView(serviceList(group: nil, slugs: ["airtime", "intl_airtime"], title: "Airtime"))))
        }
        if hasService("data") {
            items.append(HomeShortcutTile(id: "data", title: "Data", icon: "wifi", destination: AnyView(DataView())))
        }
        if hasService("cable") || hasService("electric") || hasService("exam") || hasService("betting") {
            items.append(HomeShortcutTile(id: "utility_group", title: "Utility", icon: "bolt.fill", destination: AnyView(serviceList(group: nil, slugs: ["cable", "electric", "exam", "betting"], title: "Utility"))))
        }
        if hasGroup("VTU") {
            items.append(HomeShortcutTile(id: "vtu", title: "VTU", icon: "square.grid.2x2", destination: AnyView(serviceList(group: "VTU"))))
        }
        if hasService("international") {
            items.append(HomeShortcutTile(id: "international", title: "Send Abroad", icon: "globe", destination: AnyView(IntlTransferView())))
        }
        if hasService("tuition") {
            items.append(HomeShortcutTile(id: "tuition", title: "Tuition", icon: "graduationcap", destination: AnyView(TuitionView())))
        }
        if hasService("esim") {
            items.append(HomeShortcutTile(id: "esim", title: "eSIM", icon: "simcard", destination: AnyView(EsimView())))
        }
        if hasService("pos") {
            items.append(HomeShortcutTile(id: "pos", title: "POS Device", icon: "creditcard.and.123", destination: AnyView(PosRequestView())))
        }
        if (manualFundingEnabled ?? hasService("fund")) {
            items.append(HomeShortcutTile(id: "manual_fund", title: "Submit Payment", icon: "banknote", destination: AnyView(FundWalletView(initialTab: 2))))
        }
        return items
    }
    private func parseBalance(_ raw: Any?) -> Double? {
        if let num = raw as? NSNumber { return num.doubleValue }
        if let str = raw as? String {
            let cleaned = str.replacingOccurrences(of: ",", with: "").trimmingCharacters(in: .whitespacesAndNewlines)
            if cleaned.isEmpty { return nil }
            return Double(cleaned)
        }
        return nil
    }
    private var balanceText: String {
        if !balanceVisible { return "••••••" }
        let value: Double = {
            if let wallet = wallets.first(where: { $0.code == selectedCurrency }),
               let parsed = parseBalance(wallet.balance) {
                return parsed
            }
            return selectedCurrency == "NGN" ? profileBalance : 0.0
        }()
        let fmt = NumberFormatter(); fmt.numberStyle = .decimal; fmt.minimumFractionDigits = 2; fmt.maximumFractionDigits = 2
        return "\(selectedCurrency) \(fmt.string(from: NSNumber(value: value)) ?? String(format: "%.2f", value))"
    }
    private func quick(_ title: String, _ icon: String) -> some View {
        VStack(spacing: 8) { Image(systemName: icon).font(.title2).frame(width: 52, height: 52).background(brandTheme.primary).clipShape(Circle()); Text(title).font(.caption).multilineTextAlignment(.center) }
    }
    private func serviceIconColor(_ id: String) -> Color {
        switch id {
        case "crypto": return Color(red: 0.97, green: 0.58, blue: 0.10)
        case "cards_group", "cards", "giftcards", "vcard": return Color(red: 0.49, green: 0.23, blue: 0.93)
        case "finpay": return Color(red: 0.05, green: 0.65, blue: 0.91)
        case "airtime_group", "airtime": return Color(red: 1.00, green: 0.42, blue: 0.21)
        case "intl_airtime": return Color(red: 0.01, green: 0.52, blue: 0.78)
        case "data": return Color(red: 0.26, green: 0.38, blue: 0.93)
        case "utility_group": return Color(red: 0.96, green: 0.62, blue: 0.04)
        case "electric": return Color(red: 0.97, green: 0.72, blue: 0.19)
        case "cable": return Color(red: 0.15, green: 0.87, blue: 0.51)
        case "exam": return Color(red: 0.99, green: 0.36, blue: 0.40)
        case "betting": return Color(red: 0.90, green: 0.22, blue: 0.21)
        case "vtu", "sms": return Color(red: 0.09, green: 0.64, blue: 0.29)
        case "international": return Color(red: 0.08, green: 0.72, blue: 0.65)
        case "tuition": return Color(red: 0.93, green: 0.28, blue: 0.60)
        case "esim": return Color(red: 0.66, green: 0.33, blue: 0.97)
        case "pos": return Color(red: 0.02, green: 0.71, blue: 0.83)
        case "manual_fund", "fund": return Color(red: 0.06, green: 0.73, blue: 0.51)
        default: return brandTheme.primary
        }
    }
    private func tile(_ title: String, _ icon: String, _ id: String) -> some View {
        let color = serviceIconColor(id)
        return VStack(spacing: 8) {
            Image(systemName: icon).font(.title2).foregroundColor(color).frame(width: 46, height: 46).background(color.opacity(0.15)).clipShape(Circle())
            Text(title).font(.system(size: 11, weight: .medium)).foregroundColor(brandTheme.onSurface).multilineTextAlignment(.center).lineLimit(2).minimumScaleFactor(0.75).padding(.horizontal, 6)
        }
        .frame(maxWidth: .infinity).frame(height: 106).background(brandTheme.surface).cornerRadius(20)
    }
    private func shortcut(_ title: String, _ icon: String, _ slug: String) -> some View {
        Button { open(slug) } label: { tile(title, icon) }
    }
    private var transactionCard: some View {
        VStack(alignment: .leading, spacing: 16) {
            HStack { Text("Transaction history").font(.headline); Spacer(); NavigationLink("See all", destination: TransactionHistoryView()).font(.caption) }
            if recent.isEmpty { Text("No recent transactions to display.").font(.caption).foregroundColor(.secondary).padding(.vertical, 30) }
            ForEach(Array(recent.enumerated()), id: \.offset) { _, row in
                Button { receipt = MobileReceipt(row: row) } label: {
                    HStack {
                        Image(systemName: "arrow.up.arrow.down").padding(10).background(Color.orange.opacity(0.1)).cornerRadius(12)
                        VStack(alignment: .leading, spacing: 4) { Text(row["description"] as? String ?? "Transaction").font(.subheadline).lineLimit(1); Text(row["date"] as? String ?? "").font(.caption2).foregroundColor(.secondary) }
                        Spacer()
                        Text("₦\(String(format: "%.2f", MobileReceipt.number(row["amount"]) ?? 0))").font(.subheadline.bold())
                    }.foregroundColor(brandTheme.onSurface)
                }
            }
        }.padding(22).background(brandTheme.surface).cornerRadius(28)
    }
    private func serviceIcon(for slug: String) -> String {
        switch slug {
        case "airtime": return "phone.fill"
        case "intl_airtime": return "globe"
        case "data": return "wifi"
        case "cable": return "tv"
        case "electric": return "bolt.fill"
        case "exam": return "graduationcap"
        case "betting": return "sportscourt"
        case "sms": return "envelope.fill"
        case "print": return "printer.fill"
        case "crypto": return "bitcoinsign.circle"
        case "cards", "giftcards": return "creditcard"
        case "finpay": return "arrow.left.arrow.right.circle"
        case "international": return "globe"
        case "tuition": return "graduationcap"
        case "esim": return "simcard"
        case "pos": return "creditcard.and.123"
        default: return "square.grid.2x2"
        }
    }
    private func serviceDisplayTitle(for service: MobileService, groupedBySlugs: Bool) -> String {
        if groupedBySlugs && service.id == "airtime" { return "Local Airtime" }
        return service.title
    }
    private func serviceList(group: String?, slugs: [String]? = nil, title: String? = nil) -> some View {
        let filtered: [MobileService] = {
            if let slugs = slugs {
                return slugs.compactMap { slug in services.first(where: { $0.id == slug }) }
            }
            return services.filter { group == nil || $0.group == group }
        }()
        return List {
            if filtered.isEmpty {
                Text(services.isEmpty ? "Services unavailable. Refresh Home to retry." : "No services are enabled for this category.")
            }
            if slugs != nil {
                Section(header: Text(title ?? "Services")) {
                    ForEach(filtered) { service in
                        let label = serviceDisplayTitle(for: service, groupedBySlugs: true)
                        if let dest = nativeView(for: service.id) {
                            NavigationLink(destination: dest) {
                                Label(label, systemImage: serviceIcon(for: service.id))
                            }
                        } else {
                            Button { portal = service } label: {
                                Label(label, systemImage: serviceIcon(for: service.id))
                            }
                        }
                    }
                }
            } else {
                ForEach(Array(Set(filtered.map { $0.group })).sorted(), id: \.self) { category in
                    Section(header: Text(category)) {
                        ForEach(filtered.filter { $0.group == category }) { service in
                            if let dest = nativeView(for: service.id) {
                                NavigationLink(destination: dest) {
                                    Label(service.title, systemImage: serviceIcon(for: service.id))
                                }
                            } else {
                                Button { portal = service } label: {
                                    Label(service.title, systemImage: serviceIcon(for: service.id))
                                }
                            }
                        }
                    }
                }
            }
        }.navigationTitle(title ?? group ?? "Services")
    }
    private var account: some View {
        List {
            Section(header: Text("Your account")) {
                if !servicesLoaded || hasService("kyc") {
                    NavigationLink("Identity verification", destination: KYCView())
                }
                if hasService("referral") {
                    NavigationLink("Referral growth", destination: ReferralView())
                }
                if hasService("coins") || hasService("points") {
                    NavigationLink("Rewards and coins", destination: CoinsView())
                    NavigationLink("Points history", destination: PointsHistoryView())
                }
                NavigationLink("Update PIN and security", destination: PinSetupView(onComplete: { reload() }, onLogout: { session.logout() }))
                NavigationLink("Account settings and support chat", destination: AccountSettingsView())
                if !servicesLoaded || hasService("assistant") {
                    NavigationLink("AI assistant", destination: AIAssistantView())
                }
            }
            Section(header: Text("Device security")) {
                Button(UserDefaults.standard.bool(forKey: "mobile_biometric_lock") ? "Disable biometric lock" : "Enable biometric lock") { authenticate(enable: true) }
            }
            Button("Sign out", role: .destructive) { session.logout() }
        }.navigationTitle("Account")
    }
    private func nativeView(for slug: String) -> AnyView? {
        switch slug {
        case "airtime": return AnyView(AirtimeView())
        case "data": return AnyView(DataView())
        case "electric", "cable": return AnyView(BillPaymentView(serviceType: slug))
        case "exam": return AnyView(ExamView())
        case "betting": return AnyView(BettingView())
        case "sms": return AnyView(BulkSmsView())
        case "print": return AnyView(PrintHubView())
        case "nin": return AnyView(NINCardView())
        case "bvn": return AnyView(BVNVerifyView())
        case "crypto": return AnyView(CryptoView())
        case "cards": return AnyView(VirtualCardView())
        case "giftcards": return AnyView(GiftCardView())
        case "finpay": return AnyView(FinPayView())
        case "international": return AnyView(IntlTransferView())
        case "tuition": return AnyView(TuitionView())
        case "esim": return AnyView(EsimView())
        case "intl_airtime": return AnyView(GlobalAirtimeView())
        case "pos": return AnyView(PosRequestView())
        case "kyc": return AnyView(KYCView())
        case "pin": return AnyView(PinSetupView(onComplete: { reload() }, onLogout: { session.logout() }))
        case "history": return AnyView(TransactionHistoryView())
        case "fund", "accounts": return AnyView(FundWalletView(initialTab: 0))
        case "local": return AnyView(WithdrawView())
        case "share": return AnyView(ShareFundView())
        case "coins": return AnyView(CoinsView())
        case "points": return AnyView(PointsHistoryView())
        case "referral": return AnyView(ReferralView())
        case "fx": return AnyView(LiveRatesView())
        case "invoice": return AnyView(ReceiveView())
        case "settings": return AnyView(AccountSettingsView())
        case "assistant": return AnyView(AIAssistantView())
        default: return nil
        }
    }
    private func open(_ slug: String) {
        guard let item = services.first(where: { $0.id == slug }) else { error = "This service is not available on your platform yet."; return }
        portal = item
    }
    private func reload() {
        AppNetworkService.shared.requestObject("profile.php", params: [:]) { result in
            if case .success(let body) = result,
               body["status"] as? String == "success",
               let data = body["data"] as? [String: Any] {
                if name.isEmpty { name = data["firstname"] as? String ?? "" }
                if let bal = parseBalance(data["balance"]) {
                    profileBalance = bal
                    UserDefaults.standard.set(bal, forKey: "cached_ngn_balance")
                    if !hasAuthoritativeWallets || !wallets.contains(where: { $0.code == "NGN" }) {
                        wallets.removeAll { $0.code == "NGN" }
                        wallets.insert(MobileWallet(code: "NGN", balance: String(bal)), at: 0)
                    }
                }
            }
        }
        AppNetworkService.shared.requestObject("mobile-home.php", params: [:]) { result in
            switch result {
            case .success(let body):
                guard body["status"] as? String == "success" else {
                    hasAuthoritativeWallets = false
                    if wallets.isEmpty { wallets = [MobileWallet(code: "NGN", balance: String(profileBalance))] }
                    services = []; error = body["message"] as? String ?? "Account data unavailable"; return
                }
                name = body["name"] as? String ?? ""; error = ""
                let parsed = (body["wallets"] as? [[String: Any]] ?? []).compactMap { row -> MobileWallet? in
                    guard let code = row["code"] as? String, let val = parseBalance(row["balance"]) else { return nil }
                    return MobileWallet(code: code, balance: String(val))
                }
                hasAuthoritativeWallets = !parsed.isEmpty
                wallets = parsed.isEmpty ? [MobileWallet(code: "NGN", balance: String(profileBalance))] : parsed
                if let ngn = wallets.first(where: { $0.code == "NGN" }), let ngnVal = parseBalance(ngn.balance) {
                    profileBalance = ngnVal
                    UserDefaults.standard.set(ngnVal, forKey: "cached_ngn_balance")
                }
                services = (body["services"] as? [[String: String]] ?? []).compactMap { row in guard let id=row["id"], let title=row["title"], let group=row["group"] else { return nil }; return MobileService(id: id, title: title, group: group) }
                servicesLoaded = true
                if let encoded = try? JSONEncoder().encode(services) {
                    UserDefaults.standard.set(encoded, forKey: "cached_mobile_services")
                }
                UserDefaults.standard.set(true, forKey: "cached_mobile_services_loaded")
                UserDefaults.standard.set(services.map { $0.id }, forKey: "cached_mobile_service_slugs")
                if let mf = body["manual_funding_enabled"] as? Bool {
                    manualFundingEnabled = mf
                    UserDefaults.standard.set(mf, forKey: "cached_manual_funding_enabled")
                }
                if !wallets.contains(where: { $0.code == selectedCurrency }) { selectedCurrency = wallets.first?.code ?? "NGN" }
                if let rawPromo = body["promo_ad"] as? [String: Any], let parsedAd = PromoAdData.from(rawPromo) {
                    let sig = "\((AppNetworkService.shared.apiKey ?? "").suffix(8)):\(parsedAd.mode):\(parsedAd.mode == "single" ? "\(parsedAd.id)_\(parsedAd.updatedAt)" : "active")"
                    if Self.lastShownPromoKey != sig {
                        Self.lastShownPromoKey = sig
                        promoAd = parsedAd
                    }
                }
                spendMilestone = body["spend_milestone"] as? [String: Any]
            case .failure:
                hasAuthoritativeWallets = false
                error = "Unable to refresh. Check your connection."
                if wallets.isEmpty { wallets = [MobileWallet(code: "NGN", balance: String(profileBalance))] }
            }
        }
        AppNetworkService.shared.requestObject("transactions.php", params: ["limit": 5]) { result in
            if case .success(let body) = result, body["status"] as? String == "success" { recent = body["data"] as? [[String: Any]] ?? [] }
        }
    }
    private func authenticate(enable: Bool) {
        let context=LAContext(); var authError: NSError?
        guard context.canEvaluatePolicy(.deviceOwnerAuthenticationWithBiometrics, error: &authError) else { error="Biometric authentication is unavailable or not enrolled on this device."; return }
        context.evaluatePolicy(.deviceOwnerAuthenticationWithBiometrics, localizedReason: "Protect access to your wallet") { success, _ in
            DispatchQueue.main.async {
                if success {
                    if enable {
                        let newVal = !UserDefaults.standard.bool(forKey: "mobile_biometric_lock")
                        UserDefaults.standard.set(newVal, forKey: "mobile_biometric_lock")
                        if newVal {
                            AppNetworkService.shared.biometricSessionToken = AppNetworkService.shared.apiKey
                            AppNetworkService.shared.biometricUsername = UserDefaults.standard.string(forKey: "saved_username")
                        } else {
                            AppNetworkService.shared.biometricSessionToken = nil
                        }
                    }
                    locked = false
                }
            }
        }
    }
}
struct MobileBalanceLine: Shape {
    let values: [Double]
    func path(in rect: CGRect) -> Path {
        var p=Path(); guard values.count>1, let low=values.min(), let high=values.max() else { return p }
        for (i,value) in values.enumerated() {
            let point=CGPoint(x: rect.width*CGFloat(i)/CGFloat(values.count-1), y: rect.height*(1-CGFloat((value-low)/max(high-low,1))))
            if i==0 { p.move(to: point) } else { p.addLine(to: point) }
        }; return p
    }
}
@MainActor
struct MobilePortalView: View {
    @ObservedObject private var brandTheme = BrandTheme.shared
    let service: MobileService
    @Environment(\.dismiss) private var dismiss
    @State private var token: String?
    @State private var message="Opening secure service…"
    var body: some View {
        NavigationView {
            Group { if let token=token { MobilePortalBrowser(token: token, service: service.id) } else { Text(message).padding() } }
                .navigationTitle(service.title).navigationBarTitleDisplayMode(.inline)
                .toolbar { ToolbarItem(placement: .navigationBarTrailing) { Button("Done") { dismiss() } } }
        }.onAppear {
            AppNetworkService.shared.requestObject("mobile-home.php", params: ["action":"handoff","service":service.id]) { result in
                if case .success(let body)=result, body["status"] as? String == "success", let value=body["token"] as? String, !value.isEmpty { token=value }
                else { message="This service could not be opened. Close and try again." }
            }
        }
    }
}
struct MobilePortalBrowser: UIViewRepresentable {
    let token: String
    let service: String
    func makeCoordinator() -> Coordinator { Coordinator() }
    func makeUIView(context: Context) -> WKWebView {
        let config=WKWebViewConfiguration(); config.websiteDataStore = .nonPersistent()
        let view=WKWebView(frame: .zero, configuration: config); view.navigationDelegate=context.coordinator
        guard let base=URL(string: AppNetworkService.shared.mobileOrigin), base.scheme=="https", let url=URL(string:"web/AppPortal.php",relativeTo:base) else { return view }
        var request=URLRequest(url:url); request.httpMethod="POST"
        var parts=URLComponents(); parts.queryItems=[URLQueryItem(name:"token",value:token),URLQueryItem(name:"service",value:service)]
        request.httpBody=parts.percentEncodedQuery?.data(using:.utf8); request.setValue("application/x-www-form-urlencoded",forHTTPHeaderField:"Content-Type")
        view.load(request); return view
    }
    func updateUIView(_ uiView: WKWebView, context: Context) {}
    class Coordinator: NSObject, WKNavigationDelegate {
        func webView(_ webView: WKWebView, decidePolicyFor navigationAction: WKNavigationAction, decisionHandler: @escaping (WKNavigationActionPolicy)->Void) {
            guard let url=navigationAction.request.url, let base=URL(string:AppNetworkService.shared.mobileOrigin) else { decisionHandler(.cancel); return }
            if url.scheme=="https" && url.host==base.host && url.port==base.port { decisionHandler(.allow); return }
            if url.scheme=="https" && (!(navigationAction.targetFrame?.isMainFrame ?? true) || url.path.hasPrefix("/pay/")) { decisionHandler(.allow); return }
            if url.scheme=="https" || url.scheme=="mailto" { UIApplication.shared.open(url) }
            decisionHandler(.cancel)
        }
    }
}

struct ComplianceNotificationsSheet: View {
    @Environment(\.dismiss) private var dismiss
    @State private var items: [[String: Any]] = []
    @State private var loading = true

    var body: some View {
        NavigationView {
            List {
                if loading {
                    HStack { Spacer(); ProgressView(); Spacer() }
                } else if items.isEmpty {
                    Text("No compliance or account alerts yet.")
                        .foregroundColor(.secondary)
                } else {
                    ForEach(Array(items.enumerated()), id: \.offset) { _, item in
                        VStack(alignment: .leading, spacing: 4) {
                            Text(item["title"] as? String ?? "Notification")
                                .font(.headline)
                            Text(item["message"] as? String ?? "")
                                .font(.subheadline)
                                .foregroundColor(.secondary)
                            if let ts = item["created_at"] as? String, !ts.isEmpty {
                                Text(ts).font(.caption2).foregroundColor(.secondary)
                            }
                        }
                        .padding(.vertical, 4)
                    }
                }
            }
            .navigationTitle("Notifications")
            .toolbar {
                ToolbarItem(placement: .navigationBarLeading) {
                    Button("Close") { dismiss() }
                }
                ToolbarItem(placement: .navigationBarTrailing) {
                    NavigationLink("KYC") { KYCView() }
                }
            }
            .onAppear { loadNotifications() }
        }
    }

    private func loadNotifications() {
        loading = true
        AppNetworkService.shared.requestObject("kyc.php", params: ["action": "notifications", "mark_read": "1"]) { result in
            loading = false
            if case .success(let json) = result, let list = json["items"] as? [[String: Any]] {
                items = list
                ComplianceGateState.shared.unreadNotifications = 0
            }
        }
    }
}

struct PromoAdData {
    let id: Int
    let mode: String
    let colorTheme: String
    let topHeadline: String
    let badgeLabel: String
    let heroValue: String
    let subValue: String
    let tagline: String
    let ctaText: String
    let mobileSlug: String
    let updatedAt: String

    static func from(_ dict: [String: Any]) -> PromoAdData? {
        let hero = (dict["hero_value"] as? String ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        let head = (dict["top_headline"] as? String ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        if hero.isEmpty && head.isEmpty { return nil }
        return PromoAdData(
            id: (dict["id"] as? NSNumber)?.intValue ?? Int("\(dict["id"] ?? 0)") ?? 0,
            mode: dict["mode"] as? String ?? "single",
            colorTheme: dict["color_theme"] as? String ?? "purple_glow",
            topHeadline: head,
            badgeLabel: dict["badge_label"] as? String ?? "",
            heroValue: hero,
            subValue: (dict["sub_value"] as? String ?? "").trimmingCharacters(in: .whitespacesAndNewlines),
            tagline: (dict["tagline"] as? String ?? "").trimmingCharacters(in: .whitespacesAndNewlines),
            ctaText: (dict["cta_text"] as? String ?? "Explore Now").isEmpty ? "Explore Now" : (dict["cta_text"] as? String ?? "Explore Now"),
            mobileSlug: (dict["mobile_slug"] as? String ?? "data").isEmpty ? "data" : (dict["mobile_slug"] as? String ?? "data"),
            updatedAt: dict["updated_at"] as? String ?? ""
        )
    }
}

private struct PromoAdOverlayView: View {
    let ad: PromoAdData
    let onClose: () -> Void
    let onCta: (String) -> Void

    private var spec: (cardStart: Color, cardEnd: Color, headlineTop: Color, headlineBot: Color, ctaStart: Color, ctaEnd: Color, ctaText: Color, pillBg: Color, pillText: Color, motif: String, goldHero: Bool) {
        switch ad.colorTheme {
        case "emerald_wallet":
            return (Color(red: 0.13, green: 0.77, blue: 0.37), Color(red: 0.02, green: 0.37, blue: 0.27),
                    Color(red: 1.0, green: 0.96, blue: 0.65), Color(red: 0.96, green: 0.62, blue: 0.04),
                    Color(red: 0.99, green: 0.88, blue: 0.28), Color(red: 0.96, green: 0.62, blue: 0.04), Color(red: 0.27, green: 0.10, blue: 0.01),
                    Color(red: 0.99, green: 0.88, blue: 0.28), Color(red: 0.27, green: 0.10, blue: 0.01), "wallet_cash", true)
        case "coral_gold":
            return (Color(red: 0.97, green: 0.44, blue: 0.44), Color(red: 0.73, green: 0.11, blue: 0.11),
                    Color(red: 1.0, green: 0.95, blue: 0.78), Color(red: 0.98, green: 0.45, blue: 0.09),
                    Color(red: 0.99, green: 0.88, blue: 0.28), Color(red: 0.96, green: 0.62, blue: 0.04), Color(red: 0.27, green: 0.10, blue: 0.01),
                    Color(red: 0.99, green: 0.88, blue: 0.28), Color(red: 0.27, green: 0.10, blue: 0.01), "gifts_coins", true)
        case "ocean_blue":
            return (Color(red: 0.05, green: 0.65, blue: 0.91), Color(red: 0.12, green: 0.23, blue: 0.54),
                    Color(red: 0.88, green: 0.95, blue: 1.0), Color(red: 0.22, green: 0.74, blue: 0.97),
                    Color(red: 0.99, green: 0.88, blue: 0.28), Color(red: 0.92, green: 0.70, blue: 0.03), Color(red: 0.06, green: 0.09, blue: 0.16),
                    Color.white.opacity(0.22), .white, "wifi_coins", false)
        case "sunset_amber":
            return (Color(red: 0.98, green: 0.57, blue: 0.24), Color(red: 0.76, green: 0.25, blue: 0.05),
                    Color(red: 1.0, green: 0.98, blue: 0.76), Color(red: 0.98, green: 0.75, blue: 0.14),
                    .white, Color(red: 1.0, green: 0.95, blue: 0.78), Color(red: 0.60, green: 0.20, blue: 0.07),
                    Color(red: 1.0, green: 0.94, blue: 0.54), Color(red: 0.49, green: 0.18, blue: 0.07), "gifts_coins", true)
        case "midnight_neon":
            return (Color(red: 0.20, green: 0.25, blue: 0.33), Color(red: 0.06, green: 0.09, blue: 0.16),
                    Color(red: 0.40, green: 0.91, blue: 0.98), Color(red: 0.66, green: 0.33, blue: 0.97),
                    Color(red: 0.22, green: 0.74, blue: 0.97), Color(red: 0.39, green: 0.40, blue: 0.95), .white,
                    Color(red: 0.22, green: 0.74, blue: 0.97), Color(red: 0.06, green: 0.09, blue: 0.16), "wifi_coins", false)
        default:
            return (Color(red: 0.55, green: 0.36, blue: 0.96), Color(red: 0.30, green: 0.11, blue: 0.58),
                    Color(red: 0.97, green: 0.98, blue: 1.0), Color(red: 0.49, green: 0.83, blue: 0.99),
                    Color(red: 0.22, green: 0.74, blue: 0.97), Color(red: 0.01, green: 0.52, blue: 0.78), .white,
                    Color.white.opacity(0.22), .white, "wifi_coins", false)
        }
    }

    private var isPriceSub: Bool {
        ad.subValue.count <= 14 && ad.subValue.contains(where: { $0.isNumber || "₦$€£".contains($0) })
    }

    private var splitHero: (main: String, unit: String) {
        let trimmed = ad.heroValue.trimmingCharacters(in: .whitespacesAndNewlines)
        for suffix in ["COINS", "POINTS", "CASH", "BONUS"] {
            if trimmed.uppercased().hasSuffix(" " + suffix) {
                let main = String(trimmed.dropLast(suffix.count + 1)).trimmingCharacters(in: .whitespaces)
                return (main, suffix)
            }
        }
        return (trimmed, "")
    }

    private var cardTilt: Double {
        switch spec.motif {
        case "wallet_cash": return -5
        case "gifts_coins": return -2.5
        default: return 0
        }
    }

    var body: some View {
        ZStack {
            Color.black.opacity(0.74).ignoresSafeArea()
            Rectangle().fill(.ultraThinMaterial).opacity(0.28).ignoresSafeArea().onTapGesture { onClose() }

            ZStack {
                Circle()
                    .fill(RadialGradient(colors: [spec.cardStart.opacity(0.55), .clear], center: .center, startRadius: 10, endRadius: 185))
                    .frame(width: 370, height: 370)
                    .overlay(
                        AngularGradient(
                            gradient: Gradient(stops: [
                                .init(color: .white.opacity(0.14), location: 0.0),
                                .init(color: .clear, location: 0.05),
                                .init(color: .white.opacity(0.12), location: 0.14),
                                .init(color: .clear, location: 0.20),
                                .init(color: .white.opacity(0.14), location: 0.33),
                                .init(color: .clear, location: 0.40),
                                .init(color: .white.opacity(0.12), location: 0.55),
                                .init(color: .clear, location: 0.62),
                                .init(color: .white.opacity(0.14), location: 0.78),
                                .init(color: .clear, location: 0.86),
                                .init(color: .white.opacity(0.12), location: 1.0)
                            ]),
                            center: .center
                        )
                        .mask(RadialGradient(colors: [.white, .clear], center: .center, startRadius: 20, endRadius: 185))
                    )
                    .allowsHitTesting(false)

                VStack(spacing: 14) {
                    if !ad.topHeadline.isEmpty {
                        Text(ad.topHeadline)
                            .font(.system(size: 28, weight: .black, design: .rounded))
                            .foregroundStyle(LinearGradient(colors: [spec.headlineTop, spec.headlineBot], startPoint: .top, endPoint: .bottom))
                            .multilineTextAlignment(.center)
                            .shadow(color: spec.cardStart.opacity(0.9), radius: 14, x: 0, y: 4)
                    }

                    ZStack {
                        motifArtworkLayer

                        ZStack(alignment: .trailing) {
                            VStack(spacing: 4) {
                                if !ad.badgeLabel.isEmpty {
                                    Text(ad.badgeLabel)
                                        .font(.subheadline.bold())
                                        .foregroundColor(.white.opacity(0.96))
                                }
                                Text(splitHero.main)
                                    .font(.system(size: 42, weight: .black, design: .rounded))
                                    .foregroundStyle(
                                        spec.goldHero
                                        ? LinearGradient(colors: [Color(red: 1.0, green: 0.98, blue: 0.76), Color(red: 0.98, green: 0.80, blue: 0.08), Color(red: 0.96, green: 0.62, blue: 0.04)], startPoint: .top, endPoint: .bottom)
                                        : LinearGradient(colors: [.white, Color(red: 0.88, green: 0.95, blue: 1.0)], startPoint: .top, endPoint: .bottom)
                                    )
                                    .minimumScaleFactor(0.55)
                                    .lineLimit(1)
                                    .shadow(color: .black.opacity(0.32), radius: 6, x: 0, y: 3)
                                if !splitHero.unit.isEmpty {
                                    Text(splitHero.unit)
                                        .font(.system(size: 19, weight: .black, design: .rounded))
                                        .tracking(1.5)
                                        .foregroundColor(.white)
                                }

                                if !ad.subValue.isEmpty {
                                    if isPriceSub {
                                        Text(ad.subValue)
                                            .font(.system(size: 24, weight: .black, design: .rounded))
                                            .foregroundColor(.white)
                                    } else {
                                        Text(ad.subValue)
                                            .font(.caption.bold())
                                            .foregroundColor(spec.pillText)
                                            .padding(.horizontal, 14)
                                            .padding(.vertical, 6)
                                            .background(spec.pillBg)
                                            .clipShape(Capsule())
                                    }
                                }
                                if !ad.tagline.isEmpty {
                                    Text(ad.tagline)
                                        .font(.footnote.weight(.bold))
                                        .foregroundColor(.white.opacity(0.94))
                                        .padding(.top, 4)
                                }
                            }
                            .frame(width: spec.motif == "wifi_coins" ? 236 : 262)
                            .padding(.vertical, 22)
                            .padding(.horizontal, 18)
                            .background(
                                ZStack {
                                    RoundedRectangle(cornerRadius: 26).fill(.ultraThinMaterial)
                                    RoundedRectangle(cornerRadius: 26).fill(LinearGradient(colors: [spec.cardStart.opacity(0.82), spec.cardEnd.opacity(0.90)], startPoint: .topLeading, endPoint: .bottomTrailing))
                                    RoundedRectangle(cornerRadius: 26).fill(LinearGradient(colors: [.white.opacity(0.42), .white.opacity(0.06), .clear], startPoint: .topLeading, endPoint: .bottomTrailing))
                                }
                            )
                            .overlay(
                                RoundedRectangle(cornerRadius: 26)
                                    .stroke(Color.white.opacity(0.56), lineWidth: 2)
                            )
                            .overlay(
                                RoundedRectangle(cornerRadius: 21)
                                    .strokeBorder(style: StrokeStyle(lineWidth: 1.2, dash: spec.motif == "wallet_cash" ? [6, 4] : []))
                                    .foregroundColor(.white.opacity(0.30))
                                    .padding(5)
                            )
                            .shadow(color: spec.cardStart.opacity(0.65), radius: 24, x: 0, y: 12)

                            if spec.motif == "wallet_cash" {
                                ZStack {
                                    RoundedRectangle(cornerRadius: 12)
                                        .fill(LinearGradient(colors: [Color(red: 0.13, green: 0.77, blue: 0.37), Color(red: 0.08, green: 0.50, blue: 0.24)], startPoint: .topLeading, endPoint: .bottomTrailing))
                                        .frame(width: 38, height: 34)
                                        .overlay(RoundedRectangle(cornerRadius: 12).stroke(Color.white.opacity(0.6), lineWidth: 2))
                                    Circle()
                                        .fill(LinearGradient(colors: [Color(red: 0.99, green: 0.94, blue: 0.54), Color(red: 0.85, green: 0.47, blue: 0.02)], startPoint: .topLeading, endPoint: .bottomTrailing))
                                        .frame(width: 11, height: 11)
                                        .overlay(Circle().stroke(Color.white, lineWidth: 1))
                                }
                                .offset(x: 13)
                            }
                        }
                        .rotationEffect(.degrees(cardTilt))
                    }
                    .frame(width: 340, height: 248)

                    Button {
                        onCta(ad.mobileSlug)
                    } label: {
                        Text(ad.ctaText)
                            .font(.title3.bold())
                            .foregroundColor(spec.ctaText)
                            .padding(.horizontal, 46)
                            .padding(.vertical, 14)
                            .background(
                                ZStack(alignment: .top) {
                                    Capsule().fill(LinearGradient(colors: [spec.ctaStart, spec.ctaEnd], startPoint: .top, endPoint: .bottom))
                                    Capsule().fill(LinearGradient(colors: [.white.opacity(0.52), .white.opacity(0.05)], startPoint: .top, endPoint: .bottom))
                                        .padding(.horizontal, 12)
                                        .padding(.top, 2)
                                        .frame(height: 22)
                                }
                            )
                            .overlay(Capsule().stroke(Color.white.opacity(0.68), lineWidth: 2))
                            .shadow(color: spec.cardStart.opacity(0.65), radius: 16, x: 0, y: 8)
                    }

                    Button {
                        onClose()
                    } label: {
                        Image(systemName: "xmark")
                            .font(.headline.bold())
                            .foregroundColor(.white)
                            .frame(width: 42, height: 42)
                            .background(.ultraThinMaterial)
                            .background(Color.white.opacity(0.12))
                            .clipShape(Circle())
                            .overlay(Circle().stroke(Color.white.opacity(0.7), lineWidth: 1.5))
                    }
                }
            }
            .padding(20)
        }
    }

    @ViewBuilder
    private var motifArtworkLayer: some View {
        ZStack {
            if spec.motif == "wallet_cash" {
                billChip("$", color: Color(red: 0.29, green: 0.87, blue: 0.50)).scaleEffect(1.35).rotationEffect(.degrees(-15)).offset(x: -44, y: -90)
                billChip("$", color: Color(red: 0.13, green: 0.77, blue: 0.37)).scaleEffect(1.35).rotationEffect(.degrees(13)).offset(x: 42, y: -92)
                billChip("$", color: Color(red: 0.29, green: 0.87, blue: 0.50)).rotationEffect(.degrees(20)).offset(x: -130, y: -62)
                billChip("$", color: Color(red: 0.29, green: 0.87, blue: 0.50)).rotationEffect(.degrees(-22)).offset(x: 132, y: -62)
                billChip("$", color: Color(red: 0.13, green: 0.77, blue: 0.37)).rotationEffect(.degrees(-20)).offset(x: -134, y: 54)
                billChip("$", color: Color(red: 0.13, green: 0.77, blue: 0.37)).rotationEffect(.degrees(18)).offset(x: 134, y: 50)
                coinBadge("$", size: 32).offset(x: -14, y: -92)
                coinBadge("$", size: 28).offset(x: -142, y: -6)
                coinBadge("$", size: 28).offset(x: 142, y: -4)
                coinBadge("$", size: 32).offset(x: -120, y: 92)
                coinBadge("$", size: 42).offset(x: 118, y: 84)
            } else if spec.motif == "gifts_coins" {
                glassChip("gift.fill", bg: Color(red: 0.98, green: 0.44, blue: 0.52)).rotationEffect(.degrees(-14)).offset(x: -96, y: -82)
                glassChip("gift.fill", bg: Color(red: 0.98, green: 0.44, blue: 0.52)).rotationEffect(.degrees(14)).offset(x: 96, y: -82)
                billChip("₦", color: Color(red: 0.99, green: 0.95, blue: 0.78), textColor: Color(red: 0.57, green: 0.25, blue: 0.05)).rotationEffect(.degrees(-20)).offset(x: -136, y: -22)
                billChip("₦", color: Color(red: 0.99, green: 0.95, blue: 0.78), textColor: Color(red: 0.57, green: 0.25, blue: 0.05)).rotationEffect(.degrees(22)).offset(x: 136, y: -26)
                glassChip("envelope.fill", bg: Color(red: 0.94, green: 0.27, blue: 0.27)).rotationEffect(.degrees(-16)).offset(x: -136, y: 32)
                glassChip("envelope.fill", bg: Color(red: 0.94, green: 0.27, blue: 0.27)).rotationEffect(.degrees(18)).offset(x: 136, y: 28)
                coinBadge("₵", size: 30).offset(x: -34, y: -94)
                coinBadge("₵", size: 36).offset(x: 8, y: -100)
                coinBadge("₵", size: 30).offset(x: 46, y: -92)
                coinBadge("★", size: 38).offset(x: -116, y: 88)
                coinBadge("₵", size: 40).offset(x: 116, y: 86)
            } else {
                Image(systemName: "wifi").font(.system(size: 36, weight: .bold)).foregroundColor(Color(red: 0.49, green: 0.83, blue: 0.99)).rotationEffect(.degrees(-22)).offset(x: -120, y: -82)
                Image(systemName: "wifi").font(.system(size: 36, weight: .bold)).foregroundColor(Color(red: 0.77, green: 0.71, blue: 0.99)).rotationEffect(.degrees(22)).offset(x: 120, y: -82)
                Image(systemName: "chart.bar.fill").font(.system(size: 28, weight: .bold)).foregroundColor(Color(red: 0.22, green: 0.74, blue: 0.97)).offset(x: -134, y: 12)
                Image(systemName: "waveform.path.ecg").font(.system(size: 28, weight: .bold)).foregroundColor(Color(red: 0.49, green: 0.83, blue: 0.99)).offset(x: 134, y: 36)
                glassChip("doc.text.fill", bg: Color(red: 0.65, green: 0.95, blue: 0.99).opacity(0.32)).rotationEffect(.degrees(-14)).offset(x: -44, y: -92)
                glassChip("simcard.fill", bg: Color(red: 0.77, green: 0.71, blue: 0.99).opacity(0.32)).rotationEffect(.degrees(-18)).offset(x: -128, y: 58)
                glassChip("creditcard.fill", bg: Color(red: 0.49, green: 0.83, blue: 0.99).opacity(0.32)).rotationEffect(.degrees(14)).offset(x: 130, y: -12)
                coinBadge("₦", size: 26).offset(x: 24, y: -92)
                coinBadge("₦", size: 36).offset(x: -120, y: 90)
                coinBadge("★", size: 32).offset(x: 118, y: 80)
            }
        }
        .allowsHitTesting(false)
    }

    private func coinBadge(_ text: String, size: CGFloat) -> some View {
        Text(text)
            .font(.system(size: size * 0.48, weight: .black))
            .foregroundColor(Color(red: 0.47, green: 0.21, blue: 0.06))
            .frame(width: size, height: size)
            .background(LinearGradient(colors: [Color(red: 0.99, green: 0.94, blue: 0.54), Color(red: 0.96, green: 0.62, blue: 0.04)], startPoint: .topLeading, endPoint: .bottomTrailing))
            .clipShape(Circle())
            .overlay(Circle().stroke(Color.white.opacity(0.88), lineWidth: 2))
            .shadow(color: .black.opacity(0.35), radius: 6, x: 0, y: 4)
    }

    private func billChip(_ text: String, color: Color, textColor: Color = Color(red: 0.02, green: 0.37, blue: 0.27)) -> some View {
        Text(text)
            .font(.caption.bold())
            .foregroundColor(textColor)
            .frame(width: 50, height: 28)
            .background(color)
            .cornerRadius(6)
            .overlay(RoundedRectangle(cornerRadius: 6).stroke(Color.white.opacity(0.8), lineWidth: 1.5))
            .shadow(color: .black.opacity(0.28), radius: 5, x: 0, y: 3)
    }

    private func glassChip(_ sfSymbol: String, bg: Color) -> some View {
        Image(systemName: sfSymbol)
            .font(.system(size: 16, weight: .bold))
            .foregroundColor(.white)
            .frame(width: 42, height: 34)
            .background(bg)
            .cornerRadius(8)
            .overlay(RoundedRectangle(cornerRadius: 8).stroke(Color.white.opacity(0.75), lineWidth: 1.5))
            .shadow(color: .black.opacity(0.28), radius: 5, x: 0, y: 3)
    }
}
