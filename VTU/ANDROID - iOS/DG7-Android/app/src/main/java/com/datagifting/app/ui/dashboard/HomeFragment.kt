package com.datagifting.app.ui.dashboard

import android.app.AlertDialog
import android.content.Intent
import android.graphics.Color
import android.graphics.drawable.GradientDrawable
import android.os.Bundle
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.widget.*
import androidx.fragment.app.Fragment
import androidx.fragment.app.activityViewModels
import androidx.lifecycle.lifecycleScope
import androidx.navigation.fragment.findNavController
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout
import com.datagifting.app.R
import com.datagifting.app.api.RetrofitClient
import com.datagifting.app.data.model.ApiResult
import com.datagifting.app.ui.transactions.ReceiptHelper
import com.datagifting.app.util.Constants
import com.datagifting.app.util.PreferenceManager
import com.datagifting.app.util.safeNavigate
import com.datagifting.app.util.toNaira
import com.datagifting.app.viewmodel.MainViewModel
import kotlinx.coroutines.launch

/** Reference-inspired home. All amounts are real; existing purchase/receipt flows stay intact. */
class HomeFragment : Fragment() {
    companion object {
        private var lastShownPromoKey: String? = null
    }
    private val model: MainViewModel by activityViewModels()
    private lateinit var refresh: SwipeRefreshLayout
    private lateinit var root: LinearLayout
    private lateinit var balanceLabel: TextView
    private lateinit var greeting: TextView
    private lateinit var currencyButton: TextView
    private lateinit var trend: MobileBalanceTrend
    private lateinit var milestoneCard: LinearLayout
    private lateinit var history: LinearLayout
    private lateinit var actionsRow: LinearLayout
    private lateinit var shortcutsContainer: LinearLayout
    private lateinit var intlBanner: TextView
    private lateinit var bottomQuickLink: TextView
    private lateinit var prefs: PreferenceManager
    private var visible = true
    private var selected = "NGN"
    private var wallets = listOf<Pair<String, String>>()
    private var directory = listOf<Map<String, String>>()
    private var cachedSlugs = setOf<String>()
    private var directoryLoaded = false
    private var balanceAvailable = true
    private var hasAuthoritativeWallets = false
    private var profileBalance: java.math.BigDecimal = java.math.BigDecimal.ZERO
    private val orange get() = com.datagifting.app.util.BrandTheme.primary(requireContext())
    private fun dp(n: Int) = (n * resources.displayMetrics.density).toInt()
    private fun rounded(color: Int, radius: Int = 24) = GradientDrawable().apply { setColor(color); cornerRadius = dp(radius).toFloat() }
    private fun text(value: String, size: Float = 15f, color: Int = Color.WHITE) = TextView(requireContext()).apply {
        tag = "brand:text=" + if(color==Color.WHITE) "on_primary" else "on_surface"; text = value; textSize = size; setTextColor(color); setPadding(dp(8), dp(8), dp(8), dp(8))
    }
    private fun serviceIconColor(slug: String): Int = when (slug) {
        "crypto" -> Color.parseColor("#F7931A")
        "cards_group", "cards", "giftcards", "vcard" -> Color.parseColor("#7C3AED")
        "finpay" -> Color.parseColor("#0EA5E9")
        "airtime_group", "airtime" -> Color.parseColor("#FF6B35")
        "intl_airtime" -> Color.parseColor("#0284C7")
        "data" -> Color.parseColor("#4361EE")
        "utility_group" -> Color.parseColor("#F59E0B")
        "electric" -> Color.parseColor("#F7B731")
        "cable" -> Color.parseColor("#26DE81")
        "exam" -> Color.parseColor("#FC5C65")
        "betting" -> Color.parseColor("#E53935")
        "vtu", "sms" -> Color.parseColor("#16A34A")
        "international" -> Color.parseColor("#14B8A6")
        "tuition" -> Color.parseColor("#EC4899")
        "esim" -> Color.parseColor("#A855F7")
        "pos" -> Color.parseColor("#06B6D4")
        "manual_fund", "fund" -> Color.parseColor("#10B981")
        else -> orange
    }
    private fun serviceIconBackground(slug: String): Int {
        val c = serviceIconColor(slug)
        return Color.argb(40, Color.red(c), Color.green(c), Color.blue(c))
    }
    private fun action(label: String, glyph: String, iconColor: Int? = null, callback: () -> Unit) = LinearLayout(requireContext()).apply {
        orientation = LinearLayout.VERTICAL
        gravity = Gravity.CENTER
        minimumHeight = dp(80)
        setPadding(dp(4), dp(8), dp(4), dp(8))
        val icon = text(glyph, 26f).apply {
            gravity = Gravity.CENTER
            textAlignment = View.TEXT_ALIGNMENT_CENTER
            setPadding(0, 0, 0, 0)
            if (iconColor != null) {
                setTextColor(iconColor)
                background = rounded(Color.argb(40, Color.red(iconColor), Color.green(iconColor), Color.blue(iconColor)), 32)
                tag = "service:icon"
            } else {
                background = rounded(orange, 32)
            }
            contentDescription = label
        }
        addView(icon, LinearLayout.LayoutParams(dp(54), dp(54)))
        val labelView = text(label, 12f).apply {
            gravity = Gravity.CENTER
            textAlignment = View.TEXT_ALIGNMENT_CENTER
            maxLines = 2
            ellipsize = android.text.TextUtils.TruncateAt.END
            setPadding(dp(4), dp(6), dp(4), dp(2))
        }
        addView(labelView, LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT))
        isClickable = true; isFocusable = true; setOnClickListener { callback() }
    }
    override fun onCreateView(inflater: android.view.LayoutInflater, container: ViewGroup?, state: Bundle?): View {
        prefs = PreferenceManager(requireContext())
        refresh = SwipeRefreshLayout(requireContext())
        val scroll = ScrollView(requireContext()).apply { isFillViewport = true; tag="brand:bg=background"; setBackgroundColor(com.datagifting.app.util.BrandTheme.color(requireContext(), "background")) }
        root = LinearLayout(requireContext()).apply { orientation = LinearLayout.VERTICAL; setPadding(dp(16), dp(16), dp(16), dp(30)) }
        scroll.addView(root); refresh.addView(scroll)
        val hero = LinearLayout(requireContext()).apply {
            tag="brand:bg=primary"; orientation = LinearLayout.VERTICAL; setPadding(dp(18), dp(20), dp(18), dp(20))
            background = GradientDrawable(GradientDrawable.Orientation.TOP_BOTTOM, intArrayOf(orange, orange)).apply { cornerRadius = dp(32).toFloat() }
        }
        greeting = text("Hello, ${prefs.getString(Constants.KEY_FIRSTNAME)}", 18f)
        val header = LinearLayout(requireContext()).apply { gravity = Gravity.CENTER_VERTICAL }
        header.addView(greeting, LinearLayout.LayoutParams(0, -2, 1f))
        header.addView(text("🔔", 20f).apply { contentDescription = "Compliance and account notifications"; setOnClickListener { openNotificationsDialog() } })
        header.addView(text("◎", 25f).apply { contentDescription = "Account and profile"; setOnClickListener { findNavController().safeNavigate(R.id.nav_profile) } })
        hero.addView(header)
        val titleRow = LinearLayout(requireContext()).apply { gravity = Gravity.CENTER_VERTICAL }
        titleRow.addView(text("Wallet balance  ◉", 13f).apply { isFocusable=true; contentDescription="Show or hide wallet balance"; setOnClickListener { visible = !visible; renderBalance() } }, LinearLayout.LayoutParams(0,-2,1f))
        currencyButton = text("NGN ⌄", 14f).apply { background = rounded(orange); setOnClickListener { chooseWallet() } }
        titleRow.addView(currencyButton); hero.addView(titleRow)
        balanceLabel = text("Loading…", 38f).apply { setTypeface(typeface, android.graphics.Typeface.BOLD); setPadding(dp(8), dp(28), dp(8), dp(25)) }
        hero.addView(balanceLabel)
        trend=MobileBalanceTrend(requireContext())
        hero.addView(trend,LinearLayout.LayoutParams(-1,dp(66)))
        hero.addView(text("Your money. Your next move.", 12f, Color.WHITE))
        actionsRow = LinearLayout(requireContext())
        hero.addView(actionsRow); root.addView(hero)
        shortcutsContainer = LinearLayout(requireContext()).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(0, dp(18), 0, dp(10))
        }
        root.addView(shortcutsContainer)
        intlBanner = text("⊕  Global Airtime · Top up 170+ countries in Naira  →", 13f, com.datagifting.app.util.BrandTheme.color(requireContext(), "on_surface")).apply {
            tag = "brand:bg=surface"
            background = rounded(com.datagifting.app.util.BrandTheme.color(requireContext(), "surface"), 18)
            setPadding(dp(14), dp(12), dp(14), dp(12))
            setTypeface(typeface, 1)
            visibility = View.GONE
            setOnClickListener { openService("intl_airtime") }
        }
        root.addView(intlBanner, LinearLayout.LayoutParams(-1, -2).apply { setMargins(dp(3), 0, dp(3), dp(16)) })
        milestoneCard = LinearLayout(requireContext()).apply {
            orientation = LinearLayout.VERTICAL
            visibility = View.GONE
            background = GradientDrawable(
                GradientDrawable.Orientation.TL_BR,
                intArrayOf(Color.parseColor("#EF4444"), Color.parseColor("#B91C1C"))
            ).apply { cornerRadius = dp(18).toFloat() }
            setPadding(dp(16), dp(14), dp(16), dp(14))
            setOnClickListener { openService("points") }
        }
        root.addView(milestoneCard, LinearLayout.LayoutParams(-1, -2).apply { setMargins(dp(3), 0, dp(3), dp(16)) })
        history = LinearLayout(requireContext()).apply { tag="brand:bg=surface"; orientation=LinearLayout.VERTICAL; background=rounded(Color.WHITE,28); setPadding(dp(12),dp(14),dp(12),dp(14)) }
        history.addView(text("Transaction history  →",20f,Color.BLACK).apply { setTypeface(typeface,1); setOnClickListener { findNavController().safeNavigate(R.id.nav_transactions) } })
        root.addView(history)
        bottomQuickLink = text("Security", 13f, Color.LTGRAY).apply { gravity=Gravity.CENTER; minimumHeight=dp(48); setOnClickListener { services(null) } }
        root.addView(bottomQuickLink)
        directoryLoaded = prefs.hasMobileDirectoryLoaded()
        cachedSlugs = prefs.getMobileDirectorySlugs()
        renderServiceShortcuts()
        return refresh
    }
    override fun onViewCreated(view: View, state: Bundle?) {
        profileBalance = java.math.BigDecimal.valueOf(prefs.getDouble(Constants.KEY_BALANCE))
        renderBalance()
        model.profile.observe(viewLifecycleOwner) { result ->
            if(result is ApiResult.Success) {
                greeting.text="Hello, ${result.data.firstname}"
                profileBalance = java.math.BigDecimal.valueOf(result.data.balance)
                if (!hasAuthoritativeWallets || wallets.none { it.first == "NGN" }) {
                    wallets = listOf("NGN" to profileBalance.toPlainString()) + wallets.filterNot { it.first == "NGN" }
                }
                balanceAvailable = true
                renderBalance()
            }
        }
        model.transactions.observe(viewLifecycleOwner) { result ->
            if(result is ApiResult.Success) {
                trend.values=result.data.filter { it.status==1 }.reversed().map { it.balanceAfter }; trend.invalidate()
                while(history.childCount>1)history.removeViewAt(1)
                if(result.data.isEmpty())history.addView(text("No transactions yet",14f,Color.GRAY))
                result.data.take(5).forEach { tx ->
                    val row=LinearLayout(requireContext()).apply { orientation=LinearLayout.VERTICAL; setPadding(dp(4),dp(8),dp(4),dp(8)); isFocusable=true }
                    row.addView(text(tx.description,14f,Color.BLACK))
                    val status=when(tx.status) {1->"Completed";2->"Pending";else->"Failed"}
                    row.addView(text("${tx.amount.toNaira()} · $status · ${tx.date}",12f,Color.DKGRAY))
                    row.setOnClickListener { ReceiptHelper.showReceiptDialog(requireContext(),layoutInflater,tx) }
                    history.addView(row)
                }
            }
        }
        model.enabledServices.observe(viewLifecycleOwner) {
            if (view != null) renderServiceShortcuts()
            (activity as? com.datagifting.app.ui.MainActivity)?.applyMobileServiceVisibility(activeSlugs(), directoryLoaded)
        }
        refresh.setOnRefreshListener { load() }; load()
    }
    private fun load() {
        model.loadProfile(); model.loadServices(); model.loadTransactions(limit=5)
        viewLifecycleOwner.lifecycleScope.launch {
            try {
                val response=RetrofitClient.getService().mobileHome(mapOf("api_key" to prefs.getApiKey()))
                val body=response.body()
                if(response.isSuccessful && body?.get("status")=="success") {
                    @Suppress("UNCHECKED_CAST") val items=body["wallets"] as? List<Map<String, Any>> ?: emptyList()
                    val parsedWallets=items.mapNotNull { w -> val code=w["code"] as? String; val amount=w["balance"]?.toString()?.replace(",", "")?.trim(); if(code!=null && !amount.isNullOrEmpty()) code to amount else null }
                    hasAuthoritativeWallets = parsedWallets.isNotEmpty()
                    wallets=if(parsedWallets.isNotEmpty()) parsedWallets else listOf("NGN" to profileBalance.toPlainString())
                    @Suppress("UNCHECKED_CAST") val services=body["services"] as? List<Map<String,String>> ?: emptyList()
                    directory=services; balanceAvailable=true
                    cachedSlugs = services.mapNotNull { it["id"] }.toSet()
                    directoryLoaded = true
                    prefs.saveMobileDirectorySlugs(cachedSlugs)
                    (body["manual_funding_enabled"] as? Boolean)?.let { prefs.saveManualFundingEnabled(it) }
                    (activity as? com.datagifting.app.ui.MainActivity)?.applyMobileServiceVisibility(cachedSlugs, true)
                    if (view != null) renderServiceShortcuts()
                    if(wallets.none { it.first==selected })selected=wallets.firstOrNull()?.first ?: "NGN"
                    @Suppress("UNCHECKED_CAST") val promoAd = body["promo_ad"] as? Map<String, Any>
                    if (promoAd != null && context != null && view != null) {
                        val mode = promoAd["mode"]?.toString().orEmpty()
                        val adId = promoAd["id"]?.toString().orEmpty()
                        val upd = promoAd["updated_at"]?.toString().orEmpty()
                        val sig = prefs.getApiKey().takeLast(8) + ":" + mode + ":" + if (mode == "single") "${adId}_$upd" else "active"
                        if (lastShownPromoKey != sig) {
                            lastShownPromoKey = sig
                            PromoAdDialog.show(requireContext(), promoAd) { slug -> openService(slug) }
                        }
                    }
                    @Suppress("UNCHECKED_CAST") val ms = body["spend_milestone"] as? Map<String, Any>
                    if (view != null) renderSpendMilestone(ms)
                } else {
                    hasAuthoritativeWallets = false
                    if(wallets.isEmpty()) wallets=listOf("NGN" to profileBalance.toPlainString())
                    balanceAvailable=true; directory=emptyList()
                }
            } catch(_: Exception) {
                hasAuthoritativeWallets = false
                if(wallets.isEmpty()) wallets=listOf("NGN" to profileBalance.toPlainString())
                balanceAvailable=true
            }
            if(view!=null) { renderBalance(); refresh.isRefreshing=false }
        }
    }
    private fun renderSpendMilestone(ms: Map<String, Any>?) {
        val enabled = (ms?.get("enabled") as? Boolean) == true
        val reward = (ms?.get("reward_coins") as? Number)?.toLong() ?: 0L
        if (!enabled || reward <= 0L || context == null) {
            milestoneCard.visibility = View.GONE
            return
        }
        val target = (ms?.get("target_amount") as? Number)?.toDouble() ?: 50000.0
        val spent = (ms?.get("current_cycle_spend") as? Number)?.toDouble() ?: 0.0
        val left = (ms?.get("remaining_amount") as? Number)?.toDouble() ?: 0.0
        val pct = ((ms?.get("percent") as? Number)?.toInt() ?: 0).coerceIn(0, 100)
        val unlocked = (ms?.get("milestones_awarded") as? Number)?.toInt() ?: 0
        val fmt = java.text.DecimalFormat("#,##0")

        milestoneCard.removeAllViews()
        milestoneCard.visibility = View.VISIBLE

        val top = LinearLayout(requireContext()).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL }
        top.addView(TextView(requireContext()).apply {
            text = "Spend ₦${fmt.format(target)}, Get ${fmt.format(reward)} Coins!"
            textSize = 14f; setTextColor(Color.WHITE); setTypeface(typeface, android.graphics.Typeface.BOLD)
        }, LinearLayout.LayoutParams(0, -2, 1f))
        top.addView(TextView(requireContext()).apply {
            text = "$pct%"
            textSize = 12f; setTextColor(Color.parseColor("#451A03")); setTypeface(typeface, android.graphics.Typeface.BOLD)
            setPadding(dp(8), dp(2), dp(8), dp(2))
            background = rounded(Color.parseColor("#FDE047"), 12)
        })
        milestoneCard.addView(top)

        val bar = ProgressBar(requireContext(), null, android.R.attr.progressBarStyleHorizontal).apply {
            max = 100; progress = pct
            progressTintList = android.content.res.ColorStateList.valueOf(Color.parseColor("#FDE047"))
            progressBackgroundTintList = android.content.res.ColorStateList.valueOf(Color.argb(70, 255, 255, 255))
        }
        milestoneCard.addView(bar, LinearLayout.LayoutParams(-1, dp(8)).apply { setMargins(0, dp(8), 0, dp(6)) })

        val sub = LinearLayout(requireContext()).apply { orientation = LinearLayout.HORIZONTAL }
        sub.addView(TextView(requireContext()).apply {
            text = "₦${fmt.format(spent)} spent" + if (unlocked > 0) " · ${unlocked}x unlocked" else ""
            textSize = 12f; setTextColor(Color.parseColor("#FEF2F2"))
        }, LinearLayout.LayoutParams(0, -2, 1f))
        sub.addView(TextView(requireContext()).apply {
            text = if (left > 0) "₦${fmt.format(left)} left →" else "Goal reached! →"
            textSize = 12f; setTextColor(Color.parseColor("#FDE047")); setTypeface(typeface, android.graphics.Typeface.BOLD)
        })
        milestoneCard.addView(sub)
    }
    private fun renderBalance() {
        currencyButton.text="$selected ⌄"
        trend.visibility=if(visible && selected=="NGN") View.VISIBLE else View.GONE
        balanceLabel.text=when { !visible -> "••••••"; else -> {
            val amount=wallets.firstOrNull { it.first==selected }?.second?.replace(",", "")?.trim()?.toBigDecimalOrNull()
                ?: if(selected=="NGN") profileBalance else java.math.BigDecimal.ZERO
            "$selected ${java.text.DecimalFormat("#,##0.00").format(amount)}"
        } }
    }
    private fun activeSlugs(): Set<String> =
        if (directory.isNotEmpty()) directory.mapNotNull { it["id"] }.toSet() else cachedSlugs

    private fun renderServiceShortcuts() {
        if (context == null) return
        val slugs = activeSlugs()
        val hasSend = if (directory.isNotEmpty()) {
            directory.any { it["group"] == "Send" }
        } else {
            directoryLoaded && (slugs.contains("local") || slugs.contains("share") || slugs.contains("international") || slugs.contains("finpay"))
        }
        val hasVtu = if (directory.isNotEmpty()) {
            directory.any { it["group"] == "VTU" }
        } else {
            directoryLoaded && listOf("airtime", "data", "cable", "electric", "exam", "betting", "sms", "print", "intl_airtime").any { it in slugs }
        }

        actionsRow.removeAllViews()
        val heroActions = mutableListOf<View>()
        if (hasSend) heroActions.add(action("Send", "↗") { services("Send") })
        if (directoryLoaded && "invoice" in slugs) heroActions.add(action("Receive", "↙") { openService("invoice") })
        if (!directoryLoaded || "fund" in slugs || "accounts" in slugs) {
            heroActions.add(action("Top up", "+") { findNavController().safeNavigate(R.id.nav_fund_wallet) })
        }
        if (directoryLoaded && slugs.isNotEmpty()) heroActions.add(action("More", "⋮") { services(null) })
        actionsRow.visibility = if (heroActions.isEmpty()) View.GONE else View.VISIBLE
        heroActions.forEach { actionsRow.addView(it, LinearLayout.LayoutParams(0, -2, 1f)) }

        shortcutsContainer.removeAllViews()
        val enabledTiles = mutableListOf<Triple<String, String, String>>()
        if (directoryLoaded) {
            if (prefs.isWalletFeatureEnabled("crypto")) enabledTiles.add(Triple("Crypto", "₿", "crypto"))
            if (prefs.isWalletFeatureEnabled("cards") || prefs.isWalletFeatureEnabled("giftcards")) enabledTiles.add(Triple("Cards", "▱", "cards_group"))
            if ("finpay" in slugs) enabledTiles.add(Triple("FinPay", "⇄", "finpay"))
            if ("airtime" in slugs || "intl_airtime" in slugs) enabledTiles.add(Triple("Airtime", "☎", "airtime_group"))
            if ("data" in slugs) enabledTiles.add(Triple("Data", "⇅", "data"))
            if (listOf("cable", "electric", "exam", "betting").any { it in slugs }) enabledTiles.add(Triple("Utility", "⚡", "utility_group"))
            if (hasVtu) enabledTiles.add(Triple("VTU", "▤", "vtu"))
            if ("international" in slugs) enabledTiles.add(Triple("Send Abroad", "⊕", "international"))
            if ("tuition" in slugs) enabledTiles.add(Triple("Tuition", "★", "tuition"))
            if ("esim" in slugs) enabledTiles.add(Triple("eSIM", "◈", "esim"))
            if ("pos" in slugs) enabledTiles.add(Triple("POS Device", "▣", "pos"))
            val manualFundingOn = prefs.isManualFundingEnabled()
                ?: if (prefs.hasSiteServiceFlag("manual_funding")) prefs.isSiteServiceEnabled("manual_funding") else ("fund" in slugs)
            if (manualFundingOn) enabledTiles.add(Triple("Submit Payment", "₦", "manual_fund"))
        }

        if (enabledTiles.isEmpty()) {
            shortcutsContainer.visibility = View.GONE
        } else {
            shortcutsContainer.visibility = View.VISIBLE
            val rows = enabledTiles.chunked(4)
            rows.forEachIndexed { rIdx, rowItems ->
                val rowView = LinearLayout(requireContext()).apply {
                    orientation = LinearLayout.HORIZONTAL
                    setPadding(0, 0, 0, if (rIdx < rows.lastIndex) dp(8) else 0)
                }
                rowItems.forEach { (title, icon, slug) ->
                    val tile = action(title, icon, serviceIconColor(slug)) {
                        when (slug) {
                            "airtime_group" -> servicesForSlugs("Airtime", listOf("airtime", "intl_airtime"))
                            "utility_group" -> servicesForSlugs("Utility", listOf("cable", "electric", "exam", "betting"))
                            "vtu" -> services("VTU")
                            "cards_group" -> services("Cards")
                            "manual_fund" -> findNavController().safeNavigate(R.id.nav_fund_wallet, Bundle().apply { putInt("initial_tab", 2) })
                            else -> openService(slug)
                        }
                    }.apply {
                        tag = "brand:bg=surface"
                        background = rounded(com.datagifting.app.util.BrandTheme.color(requireContext(), "surface"), 18)
                    }
                    for (i in 0 until tile.childCount) {
                        val child = tile.getChildAt(i)
                        if (child is TextView && child.tag != "service:icon") child.tag = "brand:text=on_surface"
                        if (child is ViewGroup) for (k in 0 until child.childCount) child.getChildAt(k).tag = "brand:text=primary_text"
                    }
                    rowView.addView(tile, LinearLayout.LayoutParams(0, dp(112), 1f).apply { setMargins(dp(3), 0, dp(3), 0) })
                }
                for (spacer in rowItems.size until 4) {
                    rowView.addView(Space(requireContext()), LinearLayout.LayoutParams(0, dp(112), 1f).apply { setMargins(dp(3), 0, dp(3), 0) })
                }
                shortcutsContainer.addView(rowView)
            }
        }

        intlBanner.visibility = if (directoryLoaded && "intl_airtime" in slugs) View.VISIBLE else View.GONE

        val footerParts = mutableListOf<String>()
        if ("coins" in slugs || "points" in slugs) footerParts.add("Rewards")
        if ("kyc" in slugs) footerParts.add("KYC")
        footerParts.add("Security")
        if ("assistant" in slugs) footerParts.add("Support")
        bottomQuickLink.text = footerParts.joinToString(" · ")
        bottomQuickLink.visibility = if (directoryLoaded && slugs.isEmpty()) View.GONE else View.VISIBLE
    }

    private fun chooseWallet() {
        if(wallets.isEmpty()) { Toast.makeText(requireContext(),"Wallets are unavailable. Pull to refresh.",Toast.LENGTH_LONG).show(); return }
        val hasFx = "fx" in activeSlugs()
        val labels = if (hasFx) (wallets.map { it.first } + "Live currency conversion") else wallets.map { it.first }
        AlertDialog.Builder(requireContext()).setTitle("Choose an existing wallet").setItems(labels.toTypedArray()) { _,i -> if(hasFx && i==wallets.size) openService("fx") else { selected=wallets[i].first; renderBalance() } }.show()
    }
    private fun serviceIconAndTitle(slug: String, fallbackTitle: String): Pair<String, String> = when (slug) {
        "airtime" -> "☎" to "Local Airtime"
        "intl_airtime" -> "⊕" to "Global Airtime"
        "data" -> "⇅" to "Data bundles"
        "cable" -> "▤" to "Cable TV"
        "electric" -> "⚡" to "Electricity"
        "exam" -> "★" to "Exam PINs"
        "betting" -> "◈" to "Betting"
        else -> "•" to fallbackTitle
    }
    private fun servicesForSlugs(title: String, targetSlugs: List<String>) {
        val slugs = activeSlugs()
        val matched = if (directory.isNotEmpty()) {
            targetSlugs.mapNotNull { slug -> directory.firstOrNull { it["id"] == slug } }
        } else {
            targetSlugs.filter { it in slugs }.map { slug ->
                mapOf("id" to slug, "title" to serviceIconAndTitle(slug, slug).second)
            }
        }
        if (matched.isEmpty()) {
            Toast.makeText(requireContext(), "No available services. Pull to refresh.", Toast.LENGTH_LONG).show()
            return
        }
        val surfaceColor = com.datagifting.app.util.BrandTheme.color(requireContext(), "surface")
        val onSurfaceColor = com.datagifting.app.util.BrandTheme.color(requireContext(), "on_surface")
        val container = LinearLayout(requireContext()).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(dp(16), dp(10), dp(16), dp(10))
            setBackgroundColor(surfaceColor)
        }
        var dialog: AlertDialog? = null
        matched.forEach { item ->
            val slug = item["id"] ?: return@forEach
            val (glyph, label) = serviceIconAndTitle(slug, item["title"] ?: slug)
            val row = LinearLayout(requireContext()).apply {
                orientation = LinearLayout.HORIZONTAL
                gravity = Gravity.CENTER_VERTICAL
                setPadding(dp(8), dp(10), dp(8), dp(10))
                isClickable = true
                isFocusable = true
                val badge = TextView(requireContext()).apply {
                    text = glyph
                    textSize = 20f
                    gravity = Gravity.CENTER
                    setTextColor(serviceIconColor(slug))
                    background = rounded(serviceIconBackground(slug), 14)
                }
                addView(badge, LinearLayout.LayoutParams(dp(42), dp(42)))
                addView(TextView(requireContext()).apply {
                    text = label
                    textSize = 15f
                    setTextColor(onSurfaceColor)
                    setTypeface(typeface, android.graphics.Typeface.BOLD)
                    setPadding(dp(14), 0, 0, 0)
                }, LinearLayout.LayoutParams(0, -2, 1f))
                setOnClickListener {
                    dialog?.dismiss()
                    openService(slug)
                }
            }
            container.addView(row)
        }
        dialog = AlertDialog.Builder(requireContext())
            .setTitle(title)
            .setView(ScrollView(requireContext()).apply { addView(container) })
            .setNegativeButton("Close", null)
            .create()
        dialog.show()
    }
    private fun services(group: String?) {
        val items = directory.filter {
            val id = it["id"] ?: ""
            (group == null || it["group"] == group) &&
                (id !in setOf("cards", "giftcards", "crypto") || prefs.isWalletFeatureEnabled(id))
        }
        if(items.isEmpty()) { Toast.makeText(requireContext(),"No available services. Pull to refresh.",Toast.LENGTH_LONG).show(); return }
        AlertDialog.Builder(requireContext()).setTitle(group ?: "All services").setItems(items.map { "${it["group"]} · ${it["title"]}" }.toTypedArray()) { _,i -> openService(items[i]["id"] ?: "") }.show()
    }
    private fun openNotificationsDialog() {
        viewLifecycleOwner.lifecycleScope.launch {
            try {
                val resp = RetrofitClient.getService().kycAction(
                    mapOf("api_key" to prefs.getApiKey(), "action" to "notifications", "mark_read" to "1")
                )
                val body = resp.body()
                @Suppress("UNCHECKED_CAST")
                val items = (body?.get("items") as? List<Map<String, Any>>) ?: emptyList()
                prefs.saveBoolean("has_unread_compliance_notif", false)
                val lines = if (items.isEmpty()) {
                    arrayOf("No notifications yet.")
                } else {
                    items.map { item ->
                        val t = item["title"]?.toString().orEmpty()
                        val m = item["message"]?.toString().orEmpty()
                        val ts = item["created_at"]?.toString().orEmpty()
                        "$t\n$m" + if (ts.isNotBlank()) "\n($ts)" else ""
                    }.toTypedArray()
                }
                if (context != null) {
                    AlertDialog.Builder(requireContext())
                        .setTitle("Notifications")
                        .setItems(lines) { _, idx ->
                            val link = items.getOrNull(idx)?.get("link")?.toString().orEmpty()
                            if (link.contains("KYC", ignoreCase = true)) {
                                findNavController().safeNavigate(R.id.nav_kyc)
                            }
                        }
                        .setPositiveButton("Open KYC") { _, _ -> findNavController().safeNavigate(R.id.nav_kyc) }
                        .setNegativeButton("Close", null)
                        .show()
                }
            } catch (_: Exception) {
                if (context != null) {
                    Toast.makeText(requireContext(), "Unable to load notifications.", Toast.LENGTH_SHORT).show()
                }
            }
        }
    }

    private fun openService(slug: String) {
        val available = if (directory.isNotEmpty()) directory.any { it["id"] == slug } else (directoryLoaded && slug in cachedSlugs)
        if (!available ||
            (slug in setOf("cards", "giftcards", "crypto") && !prefs.isWalletFeatureEnabled(slug))
        ) {
            Toast.makeText(requireContext(), "This service is not available on your platform yet.", Toast.LENGTH_LONG).show()
            return
        }
        MobileServiceNavigator.launch(this, slug)
    }
}

/** Draw only recorded balance snapshots; never invent sample earnings or trends. */
private class MobileBalanceTrend(context: android.content.Context): View(context) {
    var values: List<Double> = emptyList()
    private val paint=android.graphics.Paint(android.graphics.Paint.ANTI_ALIAS_FLAG).apply { color=Color.WHITE; strokeWidth=3f; style=android.graphics.Paint.Style.STROKE; strokeCap=android.graphics.Paint.Cap.ROUND }
    override fun onDraw(canvas: android.graphics.Canvas) {
        super.onDraw(canvas)
        if(values.size<2)return
        val low=values.minOrNull() ?: return; val high=values.maxOrNull() ?: return
        val range=(high-low).coerceAtLeast(1.0); val path=android.graphics.Path()
        values.forEachIndexed { i,v -> val x=width.toFloat()*i/(values.size-1); val y=(height-8)*(1-(v-low)/range).toFloat()+4; if(i==0)path.moveTo(x,y) else path.lineTo(x,y) }
        paint.color=com.datagifting.app.util.BrandTheme.onPrimary(context); canvas.drawPath(path,paint)
    }
}
