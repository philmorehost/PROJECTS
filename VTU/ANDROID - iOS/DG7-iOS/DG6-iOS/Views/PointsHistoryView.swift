import SwiftUI

/// The VTU Coins ledger — mirrors web/PointsHistory.php.
///
/// The daily-bonus collapse happens server-side (the page unions in only MAX(id) per date), so this
/// view must NOT try to de-duplicate: showing every row it receives is what keeps the app's history
/// identical to the website's.
struct PointsHistoryView: View {
    @State private var loading = true
    @State private var errorText: String?
    @State private var balance = 0
    @State private var streakDay = 0
    @State private var nextBonus = ""
    @State private var spendMilestone: [String: Any]?
    @State private var entries: [[String: Any]] = []

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 16) {
                if loading {
                    ProgressView().frame(maxWidth: .infinity).padding(.top, 40)
                } else if let message = errorText {
                    Text(message).foregroundColor(.red).padding(.top, 40)
                } else {
                    HStack {
                        VStack(alignment: .leading, spacing: 2) {
                            Text("COIN BALANCE")
                                .font(.caption2).fontWeight(.bold).foregroundColor(.secondary)
                            Text(bcThousands(balance)).font(.title2).fontWeight(.bold)
                        }
                        Spacer()
                        VStack(alignment: .trailing, spacing: 2) {
                            Text(streakDay > 0 ? "🔥 \(streakDay) Day Streak" : "No active streak")
                                .font(.footnote).fontWeight(.bold)
                            if !nextBonus.isEmpty {
                                Text("Next bonus \(nextBonus)")
                                    .font(.caption2).foregroundColor(.secondary)
                            }
                        }
                    }
                    .padding()
                    .background(Color.yellow.opacity(0.15))
                    .cornerRadius(12)

                    if let ms = spendMilestone {
                        SpendMilestoneCard(data: ms)
                    }

                    if entries.isEmpty {
                        Text("No points history found.")
                            .font(.footnote).foregroundColor(.secondary)
                            .frame(maxWidth: .infinity).padding(.top, 24)
                    } else {
                        ForEach(Array(entries.enumerated()), id: \.offset) { _, entry in
                            entryRow(entry)
                        }
                    }
                }
            }
            .padding()
        }
        .navigationTitle("Points History")
        .onAppear(perform: load)
    }

    @ViewBuilder
    private func entryRow(_ entry: [String: Any]) -> some View {
        let points = bcInt(entry["points"])
        let earned = points >= 0
        HStack {
            VStack(alignment: .leading, spacing: 2) {
                Text(bcString(entry["label"]).isEmpty ? bcString(entry["log_type"]) : bcString(entry["label"]))
                    .font(.subheadline).fontWeight(.medium)
                Text(bcShortDate(bcString(entry["date"])))
                    .font(.caption2).foregroundColor(.secondary)
            }
            Spacer()
            Text((earned ? "+" : "") + bcThousands(points))
                .font(.subheadline)
                .fontWeight(.bold)
                .foregroundColor(earned ? Color.green : Color.red)
        }
        .padding()
        .background(Color(.secondarySystemBackground))
        .cornerRadius(10)
    }

    private func load() {
        loading = true
        errorText = nil
        AppNetworkService.shared.requestObject("points-history.php", params: [:]) { result in
            loading = false
            switch result {
            case .failure:
                errorText = "Unable to load your points history."
            case .success(let object):
                let payload = bcPayload(object)
                if let error = payload.error {
                    errorText = error
                    return
                }
                let d = payload.data
                balance = bcInt(d["points_balance"])
                streakDay = bcInt(d["streak_day"])
                nextBonus = bcString(d["next_bonus"])
                spendMilestone = d["spend_milestone"] as? [String: Any]
                entries = bcArray(d["entries"])
            }
        }
    }
}

struct SpendMilestoneCard: View {
    let data: [String: Any]

    private var enabled: Bool { (data["enabled"] as? Bool) ?? ((data["enabled"] as? Int ?? 0) == 1) }
    private var reward: Int { bcInt(data["reward_coins"]) }
    private var target: Int { max(1, bcInt(data["target_amount"])) }
    private var spent: Double { (data["current_cycle_spend"] as? NSNumber)?.doubleValue ?? Double(bcString(data["current_cycle_spend"])) ?? 0 }
    private var left: Double { (data["remaining_amount"] as? NSNumber)?.doubleValue ?? Double(bcString(data["remaining_amount"])) ?? 0 }
    private var pct: Int { min(100, max(0, bcInt(data["percent"]))) }
    private var unlocked: Int { bcInt(data["milestones_awarded"]) }

    var body: some View {
        if enabled && reward > 0 {
            VStack(alignment: .leading, spacing: 8) {
                HStack {
                    Text("Spend ₦\(bcThousands(target)), Get \(bcThousands(reward)) Coins!")
                        .font(.subheadline.bold())
                        .foregroundColor(.white)
                    Spacer()
                    Text("\(pct)%")
                        .font(.caption.bold())
                        .foregroundColor(Color(red: 0.27, green: 0.10, blue: 0.01))
                        .padding(.horizontal, 8)
                        .padding(.vertical, 3)
                        .background(Color(red: 0.99, green: 0.88, blue: 0.28))
                        .clipShape(Capsule())
                }
                ProgressView(value: Double(pct), total: 100)
                    .tint(Color(red: 0.99, green: 0.88, blue: 0.28))
                    .background(Color.white.opacity(0.25))
                    .clipShape(Capsule())
                HStack {
                    Text("₦\(bcThousands(Int(spent))) spent" + (unlocked > 0 ? " · \(unlocked)x unlocked" : ""))
                        .font(.caption)
                        .foregroundColor(.white.opacity(0.9))
                    Spacer()
                    Text(left > 0 ? "₦\(bcThousands(Int(left))) left →" : "Goal reached! →")
                        .font(.caption.bold())
                        .foregroundColor(Color(red: 0.99, green: 0.88, blue: 0.28))
                }
            }
            .padding(14)
            .background(
                LinearGradient(
                    colors: [Color(red: 0.94, green: 0.27, blue: 0.27), Color(red: 0.73, green: 0.11, blue: 0.11)],
                    startPoint: .topLeading,
                    endPoint: .bottomTrailing
                )
            )
            .cornerRadius(16)
        }
    }
}
