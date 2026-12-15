package com.datagifting.app.ui.dashboard

import android.os.Bundle
import android.view.View
import android.widget.LinearLayout
import android.widget.TextView
import androidx.fragment.app.Fragment
import androidx.lifecycle.lifecycleScope
import androidx.navigation.fragment.findNavController
import com.datagifting.app.R
import com.datagifting.app.api.RetrofitClient
import com.datagifting.app.ui.MainActivity
import com.datagifting.app.util.PreferenceManager
import com.datagifting.app.util.safeNavigate
import kotlinx.coroutines.launch

class WalletFragment : Fragment(R.layout.fragment_wallet) {

    private lateinit var prefs: PreferenceManager

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        prefs = PreferenceManager(requireContext())
        val nav = findNavController()

        val goVcard: () -> Unit = { nav.safeNavigate(R.id.nav_vcard) }
        val goGiftcard: () -> Unit = { nav.safeNavigate(R.id.nav_giftcard) }
        val goCrypto: () -> Unit = { nav.safeNavigate(R.id.nav_crypto) }

        view.findViewById<LinearLayout>(R.id.card_virtual_card)?.setOnClickListener { goVcard() }
        view.findViewById<LinearLayout>(R.id.btn_open_vcard)?.setOnClickListener { goVcard() }

        view.findViewById<LinearLayout>(R.id.card_gift_card)?.setOnClickListener { goGiftcard() }
        view.findViewById<LinearLayout>(R.id.btn_open_giftcard)?.setOnClickListener { goGiftcard() }

        view.findViewById<LinearLayout>(R.id.card_crypto)?.setOnClickListener { goCrypto() }
        view.findViewById<LinearLayout>(R.id.btn_open_crypto)?.setOnClickListener { goCrypto() }

        applyVisibility(view, prefs.getMobileDirectorySlugs(), prefs.hasMobileDirectoryLoaded())
        refreshDirectory(view)
    }

    override fun onResume() {
        super.onResume()
        view?.let { refreshDirectory(it) }
    }

    private fun applyVisibility(root: View, slugs: Set<String>, loaded: Boolean) {
        val showVcard = loaded && slugs.contains("cards")
        val showGift = loaded && slugs.contains("giftcards")
        val showCrypto = loaded && slugs.contains("crypto")

        root.findViewById<View>(R.id.card_virtual_card)?.visibility = if (showVcard) View.VISIBLE else View.GONE
        root.findViewById<View>(R.id.card_gift_card)?.visibility = if (showGift) View.VISIBLE else View.GONE
        root.findViewById<View>(R.id.card_crypto)?.visibility = if (showCrypto) View.VISIBLE else View.GONE

        val hasCards = showVcard || showGift
        root.findViewById<TextView>(R.id.tv_wallet_title)?.text = when {
            hasCards && showCrypto -> "Cards & Crypto"
            hasCards -> "Cards"
            showCrypto -> "Crypto Wallets"
            else -> "Wallet"
        }
        root.findViewById<View>(R.id.tv_wallet_empty)?.visibility =
            if (loaded && !hasCards && !showCrypto) View.VISIBLE else View.GONE
    }

    private fun refreshDirectory(root: View) {
        val apiKey = prefs.getApiKey()
        if (apiKey.isBlank()) return
        viewLifecycleOwner.lifecycleScope.launch {
            try {
                val resp = RetrofitClient.getService().mobileHome(mapOf("api_key" to apiKey))
                val body = resp.body()
                if (resp.isSuccessful && body?.get("status") == "success") {
                    @Suppress("UNCHECKED_CAST")
                    val items = body["services"] as? List<Map<String, String>> ?: emptyList()
                    val slugs = items.mapNotNull { it["id"] }.toSet()
                    prefs.saveMobileDirectorySlugs(slugs)
                    if (view != null) {
                        applyVisibility(root, slugs, true)
                    }
                    (activity as? MainActivity)?.applyMobileServiceVisibility(slugs, true)
                }
            } catch (_: Exception) { }
        }
    }
}
