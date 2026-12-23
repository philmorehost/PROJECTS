package com.datagifting.app.util

import android.content.Context
import android.content.SharedPreferences
import androidx.security.crypto.EncryptedSharedPreferences
import androidx.security.crypto.MasterKey

class PreferenceManager(context: Context) {

    // Fail closed on Keystore failures: never fall back to plaintext credential storage.
    private val prefs: SharedPreferences = run {
        val masterKey = MasterKey.Builder(context.applicationContext)
            .setKeyScheme(MasterKey.KeyScheme.AES256_GCM).build()
        val encrypted = EncryptedSharedPreferences.create(
            context.applicationContext, Constants.PREF_NAME + "_secure_v1", masterKey,
            EncryptedSharedPreferences.PrefKeyEncryptionScheme.AES256_SIV,
            EncryptedSharedPreferences.PrefValueEncryptionScheme.AES256_GCM
        )
        val legacy = context.getSharedPreferences(Constants.PREF_NAME, Context.MODE_PRIVATE)
        if (legacy.all.isNotEmpty()) {
            // Discard legacy login credentials and force reauthentication after the upgrade.
            // Non-sensitive UI state can be rebuilt from the authenticated profile.
            check(legacy.edit().clear().commit()) { "Could not remove legacy credentials" }
        }
        encrypted
    }

    fun saveString(key: String, value: String) = prefs.edit().putString(key, value).apply()
    fun getString(key: String, default: String = "") = prefs.getString(key, default) ?: default

    fun saveBoolean(key: String, value: Boolean) = prefs.edit().putBoolean(key, value).apply()
    fun getBoolean(key: String, default: Boolean = false) = prefs.getBoolean(key, default)

    fun saveDouble(key: String, value: Double) = prefs.edit().putString(key, value.toString()).apply()
    fun getDouble(key: String, default: Double = 0.0) = prefs.getString(key, default.toString())?.toDoubleOrNull() ?: default

    fun saveLong(key: String, value: Long) = prefs.edit().putLong(key, value).apply()
    fun getLong(key: String, default: Long = 0L) = prefs.getLong(key, default)

    fun isLoggedIn() = getBoolean(Constants.KEY_IS_LOGGED_IN, false) && getApiKey().isNotBlank()
    fun getApiKey() = getString(Constants.KEY_API_KEY)

    fun saveLoginData(
        apiKey: String, username: String, firstname: String, lastname: String,
        email: String, phone: String, balance: Double, accountLevel: Int, pinSet: Boolean
    ) {
        prefs.edit().apply {
            putString(Constants.KEY_API_KEY, apiKey)
            putString(Constants.KEY_USERNAME, username)
            putString(Constants.KEY_FIRSTNAME, firstname)
            putString(Constants.KEY_LASTNAME, lastname)
            putString(Constants.KEY_EMAIL, email)
            putString(Constants.KEY_PHONE, phone)
            putString(Constants.KEY_BALANCE, balance.toString())
            putString(Constants.KEY_ACCOUNT_LEVEL, accountLevel.toString())
            putBoolean(Constants.KEY_PIN_SET, pinSet)
            putBoolean(Constants.KEY_IS_LOGGED_IN, true)
        }.apply()
    }

    fun clear() = prefs.edit().clear().apply()

    fun signOutPreservingBiometric() {
        val bioEnabled = getBoolean(Constants.KEY_BIOMETRIC_ENABLED, false)
        val bioToken = if (bioEnabled) getString(Constants.KEY_BIOMETRIC_SESSION_TOKEN).ifBlank { getApiKey() } else ""
        val bioUser = if (bioEnabled) getString(Constants.KEY_BIOMETRIC_USERNAME).ifBlank { getString(Constants.KEY_USERNAME) } else ""
        val darkMode = getBoolean(Constants.KEY_DARK_MODE, false)
        val siteTitle = getString(Constants.KEY_SITE_TITLE)
        val logoUrl = getString(Constants.KEY_LOGO_URL)
        val supEmail = getString(Constants.KEY_SUPPORT_EMAIL)
        val supWa = getString(Constants.KEY_SUPPORT_WHATSAPP)
        val regOn = getBoolean(Constants.KEY_REGISTRATION_ENABLED, true)
        val resetOn = getBoolean(Constants.KEY_PASSWORD_RESET_ENABLED, true)
        val promptShown = getBoolean(Constants.KEY_BIOMETRIC_PROMPT_SHOWN, false)
        prefs.edit().clear().apply {
            putBoolean(Constants.KEY_DARK_MODE, darkMode)
            putBoolean(Constants.KEY_REGISTRATION_ENABLED, regOn)
            putBoolean(Constants.KEY_PASSWORD_RESET_ENABLED, resetOn)
            putBoolean(Constants.KEY_BIOMETRIC_PROMPT_SHOWN, promptShown)
            if (siteTitle.isNotEmpty()) putString(Constants.KEY_SITE_TITLE, siteTitle)
            if (logoUrl.isNotEmpty()) putString(Constants.KEY_LOGO_URL, logoUrl)
            if (supEmail.isNotEmpty()) putString(Constants.KEY_SUPPORT_EMAIL, supEmail)
            if (supWa.isNotEmpty()) putString(Constants.KEY_SUPPORT_WHATSAPP, supWa)
            if (bioEnabled && bioToken.isNotBlank()) {
                putBoolean(Constants.KEY_BIOMETRIC_ENABLED, true)
                putString(Constants.KEY_BIOMETRIC_SESSION_TOKEN, bioToken)
                putString(Constants.KEY_BIOMETRIC_USERNAME, bioUser)
            }
        }.apply()
    }

    fun saveEnabledServices(services: Set<String>) =
        prefs.edit()
            .putStringSet(Constants.KEY_ENABLED_SERVICES, HashSet(services))
            .putBoolean("enabled_services_loaded", true)
            .apply()

    fun getEnabledServices(): Set<String> =
        prefs.getStringSet(Constants.KEY_ENABLED_SERVICES, emptySet())?.toSet() ?: emptySet()

    fun hasEnabledServicesLoaded(): Boolean =
        prefs.getBoolean("enabled_services_loaded", false)

    fun saveSiteServiceFlags(services: Map<*, *>) {
        val ed = prefs.edit()
        services.forEach { (k, v) ->
            val key = k?.toString()?.trim()?.lowercase() ?: return@forEach
            val on = (v as? Number)?.toInt() != 0 && v != false && v?.toString() != "0"
            ed.putBoolean("site_sc_$key", on)
        }
        ed.putBoolean("site_service_flags_loaded", true).apply()
    }

    fun hasSiteServiceFlag(key: String): Boolean =
        prefs.contains("site_sc_${key.lowercase()}")

    fun isSiteServiceEnabled(key: String): Boolean =
        prefs.getBoolean("site_sc_${key.lowercase()}", false)

    fun saveMobileDirectorySlugs(slugs: Set<String>) =
        prefs.edit()
            .putStringSet("mobile_directory_slugs", HashSet(slugs))
            .putBoolean("mobile_directory_loaded", true)
            .apply()

    fun getMobileDirectorySlugs(): Set<String> =
        prefs.getStringSet("mobile_directory_slugs", emptySet())?.toSet() ?: emptySet()

    fun hasMobileDirectoryLoaded(): Boolean =
        prefs.getBoolean("mobile_directory_loaded", false)

    fun saveManualFundingEnabled(enabled: Boolean) =
        prefs.edit()
            .putBoolean("mobile_manual_funding_enabled", enabled)
            .putBoolean("mobile_manual_funding_loaded", true)
            .apply()

    fun isManualFundingEnabled(): Boolean? =
        if (prefs.getBoolean("mobile_manual_funding_loaded", false)) {
            prefs.getBoolean("mobile_manual_funding_enabled", false)
        } else null

    fun isWalletFeatureEnabled(slug: String): Boolean {
        val scKey = when (slug) {
            "cards" -> "virtual_card"
            "giftcards" -> "gift_card"
            "crypto" -> "crypto_hub"
            else -> return true
        }
        if (hasSiteServiceFlag(scKey) && !isSiteServiceEnabled(scKey)) return false
        if (hasEnabledServicesLoaded() && scKey !in getEnabledServices()) return false
        if (hasMobileDirectoryLoaded() && slug !in getMobileDirectorySlugs()) return false
        return (hasMobileDirectoryLoaded() && slug in getMobileDirectorySlugs()) ||
            (hasEnabledServicesLoaded() && scKey in getEnabledServices()) ||
            (hasSiteServiceFlag(scKey) && isSiteServiceEnabled(scKey))
    }

    fun getAiVoiceStatus(): Int = prefs.getInt("ai_voice_status", 0)
    fun getTrustScore(): Int = prefs.getInt("trust_score", 50)
}
