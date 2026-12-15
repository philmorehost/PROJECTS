package com.datagifting.app.ui

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.graphics.Color
import android.net.ConnectivityManager
import android.net.Network
import android.net.NetworkCapabilities
import android.net.NetworkRequest
import android.os.Build
import android.os.Bundle
import android.view.View
import android.widget.Toast
import androidx.activity.OnBackPressedCallback
import androidx.appcompat.app.AppCompatActivity
import androidx.appcompat.app.AppCompatDelegate
import androidx.lifecycle.lifecycleScope
import androidx.navigation.NavController
import androidx.navigation.NavOptions
import androidx.navigation.fragment.NavHostFragment
import com.datagifting.app.R
import com.datagifting.app.api.RetrofitClient
import com.datagifting.app.databinding.ActivityMainBinding
import com.datagifting.app.ui.auth.LoginActivity
import com.datagifting.app.util.AppUpdateChecker
import com.datagifting.app.util.Constants
import com.datagifting.app.util.PreferenceManager
import com.datagifting.app.util.RequiredSetup
import com.google.android.material.snackbar.Snackbar
import kotlinx.coroutines.launch

class MainActivity : AppCompatActivity() {

    private lateinit var binding: ActivityMainBinding
    private lateinit var prefs: PreferenceManager
    private lateinit var connectivityManager: ConnectivityManager
    private lateinit var navController: NavController
    private var networkCallback: ConnectivityManager.NetworkCallback? = null
    private var isCurrentlyOnline = true
    private var kycGateLocked = false
    private var kycPollJob: kotlinx.coroutines.Job? = null

    private val complianceReceiver = object : BroadcastReceiver() {
        override fun onReceive(context: Context?, intent: Intent?) {
            if (intent?.action == RequiredSetup.ACTION_KYC_GATE_REQUIRED) {
                applyKycGateLock(true)
            }
            refreshComplianceGate()
        }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        // Apply dark mode preference before super.onCreate / setContentView
        val prefsEarly = PreferenceManager(this)
        val darkModeEnabled = prefsEarly.getBoolean(Constants.KEY_DARK_MODE, false)
        AppCompatDelegate.setDefaultNightMode(
            if (darkModeEnabled) AppCompatDelegate.MODE_NIGHT_YES
            else AppCompatDelegate.MODE_NIGHT_NO
        )

        super.onCreate(savedInstanceState)
        binding = ActivityMainBinding.inflate(layoutInflater)
        setContentView(binding.root)
        prefs = prefsEarly

        if (!prefs.isLoggedIn()) {
            startActivity(Intent(this, LoginActivity::class.java).apply {
                flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TASK
            })
            finish()
            return
        }

        val navHostFragment = supportFragmentManager.findFragmentById(R.id.nav_host_fragment) as NavHostFragment
        navController = navHostFragment.navController
        setupBottomNavigation()
        applyMobileServiceVisibility(prefs.getMobileDirectorySlugs(), prefs.hasMobileDirectoryLoaded())

        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() {
                if (kycGateLocked && navController.currentDestination?.id == R.id.nav_kyc) {
                    // Keep confined to the compliance gate until verified or signed out.
                    return
                }
                isEnabled = false
                onBackPressedDispatcher.onBackPressed()
                isEnabled = true
            }
        })

        navController.addOnDestinationChangedListener { _, destination, _ ->
            if (kycGateLocked && destination.id != R.id.nav_kyc) {
                navController.navigate(R.id.nav_kyc)
                return@addOnDestinationChangedListener
            }
            val blockedMsg = when (destination.id) {
                R.id.nav_vcard -> if (!prefs.isWalletFeatureEnabled("cards")) "Virtual Cards service is currently disabled." else null
                R.id.nav_giftcard -> if (!prefs.isWalletFeatureEnabled("giftcards")) "Gift Cards service is currently disabled." else null
                R.id.nav_crypto -> if (!prefs.isWalletFeatureEnabled("crypto")) "Crypto service is currently disabled." else null
                R.id.nav_wallet -> if (!isWalletTabVisible()) "Cards & Crypto services are currently disabled." else null
                else -> null
            }
            if (blockedMsg != null) {
                Toast.makeText(this, blockedMsg, Toast.LENGTH_SHORT).show()
                if (!navController.popBackStack()) {
                    navController.navigate(R.id.nav_home)
                }
                return@addOnDestinationChangedListener
            }
            if (destination.id in setOf(R.id.nav_home, R.id.nav_services, R.id.nav_wallet, R.id.nav_profile)) {
                binding.bottomNav.menu.findItem(destination.id)?.isChecked = true
            }
        }

        if (prefs.getBoolean("kyc_gate_locked", false)) {
            applyKycGateLock(true)
        }

        setupNetworkMonitoring()

        // Weekly Play In-App Updates check. No-ops while the 7-day window is open, and does
        // nothing at all for APKs sideloaded from the website (Play has no record of them).
        AppUpdateChecker.check(this)
        refreshComplianceGate()
    }

    override fun onStart() {
        super.onStart()
        val filter = IntentFilter().apply {
            addAction(RequiredSetup.ACTION_KYC_GATE_REQUIRED)
            addAction(RequiredSetup.ACTION_COMPLIANCE_UPDATE)
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            registerReceiver(complianceReceiver, filter, Context.RECEIVER_NOT_EXPORTED)
        } else {
            @Suppress("DEPRECATION")
            registerReceiver(complianceReceiver, filter)
        }
    }

    override fun onStop() {
        super.onStop()
        runCatching { unregisterReceiver(complianceReceiver) }
    }

    override fun onResume() {
        super.onResume()
        // Resume an IMMEDIATE update the user interrupted, so the old code cannot keep running.
        AppUpdateChecker.resumePendingImmediateUpdate(this)
        refreshComplianceGate()
        refreshMobileServicesDirectory()
        startKycPollingIfNeeded()
        runOnboardingChecks()
    }

    private fun setupBottomNavigation() {
        binding.bottomNav.setOnItemSelectedListener { item ->
            if (kycGateLocked) return@setOnItemSelectedListener false
            if (item.itemId == R.id.nav_home) {
                if (!navController.popBackStack(R.id.nav_home, false)) {
                    navController.navigate(R.id.nav_home)
                }
                return@setOnItemSelectedListener true
            }
            if (item.itemId == R.id.nav_wallet && !isWalletTabVisible()) {
                return@setOnItemSelectedListener false
            }
            if (navController.currentDestination?.id != item.itemId) {
                val opts = NavOptions.Builder()
                    .setLaunchSingleTop(true)
                    .setPopUpTo(R.id.nav_home, false)
                    .build()
                runCatching { navController.navigate(item.itemId, null, opts) }
            }
            true
        }
        binding.bottomNav.setOnItemReselectedListener { item ->
            if (kycGateLocked) return@setOnItemReselectedListener
            if (item.itemId == R.id.nav_home) {
                if (!navController.popBackStack(R.id.nav_home, false) &&
                    navController.currentDestination?.id != R.id.nav_home
                ) {
                    navController.navigate(R.id.nav_home)
                }
                return@setOnItemReselectedListener
            }
            if (navController.currentDestination?.id != item.itemId) {
                if (!navController.popBackStack(item.itemId, false)) {
                    val opts = NavOptions.Builder()
                        .setLaunchSingleTop(true)
                        .setPopUpTo(R.id.nav_home, false)
                        .build()
                    runCatching { navController.navigate(item.itemId, null, opts) }
                }
            }
        }
    }

    private fun isWalletTabVisible(): Boolean =
        prefs.isWalletFeatureEnabled("cards") ||
            prefs.isWalletFeatureEnabled("giftcards") ||
            prefs.isWalletFeatureEnabled("crypto")

    fun applyMobileServiceVisibility(slugs: Set<String>, loaded: Boolean = true) {
        val showWallet = isWalletTabVisible()
        val showServices = !loaded || slugs.isNotEmpty()
        binding.bottomNav.menu.findItem(R.id.nav_wallet)?.isVisible = showWallet
        binding.bottomNav.menu.findItem(R.id.nav_services)?.isVisible = showServices
        if (::navController.isInitialized) {
            val current = navController.currentDestination?.id
            if ((!showWallet && current in setOf(R.id.nav_wallet, R.id.nav_vcard, R.id.nav_giftcard, R.id.nav_crypto)) ||
                (loaded && !showServices && current == R.id.nav_services)
            ) {
                if (!navController.popBackStack(R.id.nav_home, false)) {
                    navController.navigate(R.id.nav_home)
                }
            }
        }
    }

    private fun refreshMobileServicesDirectory() {
        val apiKey = prefs.getApiKey()
        if (apiKey.isBlank()) return
        lifecycleScope.launch {
            try {
                val siteResp = RetrofitClient.getService().getSiteInfo()
                if (siteResp.isSuccessful) {
                    @Suppress("UNCHECKED_CAST")
                    val data = siteResp.body()?.get("data") as? Map<String, Any>
                    val siteServices = data?.get("services") as? Map<*, *>
                    if (siteServices != null) {
                        prefs.saveSiteServiceFlags(siteServices)
                    }
                }
            } catch (_: Exception) { }
            try {
                val svcResp = RetrofitClient.getService().getServices(mapOf("api_key" to apiKey))
                if (svcResp.isSuccessful) {
                    @Suppress("UNCHECKED_CAST")
                    val list = svcResp.body()?.get("services") as? List<String>
                    if (list != null) {
                        prefs.saveEnabledServices(list.toSet())
                    }
                }
            } catch (_: Exception) { }
            try {
                val resp = RetrofitClient.getService().mobileHome(mapOf("api_key" to apiKey))
                val body = resp.body()
                if (resp.isSuccessful && body?.get("status") == "success") {
                    @Suppress("UNCHECKED_CAST")
                    val items = body["services"] as? List<Map<String, String>> ?: emptyList()
                    val slugs = items.mapNotNull { it["id"] }.toSet()
                    prefs.saveMobileDirectorySlugs(slugs)
                    applyMobileServiceVisibility(slugs, true)
                    return@launch
                }
            } catch (_: Exception) { }
            applyMobileServiceVisibility(prefs.getMobileDirectorySlugs(), prefs.hasMobileDirectoryLoaded())
        }
    }

    override fun onPause() {
        super.onPause()
        kycPollJob?.cancel()
        kycPollJob = null
    }

    private fun startKycPollingIfNeeded() {
        kycPollJob?.cancel()
        if (!kycGateLocked) return
        kycPollJob = lifecycleScope.launch {
            while (kycGateLocked) {
                kotlinx.coroutines.delay(6000)
                refreshComplianceGate()
            }
        }
    }

    private fun runOnboardingChecks() {
        if (com.datagifting.app.util.OnboardingCoordinator.needsTotp(prefs)) {
            startActivity(Intent(this, com.datagifting.app.ui.security.TotpSetupActivity::class.java).apply {
                flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TASK
            })
            finish()
            return
        }
        if (kycGateLocked) return
        if (com.datagifting.app.util.OnboardingCoordinator.needsPin(prefs)) {
            if (::navController.isInitialized && navController.currentDestination?.id != R.id.nav_set_pin) {
                runCatching { navController.navigate(R.id.nav_set_pin) }
            }
            return
        }
        if (com.datagifting.app.util.OnboardingCoordinator.needsSecurityQuest(prefs)) {
            startActivity(Intent(this, com.datagifting.app.ui.security.LockActivity::class.java))
            return
        }
        com.datagifting.app.util.OnboardingCoordinator.maybeOfferBiometric(this, prefs)
    }

    fun refreshComplianceGate() {
        val apiKey = prefs.getApiKey()
        if (apiKey.isBlank()) return
        lifecycleScope.launch {
            try {
                val resp = RetrofitClient.getService().kycAction(mapOf("api_key" to apiKey, "action" to "status"))
                val body = resp.body()
                if (resp.isSuccessful && body?.get("status") == "success") {
                    val wasLocked = kycGateLocked
                    com.datagifting.app.util.OnboardingCoordinator.syncFlags(prefs, body)
                    val locked = (body["kyc_gate_locked"] as? Boolean)
                        ?: (((body["kyc_enforced"] as? Boolean) == true) && ((body["kyc_status"] as? Number)?.toInt() != 2))
                    prefs.saveBoolean("kyc_gate_locked", locked)
                    applyKycGateLock(locked)
                    if (locked) {
                        if (kycPollJob == null || kycPollJob?.isActive != true) startKycPollingIfNeeded()
                    } else {
                        kycPollJob?.cancel()
                        kycPollJob = null
                        if (wasLocked) {
                            Snackbar.make(binding.root, "Identity verified! Continuing setup…", Snackbar.LENGTH_SHORT).show()
                            if (::navController.isInitialized && navController.currentDestination?.id == R.id.nav_kyc) {
                                navController.popBackStack(R.id.nav_home, false)
                            }
                            runOnboardingChecks()
                        }
                    }
                }
            } catch (_: Exception) { }
        }
    }

    private fun applyKycGateLock(locked: Boolean) {
        kycGateLocked = locked
        binding.bottomNav.visibility = if (locked) View.GONE else View.VISIBLE
        if (locked && ::navController.isInitialized && navController.currentDestination?.id != R.id.nav_kyc) {
            runCatching { navController.navigate(R.id.nav_kyc) }
        } else if (!locked && ::navController.isInitialized && navController.currentDestination?.id == R.id.nav_kyc && prefs.getBoolean("kyc_just_unlocked", false)) {
            prefs.saveBoolean("kyc_just_unlocked", false)
            navController.popBackStack(R.id.nav_home, false)
            runOnboardingChecks()
        }
    }

    private fun setupNetworkMonitoring() {
        connectivityManager = getSystemService(Context.CONNECTIVITY_SERVICE) as ConnectivityManager

        // Check initial state
        val activeNetwork = connectivityManager.activeNetwork
        val caps = connectivityManager.getNetworkCapabilities(activeNetwork)
        isCurrentlyOnline = caps != null && (caps.hasTransport(NetworkCapabilities.TRANSPORT_WIFI)
                || caps.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR)
                || caps.hasTransport(NetworkCapabilities.TRANSPORT_ETHERNET))

        val request = NetworkRequest.Builder()
            .addCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)
            .build()

        networkCallback = object : ConnectivityManager.NetworkCallback() {
            override fun onAvailable(network: Network) {
                if (!isCurrentlyOnline) {
                    isCurrentlyOnline = true
                    runOnUiThread { showNetworkSnack("✅  Internet connection restored", Color.parseColor("#2E7D32")) }
                }
            }

            override fun onLost(network: Network) {
                isCurrentlyOnline = false
                runOnUiThread { showNetworkSnack("⚠️  No internet connection", Color.parseColor("#C62828"), indefinite = true) }
            }
        }
        connectivityManager.registerNetworkCallback(request, networkCallback!!)
    }

    private fun showNetworkSnack(msg: String, bgColor: Int, indefinite: Boolean = false) {
        val duration = if (indefinite) Snackbar.LENGTH_INDEFINITE else Snackbar.LENGTH_LONG
        Snackbar.make(binding.root, msg, duration).apply {
            view.setBackgroundColor(bgColor)
            view.findViewById<android.widget.TextView>(com.google.android.material.R.id.snackbar_text)
                ?.setTextColor(Color.WHITE)
        }.show()
    }

    override fun onDestroy() {
        super.onDestroy()
        networkCallback?.let { connectivityManager.unregisterNetworkCallback(it) }
    }
}
