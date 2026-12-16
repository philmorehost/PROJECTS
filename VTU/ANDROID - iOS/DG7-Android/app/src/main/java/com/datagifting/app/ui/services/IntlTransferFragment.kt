package com.datagifting.app.ui.services

import android.os.Bundle
import android.text.InputFilter
import android.text.InputType
import android.view.View
import android.widget.AdapterView
import android.widget.ArrayAdapter
import android.widget.Button
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.TextView
import androidx.fragment.app.Fragment
import androidx.lifecycle.lifecycleScope
import androidx.navigation.fragment.findNavController
import com.datagifting.app.R
import com.datagifting.app.api.RetrofitClient
import com.datagifting.app.api.TransactionPin
import com.datagifting.app.databinding.FragmentIntlTransferBinding
import com.datagifting.app.util.BrandTheme
import com.datagifting.app.util.LoadingOverlay
import com.datagifting.app.util.PreferenceManager
import com.datagifting.app.util.copyToClipboard
import com.datagifting.app.util.safeNavigate
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import com.google.android.material.snackbar.Snackbar
import kotlinx.coroutines.launch

class IntlTransferFragment : Fragment(R.layout.fragment_intl_transfer) {

    private var _binding: FragmentIntlTransferBinding? = null
    private val binding get() = _binding!!

    private var routeSnapshot: String = ""
    private var requestKey: String = ""
    private var kycRequired: Boolean = false
    private var pinRequired: Boolean = true
    private var services: List<Pair<String, String>> = emptyList()
    private var currencies: List<String> = listOf("USD", "GBP", "EUR", "USDC", "RLUSD", "USDT", "CNY", "CAD")
    private var networks: List<String> = listOf("XRPL", "ERC20", "TRC20", "BEP20", "SOL")
    private var balances: Map<String, Double> = emptyMap()
    private var vaCurrencies: List<String> = listOf("NGN", "GHS", "KES", "EGP")

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        _binding = FragmentIntlTransferBinding.bind(view)

        binding.btnBack.setOnClickListener { findNavController().popBackStack() }
        binding.btnGoKyc.setOnClickListener { findNavController().safeNavigate(R.id.nav_kyc) }
        binding.btnQuote.setOnClickListener { fetchQuote() }
        binding.btnSubmit.setOnClickListener { validateAndConfirm() }
        binding.btnCreateVa.setOnClickListener { createVirtualAccount() }

        binding.spinnerVaCurrency.adapter = ArrayAdapter(
            requireContext(), android.R.layout.simple_spinner_dropdown_item, vaCurrencies
        )
        binding.spinnerNetwork.adapter = ArrayAdapter(
            requireContext(), android.R.layout.simple_spinner_dropdown_item, networks
        )

        binding.spinnerService.onItemSelectedListener = object : AdapterView.OnItemSelectedListener {
            override fun onItemSelected(parent: AdapterView<*>?, v: View?, pos: Int, id: Long) {
                updateCorridorVisibility()
            }
            override fun onNothingSelected(parent: AdapterView<*>?) {}
        }

        binding.spinnerCurrency.onItemSelectedListener = object : AdapterView.OnItemSelectedListener {
            override fun onItemSelected(parent: AdapterView<*>?, v: View?, pos: Int, id: Long) {
                updateStablecoinVisibility()
            }
            override fun onNothingSelected(parent: AdapterView<*>?) {}
        }

        loadInfo()
    }

    private fun updateCorridorVisibility() {
        val slug = services.getOrNull(binding.spinnerService.selectedItemPosition)?.first ?: ""
        val isVa = slug == "virtual_accounts" || slug == "fixed_va"
        binding.llVaPanel.visibility = if (isVa) View.VISIBLE else View.GONE
        binding.llTransferPanel.visibility = if (isVa) View.GONE else View.VISIBLE
        if (slug == "stablecoins") {
            val idx = currencies.indexOf("USDC").takeIf { it >= 0 } ?: currencies.indexOf("RLUSD")
            if (idx >= 0) binding.spinnerCurrency.setSelection(idx)
        }
        updateStablecoinVisibility()
    }

    private fun updateStablecoinVisibility() {
        val slug = services.getOrNull(binding.spinnerService.selectedItemPosition)?.first ?: ""
        val cur = currencies.getOrNull(binding.spinnerCurrency.selectedItemPosition) ?: "USD"
        val isStable = slug == "stablecoins" || cur in listOf("USDC", "RLUSD", "USDT")
        binding.llNetworkWrap.visibility = if (isStable) View.VISIBLE else View.GONE
        binding.tilRecipientAccount.hint = if (isStable) {
            "Wallet Address (${networks.getOrNull(binding.spinnerNetwork.selectedItemPosition) ?: "XRPL / EVM"})"
        } else {
            "Account / IBAN / Routing / Wallet Address"
        }
    }

    private fun loadInfo() {
        LoadingOverlay.show(requireContext(), "Loading global transfers...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().intlTransfer(
                    mapOf("api_key" to prefs.getApiKey(), "action" to "info")
                )
                val body = resp.body()
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                if (!resp.isSuccessful || body?.get("status") != "success") {
                    binding.tvProviderInfo.text = body?.get("message") as? String ?: "Service unavailable"
                    binding.btnSubmit.isEnabled = false
                    return@launch
                }

                routeSnapshot = body["route_snapshot"] as? String ?: ""
                requestKey = body["request_key"] as? String ?: ""
                kycRequired = body["kyc_required"] as? Boolean ?: false
                pinRequired = body["pin_required"] as? Boolean ?: true

                val kycNote = body["kyc_notice"] as? String ?: ""
                binding.cardKycNotice.visibility = if (kycRequired) View.VISIBLE else View.GONE
                if (kycNote.isNotEmpty()) binding.tvKycDetail.text = kycNote

                val subNote = body["sub_note"] as? String ?: ""
                binding.tvProviderInfo.text = subNote.ifBlank { "Global transfers, multi-currency receiving accounts & USDC / RLUSD." }

                @Suppress("UNCHECKED_CAST")
                val rawBal = body["balances"] as? Map<String, Any> ?: emptyMap()
                balances = rawBal.mapValues { (_, v) -> (v as? Number)?.toDouble() ?: 0.0 }
                renderBalances()

                @Suppress("UNCHECKED_CAST")
                val svcList = body["services"] as? List<Map<String, Any>> ?: emptyList()
                services = svcList.mapNotNull { m ->
                    val slug = m["slug"] as? String ?: return@mapNotNull null
                    val label = m["label"] as? String ?: slug
                    val badge = m["badge"] as? String ?: ""
                    slug to if (badge.isNotBlank()) "$label · $badge" else label
                }
                binding.spinnerService.adapter = ArrayAdapter(
                    requireContext(),
                    android.R.layout.simple_spinner_dropdown_item,
                    services.map { it.second }
                )

                @Suppress("UNCHECKED_CAST")
                val curList = body["currencies"] as? List<String>
                if (!curList.isNullOrEmpty()) currencies = curList
                binding.spinnerCurrency.adapter = ArrayAdapter(
                    requireContext(),
                    android.R.layout.simple_spinner_dropdown_item,
                    currencies
                )

                @Suppress("UNCHECKED_CAST")
                val netList = body["networks"] as? List<String>
                if (!netList.isNullOrEmpty()) {
                    networks = netList
                    binding.spinnerNetwork.adapter = ArrayAdapter(
                        requireContext(),
                        android.R.layout.simple_spinner_dropdown_item,
                        networks
                    )
                }

                @Suppress("UNCHECKED_CAST")
                val vaCurList = body["va_currencies"] as? List<String>
                if (!vaCurList.isNullOrEmpty()) {
                    vaCurrencies = vaCurList
                    binding.spinnerVaCurrency.adapter = ArrayAdapter(
                        requireContext(),
                        android.R.layout.simple_spinner_dropdown_item,
                        vaCurrencies
                    )
                }

                @Suppress("UNCHECKED_CAST")
                renderVirtualAccounts(body["virtual_accounts"] as? List<Map<String, Any>> ?: emptyList())

                @Suppress("UNCHECKED_CAST")
                val history = body["requests"] as? List<Map<String, Any>> ?: emptyList()
                renderHistory(history)
                updateCorridorVisibility()
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                binding.tvProviderInfo.text = "Unable to connect. Please try again."
                binding.btnSubmit.isEnabled = false
            }
        }
    }

    private fun renderBalances() {
        val box = binding.llBalances
        box.removeAllViews()
        listOf("NGN", "USD", "GBP", "EUR", "USDC", "RLUSD").forEach { cur ->
            val amt = balances[cur] ?: 0.0
            val card = LinearLayout(requireContext()).apply {
                orientation = LinearLayout.VERTICAL
                setPadding(22, 14, 22, 14)
                tag = "brand:bg=surface"
                val lp = LinearLayout.LayoutParams(LinearLayout.LayoutParams.WRAP_CONTENT, LinearLayout.LayoutParams.WRAP_CONTENT)
                lp.marginEnd = 14
                layoutParams = lp
            }
            card.addView(TextView(requireContext()).apply {
                text = cur
                textSize = 11f
                setTypeface(typeface, android.graphics.Typeface.BOLD)
                tag = "brand:text=on_surface"
            })
            card.addView(TextView(requireContext()).apply {
                text = String.format("%.2f", amt)
                textSize = 14f
                setTypeface(typeface, android.graphics.Typeface.BOLD)
                tag = "brand:text=on_surface"
            })
            box.addView(card)
        }
    }

    private fun renderVirtualAccounts(accounts: List<Map<String, Any>>) {
        val box = binding.llVaList
        box.removeAllViews()
        if (accounts.isEmpty()) {
            box.addView(TextView(requireContext()).apply {
                text = "No fixed receiving accounts yet. Choose a currency below to provision one."
                textSize = 12f
                tag = "brand:text=on_surface"
            })
            return
        }
        accounts.forEach { va ->
            val cur = va["currency"] as? String ?: ""
            val acct = va["account_number"] as? String ?: ""
            val bank = va["bank_name"] as? String ?: ""
            val card = LinearLayout(requireContext()).apply {
                orientation = LinearLayout.HORIZONTAL
                setPadding(16, 12, 16, 12)
                tag = "brand:bg=surface"
                val lp = LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT)
                lp.bottomMargin = 8
                layoutParams = lp
            }
            val info = LinearLayout(requireContext()).apply {
                orientation = LinearLayout.VERTICAL
                layoutParams = LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f)
            }
            info.addView(TextView(requireContext()).apply {
                text = "$cur · $acct"
                textSize = 13f
                setTypeface(typeface, android.graphics.Typeface.BOLD)
                tag = "brand:text=on_surface"
            })
            info.addView(TextView(requireContext()).apply {
                text = bank
                textSize = 12f
                tag = "brand:text=on_surface"
            })
            val btnCopy = Button(requireContext()).apply {
                text = "Copy"
                textSize = 11f
                setOnClickListener {
                    requireContext().copyToClipboard("$cur Account", acct)
                    snack("Copied $cur account number")
                }
            }
            card.addView(info)
            card.addView(btnCopy)
            box.addView(card)
        }
    }

    private fun createVirtualAccount() {
        if (kycRequired) {
            snack("Complete KYC verification first")
            return
        }
        val cur = vaCurrencies.getOrNull(binding.spinnerVaCurrency.selectedItemPosition) ?: "NGN"
        val bvn = binding.etVaBvn.text?.toString()?.trim() ?: ""
        LoadingOverlay.show(requireContext(), "Creating $cur fixed virtual account...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().intlTransfer(
                    mapOf("api_key" to prefs.getApiKey(), "action" to "create_va", "currency" to cur, "bvn" to bvn)
                )
                val body = resp.body()
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                if (resp.isSuccessful && body?.get("status") == "success") {
                    snack(body["message"] as? String ?: "$cur receiving account ready")
                    loadInfo()
                } else {
                    snack(extractError(resp, "Could not create fixed virtual account"))
                }
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                snack("Network error. Please retry.")
            }
        }
    }

    private fun fetchQuote() {
        val amt = binding.etAmountUsd.text?.toString()?.trim()?.toDoubleOrNull() ?: 0.0
        if (amt <= 0) {
            snack("Enter a USD amount first")
            return
        }
        val cur = currencies.getOrNull(binding.spinnerCurrency.selectedItemPosition) ?: "USD"
        binding.tvQuoteResult.text = "Checking quote..."
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().intlTransfer(
                    mapOf("api_key" to prefs.getApiKey(), "action" to "quote", "amount_usd" to amt, "currency" to cur)
                )
                val body = resp.body()
                if (_binding == null) return@launch
                binding.tvQuoteResult.text = body?.get("quote_note") as? String
                    ?: extractError(resp, "Quote unavailable")
            } catch (_: Exception) {
                if (_binding != null) binding.tvQuoteResult.text = "Quote unavailable"
            }
        }
    }

    private fun validateAndConfirm() {
        if (kycRequired) {
            snack("Complete KYC verification first")
            return
        }
        val svcIdx = binding.spinnerService.selectedItemPosition
        val svcSlug = services.getOrNull(svcIdx)?.first ?: ""
        val cur = currencies.getOrNull(binding.spinnerCurrency.selectedItemPosition) ?: "USD"
        val net = networks.getOrNull(binding.spinnerNetwork.selectedItemPosition) ?: ""
        val amt = binding.etAmountUsd.text?.toString()?.trim()?.toDoubleOrNull() ?: 0.0
        val name = binding.etRecipientName.text?.toString()?.trim() ?: ""
        val country = binding.etRecipientCountry.text?.toString()?.trim()?.ifBlank {
            if (cur in listOf("USDC", "RLUSD", "USDT")) "Digital Dollar ($net)" else ""
        } ?: ""
        val account = binding.etRecipientAccount.text?.toString()?.trim() ?: ""

        if (svcSlug.isEmpty() || amt < 1.0 || name.isEmpty() || country.isEmpty() || account.isEmpty()) {
            snack("Fill in corridor, amount ($1+), recipient name, country, and account/wallet ID")
            return
        }

        if (pinRequired) {
            promptPin("Confirm Transfer Request") { pin -> submitTransfer(svcSlug, cur, net, amt, name, country, account, pin) }
        } else {
            submitTransfer(svcSlug, cur, net, amt, name, country, account, "")
        }
    }

    private fun submitTransfer(
        svcSlug: String, cur: String, net: String, amt: Double,
        name: String, country: String, account: String, pin: String
    ) {
        LoadingOverlay.show(requireContext(), "Submitting transfer request...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val payload = mutableMapOf<String, Any>(
                    "api_key" to prefs.getApiKey(),
                    "action" to "submit",
                    "route_snapshot" to routeSnapshot,
                    "request_key" to requestKey,
                    "service" to svcSlug,
                    "currency" to cur,
                    "amount_usd" to amt,
                    "recipient_name" to name,
                    "recipient_country" to country,
                    "recipient_account" to account
                )
                if (cur in listOf("USDC", "RLUSD", "USDT") || svcSlug == "stablecoins") {
                    payload["network"] = net
                }
                if (pin.isNotEmpty()) payload["pin"] = pin
                val resp = RetrofitClient.getService().intlTransfer(payload)
                val body = resp.body()
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                if (resp.isSuccessful && body?.get("status") == "success") {
                    val msg = body["message"] as? String ?: "Transfer request submitted"
                    requestKey = body["request_key"] as? String ?: requestKey
                    @Suppress("UNCHECKED_CAST")
                    val history = body["requests"] as? List<Map<String, Any>> ?: emptyList()
                    renderHistory(history)
                    binding.etAmountUsd.setText("")
                    binding.etRecipientName.setText("")
                    binding.etRecipientCountry.setText("")
                    binding.etRecipientAccount.setText("")
                    snack(msg)
                } else {
                    val code = body?.get("code") as? String ?: ""
                    val msg = extractError(resp, "Transfer request failed")
                    snack(msg)
                    if (code == "ROUTE_CHANGED") loadInfo()
                }
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                snack("Network error. Retry safely without changing fields.")
            }
        }
    }

    private fun renderHistory(rows: List<Map<String, Any>>) {
        val box = binding.llHistory
        box.removeAllViews()
        if (rows.isEmpty()) {
            box.addView(TextView(requireContext()).apply {
                text = "No international transfer requests yet."
                textSize = 13f
                tag = "brand:text=on_surface"
            })
            return
        }
        rows.forEach { row ->
            val card = LinearLayout(requireContext()).apply {
                orientation = LinearLayout.VERTICAL
                setPadding(16, 12, 16, 12)
                tag = "brand:bg=surface"
                val lp = LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT)
                lp.bottomMargin = 8
                layoutParams = lp
            }
            val ref = row["reference"] as? String ?: ""
            val status = row["status"] as? String ?: "pending"
            val summary = row["summary"] as? String ?: ""
            val created = row["created_at"] as? String ?: ""
            card.addView(TextView(requireContext()).apply {
                text = "$ref · ${status.uppercase()}"
                textSize = 13f
                setTypeface(typeface, android.graphics.Typeface.BOLD)
                tag = "brand:text=on_surface"
            })
            card.addView(TextView(requireContext()).apply {
                text = "$summary\n$created"
                textSize = 12f
                tag = "brand:text=on_surface"
            })
            box.addView(card)
        }
    }

    private fun promptPin(title: String, onPin: (String) -> Unit) {
        val input = EditText(requireContext()).apply {
            inputType = InputType.TYPE_CLASS_NUMBER or InputType.TYPE_NUMBER_VARIATION_PASSWORD
            filters = arrayOf(InputFilter.LengthFilter(4))
            hint = "4-digit Transaction PIN"
        }
        val wrap = FrameLayout(requireContext()).apply {
            setPadding(48, 16, 48, 8)
            addView(input)
        }
        val dlg = MaterialAlertDialogBuilder(requireContext())
            .setTitle(title)
            .setMessage("Enter your 4-digit Transaction PIN to confirm.")
            .setView(wrap)
            .setPositiveButton("Confirm") { _, _ ->
                val pin = input.text?.toString()?.trim() ?: ""
                if (pin.length != 4) snack("Enter your 4-digit Transaction PIN")
                else {
                    TransactionPin.current = pin
                    onPin(pin)
                }
            }
            .setNegativeButton("Cancel", null)
            .show()
        dlg.window?.decorView?.let { BrandTheme.applyView(it) }
    }

    private fun extractError(resp: retrofit2.Response<Map<String, Any>>, fallback: String): String {
        val bodyMsg = resp.body()?.get("message") as? String
        if (!bodyMsg.isNullOrBlank()) return bodyMsg
        return try {
            val raw = resp.errorBody()?.string().orEmpty()
            if (raw.isNotBlank()) org.json.JSONObject(raw).optString("message").ifBlank { fallback }
            else fallback
        } catch (_: Exception) {
            fallback
        }
    }

    private fun snack(msg: String) {
        view?.let { Snackbar.make(it, msg, Snackbar.LENGTH_LONG).show() }
    }

    override fun onDestroyView() {
        super.onDestroyView()
        _binding = null
    }
}
