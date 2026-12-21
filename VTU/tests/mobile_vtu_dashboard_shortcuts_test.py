"""Contract tests for Airtime (Local + Global), Data, Utility (Cable, Electric, Exam, Betting), and VTU dashboard shortcuts across all 3 Android & iOS apps."""
from pathlib import Path

root = Path(__file__).resolve().parents[1] / "ANDROID - iOS"
checks = 0


def check(ok, label):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(label)


android_apps = [
    ("DG7-Android", "com/datagifting/app", "com.datagifting.app"),
    ("JIKABIZ-Android", "com/jikabiz/app", "com.jikabiz.app"),
    ("MZEEVTU-Android", "com/mzeevtu", "com.mzeevtu"),
]

normalized_android = []
for name, pkg_path, pkg in android_apps:
    home = (root / name / f"app/src/main/java/{pkg_path}/ui/dashboard/HomeFragment.kt").read_text()
    for token in [
        'Triple("Airtime", "☎", "airtime_group")',
        'Triple("Data", "⇅", "data")',
        'Triple("Utility", "⚡", "utility_group")',
        'Triple("VTU", "▤", "vtu")',
        '"airtime_group" -> servicesForSlugs("Airtime", listOf("airtime", "intl_airtime"))',
        '"utility_group" -> servicesForSlugs("Utility", listOf("cable", "electric", "exam", "betting"))',
        '"vtu" -> services("VTU")',
        '"Local Airtime"',
        '"Global Airtime"',
        '"Cable TV"',
        '"Electricity"',
        '"Exam PINs"',
        '"Betting"',
        "MobileServiceNavigator.launch(this, slug)",
    ]:
        check(token in home, f"{name} HomeFragment includes {token}")
    normalized_android.append(home.replace(pkg, "PKG"))

check(normalized_android[0] == normalized_android[1] == normalized_android[2], "All 3 Android HomeFragment.kt files in parity")

ios_apps = [
    ("DG7-iOS", "DG6-iOS"),
    ("JIKABIZ-iOS", "JIKABIZ"),
    ("MZEEVTU-iOS", "MZEEVTU-iOS"),
]

normalized_ios = []
for name, sub in ios_apps:
    dash = (root / name / sub / "Views/DashboardView.swift").read_text()
    for token in [
        'id: "airtime_group", title: "Airtime"',
        'slugs: ["airtime", "intl_airtime"], title: "Airtime"',
        'id: "data", title: "Data", icon: "wifi", destination: AnyView(DataView())',
        'id: "utility_group", title: "Utility"',
        'slugs: ["cable", "electric", "exam", "betting"], title: "Utility"',
        'id: "vtu", title: "VTU"',
        'serviceList(group: "VTU")',
        '"Local Airtime"',
        'serviceIcon(for: service.id)',
    ]:
        check(token in dash, f"{name} DashboardView includes {token}")
    normalized_ios.append(dash.replace("AIAssistantView()", "AIChatView()"))

check(normalized_ios[0] == normalized_ios[1] == normalized_ios[2], "All 3 iOS DashboardView.swift files in parity")

print(f"{checks} mobile VTU dashboard shortcuts checks passed")
