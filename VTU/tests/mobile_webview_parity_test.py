"""Contract test ensuring all 31 mobile catalogue services route natively on Android and iOS."""
from pathlib import Path
import re
import xml.etree.ElementTree as ET

root = Path(__file__).resolve().parents[1]
mobile = root / "ANDROID - iOS"
checks = 0


def check(ok, msg):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(msg)


cat_src = (root / "DGV7.0-SAAS/func/bc-mobile-catalogue.php").read_text()
slugs = set(re.findall(r"'([a-z]+)'\s*=>\s*array\(", cat_src))
check(len(slugs) == 31, f"expected 31 catalogue slugs, found {len(slugs)}")

for edition in ["DGV7.0-SAAS", "DGV7.0-NON-SAAS"]:
    for rel in [
        "func/bc-mobile-service-api.php",
        "web/api/live-rates.php",
        "web/api/receive.php",
        "web/api/account-settings.php",
    ]:
        p = root / edition / rel
        check(p.exists() and len(p.read_text()) > 50, f"{edition}/{rel} exists")

for rel in [
    "func/bc-mobile-service-api.php",
    "web/api/live-rates.php",
    "web/api/receive.php",
    "web/api/account-settings.php",
]:
    a = (root / "DGV7.0-SAAS" / rel).read_text()
    b = (root / "DGV7.0-NON-SAAS" / rel).read_text()
    check(a == b, f"SAAS/NON-SAAS parity for {rel}")

android_apps = [
    ("DG7-Android", "com/datagifting/app", "com.datagifting.app"),
    ("JIKABIZ-Android", "com/jikabiz/app", "com.jikabiz.app"),
    ("MZEEVTU-Android", "com/mzeevtu", "com.mzeevtu"),
]

for name, pkg_path, pkg in android_apps:
    main = mobile / name / "app/src/main"
    nav = (main / "res/navigation/nav_graph.xml").read_text()
    navigator = (main / f"java/{pkg_path}/ui/dashboard/MobileServiceNavigator.kt").read_text()
    routed = set(re.findall(r'"([a-z]+)"', navigator))
    check(slugs.issubset(routed), f"{name} missing catalogue slugs: {sorted(slugs - routed)}")
    for nav_id in ["nav_live_rates", "nav_receive", "nav_account_settings", "nav_referral", "nav_fund_wallet"]:
        check(f"@+id/{nav_id}" in nav, f"{name} nav_graph defines {nav_id}")
    crypto = (main / f"java/{pkg_path}/ui/services/CryptoFragment.kt").read_text()
    check('ServicePortalActivity' not in crypto, f"{name} CryptoFragment has no ServicePortalActivity leak")
    check('R.id.nav_intl_transfer' in crypto, f"{name} CryptoFragment routes btnWithdrawIntl natively")
    home_kt = (main / f"java/{pkg_path}/ui/dashboard/HomeFragment.kt").read_text()
    check('"Unavailable"' not in home_kt, f"{name} HomeFragment never shows Unavailable for wallet balance")
    check('profileBalance' in home_kt, f"{name} HomeFragment falls back to profileBalance")
    for xml_name in ["fragment_live_rates.xml", "fragment_receive.xml", "fragment_account_settings.xml"]:
        ET.parse(main / "res/layout" / xml_name)
        checks += 1

ios_apps = [
    ("DG7-iOS", "DG6-iOS"),
    ("JIKABIZ-iOS", "JIKABIZ"),
    ("MZEEVTU-iOS", "MZEEVTU-iOS"),
]

ios_views = [
    "LiveRatesView.swift",
    "ReceiveView.swift",
    "AccountSettingsView.swift",
    "ExamView.swift",
    "BettingView.swift",
    "BulkSmsView.swift",
    "IdentityServicesView.swift",
    "WalletTransfersView.swift",
    "FundWalletView.swift",
    "GiftCardView.swift",
    "CryptoView.swift",
    "PrintHubView.swift",
]

for name, sub in ios_apps:
    app_root = mobile / name / sub
    check((app_root / "banks.json").exists(), f"{name} bundles banks.json")
    dash = (app_root / "Views/DashboardView.swift").read_text()
    check('"Unavailable"' not in dash, f"{name} DashboardView never shows Unavailable for wallet balance")
    check('"profile.php"' in dash and 'profileBalance' in dash, f"{name} DashboardView falls back to profile.php balance")
    for slug in sorted(slugs):
        check(f'"{slug}"' in dash, f"{name} DashboardView routes {slug} natively")
    for vw in ios_views:
        src = (app_root / "Views" / vw).read_text()
        check("@ObservedObject private var brandTheme = BrandTheme.shared" in src, f"{name} {vw} observes BrandTheme")
        check("Color.blue" not in src, f"{name} {vw} avoids Color.blue")

for edition in ["DGV7.0-SAAS", "DGV7.0-NON-SAAS"]:
    ledger = (root / edition / "func/bc-fintech-ledger.php").read_text()
    mhome = (root / edition / "web/api/mobile-home.php").read_text()
    check("catch (Throwable $e)" in ledger, f"{edition} bc-fintech-ledger guards crypto wallet query")
    check("sprintf('%.8F'" in mhome, f"{edition} mobile-home formats balances without scientific notation")

print(f"{checks} mobile WebView-to-native parity checks passed")
