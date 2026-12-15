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
import com.datagifting.app.databinding.FragmentFinpayBinding
import com.datagifting.app.util.BrandTheme
import com.datagifting.app.util.LoadingOverlay
import com.datagifting.app.util.PreferenceManager
import com.datagifting.app.util.copyToClipboard
import com.datagifting.app.util.safeNavigate
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import com.google.android.material.snackbar.Snackbar
import kotlinx.coroutines.launch

class FinPayFragment : Fragment(R.layout.fragment_finpay) {

    private var _binding: FragmentFinpayBinding? = null
    private val binding get() = _binding!!

    private var routeSnapshot: String = ""
    private var requestKey: String = ""
    private var kycRequired: Boolean = false
    private var pinRequired: Boolean = true
    private var hideBalances: Boolean = false
    private var balances: Map<String, Double> = emptyMap()
    private var cnyChannels: List<Pair<String, String>> = listOf(
        "ALIPAY" to "Alipay (CNY)",
        "WECHAT" to "WeChat Pay (CNY)"
    )

    private val vaCurrencies = listOf("GHS", "USD", "NGN", "ZAR")
    private val wireCurrencies = listOf("USD", "GBP", "EUR", "CAD")
    private val scTokens = listOf("USDC", "USDT")
    private val scNetworks = listOf("TRC20", "ERC20", "BEP20", "SOL")
    private val fxCurrencies = listOf("NGN", "GHS", "USD", "ZAR", "CNY", "GBP", "EUR")

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        _binding = FragmentFinpayBinding.bind(view)

        binding.btnBack.setOnClickListener { findNavController().popBackStack() }
        binding.btnGoKyc.setOnClickListener { findNavController().safeNavigate(R.id.nav_kyc) }
        binding.btnToggleBalances.setOnClickListener {
            hideBalances = !hideBalances
            binding.btnToggleBalances.text = if (hideBalances) "Show" else "Hide"
            renderBalances()
        }

        val tabs = listOf(
            "Virtual Accounts (GHS / USD / NGN / ZAR) · NEW",
            "Global Wire Payout · NEW",
            "Pay to China (CNY / RMB) · NEW",
            "Stablecoin Pay (USDC / USDT) · NEW",
            "Payment Link & Collection · NEW",
            "Live Exchange Rates · NEW"
        )
        binding.spinnerService.adapter = ArrayAdapter(requireContext(), android.R.layout.simple_spinner_dropdown_item, tabs)
        binding.spinnerService.onItemSelectedListener = object : AdapterView.OnItemSelectedListener {
            override fun onItemSelected(parent: AdapterView<*>?, v: View?, pos: Int, id: Long) { showSection(pos) }
            override fun onNothingSelected(parent: AdapterView<*>?) {}
        }

        binding.spinnerVaCurrency.adapter = ArrayAdapter(requireContext(), android.R.layout.simple_spinner_dropdown_item, vaCurrencies)
        binding.spinnerWireCurrency.adapter = ArrayAdapter(requireContext(), android.R.layout.simple_spinner_dropdown_item, wireCurrencies)
        binding.spinnerScToken.adapter = ArrayAdapter(requireContext(), android.R.layout.simple_spinner_dropdown_item, scTokens)
        binding.spinnerScNetwork.adapter = ArrayAdapter(requireContext(), android.R.layout.simple_spinner_dropdown_item, scNetworks)
        binding.spinnerLinkCurrency.adapter = ArrayAdapter(requireContext(), android.R.layout.simple_spinner_dropdown_item, vaCurrencies)
        binding.spinnerFxFrom.adapter = ArrayAdapter(requireContext(), android.R.layout.simple_spinner_dropdown_item, fxCurrencies)
        binding.spinnerFxTo.adapter = ArrayAdapter(requireContext(), android.R.layout.simple_spinner_dropdown_item, listOf("GHS", "USD", "CNY", "NGN", "ZAR"))

        binding.btnCreateVa.setOnClickListener { createVirtualAccount() }
        binding.btnVerifyCollection.setOnClickListener { verifyCollection() }
        binding.btnSubmitWire.setOnClickListener { submitWire() }
        binding.btnSubmitChina.setOnClickListener { submitChina() }
        binding.btnSubmitStablecoin.setOnClickListener { submitStablecoin() }
        binding.btnCreateLink.setOnClickListener { createPaymentLink() }
        binding.btnCheckFx.setOnClickListener { checkFxQuote() }

        showSection(0)
        loadInfo()
    }

    private fun showSection(index: Int) {
        val sections = listOf(
            binding.llSecVa, binding.llSecWire, binding.llSecChina,
            binding.llSecStablecoin, binding.llSecLink, binding.llSecFx
        )
        sections.forEachIndexed { idx, v -> v.visibility = if (idx == index) View.VISIBLE else View.GONE }
    }

    private fun loadInfo() {
        LoadingOverlay.show(requireContext(), "Loading FinPay Multi-Currency...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().finpay(
                    mapOf("api_key" to prefs.getApiKey(), "action" to "info")
                )
                val body = resp.body()
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                if (!resp.isSuccessful || body?.get("status") != "success") {
                    binding.tvProviderInfo.text = extractError(resp, "FinPay is temporarily unavailable.")
                    return@launch
                }
                applyInfoBody(body)
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                binding.tvProviderInfo.text = "Unable to connect. Please try again."
            }
        }
    }

    @Suppress("UNCHECKED_CAST")
    private fun applyInfoBody(body: Map<String, Any>) {
        routeSnapshot = body["route_snapshot"] as? String ?: routeSnapshot
        requestKey = body["request_key"] as? String ?: requestKey
        kycRequired = body["kyc_required"] as? Boolean ?: false
        pinRequired = body["pin_required"] as? Boolean ?: true

        val kycNote = body["kyc_notice"] as? String ?: ""
        binding.cardKycNotice.visibility = if (kycRequired) View.VISIBLE else View.GONE
        if (kycNote.isNotBlank()) binding.tvKycDetail.text = kycNote

        val subNote = body["sub_note"] as? String ?: "Multi-currency collections, Global Wire, China CNY & Stablecoin payouts."
        binding.tvProviderInfo.text = subNote

        val rawBal = body["balances"] as? Map<String, Any> ?: emptyMap()
        balances = rawBal.mapValues { (_, v) -> (v as? Number)?.toDouble() ?: 0.0 }
        renderBalances()

        val banks = body["cny_banks"] as? List<Map<String, Any>> ?: emptyList()
        val ch = mutableListOf("ALIPAY" to "Alipay (CNY)", "WECHAT" to "WeChat Pay (CNY)")
        banks.forEach { b ->
            val code = b["code"] as? String ?: ""
            val name = b["name"] as? String ?: ""
            if (code.isNotBlank() && name.isNotBlank()) ch.add(code to name)
        }
        cnyChannels = ch
        binding.spinnerChinaChannel.adapter = ArrayAdapter(
            requireContext(),
            android.R.layout.simple_spinner_dropdown_item,
            cnyChannels.map { it.second }
        )

        renderVirtualAccounts(body["virtual_accounts"] as? List<Map<String, Any>> ?: emptyList())
        renderHistory(
            body["ledger_history"] as? List<Map<String, Any>> ?: emptyList(),
            body["requests"] as? List<Map<String, Any>> ?: emptyList()
        )
    }

    private fun renderBalances() {
        val box = binding.llBalances
        box.removeAllViews()
        val order = listOf("NGN", "GHS", "USD", "ZAR", "USDC", "USDT")
        order.forEach { cur ->
            val amt = balances[cur] ?: 0.0
            val card = LinearLayout(requireContext()).apply {
                orientation = LinearLayout.VERTICAL
                setPadding(24, 16, 24, 16)
                tag = "brand:bg=surface"
                val lp = LinearLayout.LayoutParams(LinearLayout.LayoutParams.WRAP_CONTENT, LinearLayout.LayoutParams.WRAP_CONTENT)
                lp.marginEnd = 16
                layoutParams = lp
            }
            card.addView(TextView(requireContext()).apply {
                text = cur
                textSize = 11f
                setTypeface(typeface, android.graphics.Typeface.BOLD)
                tag = "brand:text=on_surface"
            })
            card.addView(TextView(requireContext()).apply {
                text = if (hideBalances) "••••" else String.format("%.2f", amt)
                textSize = 15f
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
                text = "No FinPay collection accounts provisioned yet. Pick a currency below to generate one."
                textSize = 12f
                tag = "brand:text=on_surface"
            })
            return
        }
        accounts.forEach { va ->
            val cur = va["currency"] as? String ?: ""
            val acct = va["account_number"] as? String ?: ""
            val bank = va["bank_name"] as? String ?: ""
            val name = va["account_name"] as? String ?: ""

            val card = LinearLayout(requireContext()).apply {
                orientation = LinearLayout.HORIZONTAL
                setPadding(16, 12, 16, 12)
                tag = "brand:bg=surface"
                val lp = LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT)
                lp.bottomMargin = 10
                layoutParams = lp
            }
            val info = LinearLayout(requireContext()).apply {
                orientation = LinearLayout.VERTICAL
                layoutParams = LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f)
            }
            info.addView(TextView(requireContext()).apply {
                text = "$cur · $acct"
                textSize = 14f
                setTypeface(typeface, android.graphics.Typeface.BOLD)
                tag = "brand:text=on_surface"
            })
            info.addView(TextView(requireContext()).apply {
                text = "$bank · $name"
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
        if (kycRequired) { snack("Complete KYC verification first"); return }
        val cur = vaCurrencies.getOrNull(binding.spinnerVaCurrency.selectedItemPosition) ?: "GHS"
        val bvn = binding.etVaBvn.text?.toString()?.trim() ?: ""
        if (cur == "NGN" && bvn.length != 11) {
            snack("Enter your 11-digit BVN for an NGN collection account")
            return
        }
        performAction(
            "Provisioning $cur account...",
            mapOf("action" to "create_va", "currency" to cur, "bvn" to bvn)
        ) { loadInfo() }
    }

    private fun verifyCollection() {
        val ref = binding.etVerifyRef.text?.toString()?.trim() ?: ""
        performAction(
            "Verifying collection...",
            mapOf("action" to "verify_collection", "reference" to ref)
        ) { loadInfo() }
    }

    private fun submitWire() {
        if (kycRequired) { snack("Complete KYC verification first"); return }
        val name = binding.etWireName.text?.toString()?.trim() ?: ""
        val account = binding.etWireAccount.text?.toString()?.trim() ?: ""
        val bank = binding.etWireBank.text?.toString()?.trim() ?: ""
        val cur = wireCurrencies.getOrNull(binding.spinnerWireCurrency.selectedItemPosition) ?: "USD"
        val amt = binding.etWireAmount.text?.toString()?.trim()?.toDoubleOrNull() ?: 0.0
        if (name.isEmpty() || account.isEmpty() || bank.isEmpty() || amt < 1.0) {
            snack("Fill in beneficiary name, IBAN/account, bank, and amount ($1+)")
            return
        }
        confirmWithPin("Confirm Global Wire ($cur $amt)") { pin ->
            val payload = mutableMapOf<String, Any>(
                "action" to "submit_wire",
                "route_snapshot" to routeSnapshot,
                "request_key" to requestKey,
                "beneficiary_name" to name,
                "account_number" to account,
                "bank_name" to bank,
                "currency" to cur,
                "amount" to amt
            )
            if (pin.isNotEmpty()) payload["pin"] = pin
            performAction("Submitting global wire...", payload) {
                binding.etWireName.setText("")
                binding.etWireAccount.setText("")
                binding.etWireBank.setText("")
                binding.etWireAmount.setText("")
                loadInfo()
            }
        }
    }

    private fun submitChina() {
        if (kycRequired) { snack("Complete KYC verification first"); return }
        val name = binding.etChinaName.text?.toString()?.trim() ?: ""
        val account = binding.etChinaAccount.text?.toString()?.trim() ?: ""
        val chCode = cnyChannels.getOrNull(binding.spinnerChinaChannel.selectedItemPosition)?.first ?: "ALIPAY"
        val amt = binding.etChinaAmount.text?.toString()?.trim()?.toDoubleOrNull() ?: 0.0
        if (name.isEmpty() || account.isEmpty() || amt < 1.0) {
            snack("Fill in recipient name, Alipay/WeChat/Bank ID, and USD amount ($1+)")
            return
        }
        confirmWithPin("Confirm China CNY Payout ($$amt)") { pin ->
            val payload = mutableMapOf<String, Any>(
                "action" to "submit_china",
                "route_snapshot" to routeSnapshot,
                "request_key" to requestKey,
                "recipient_name" to name,
                "account_number" to account,
                "channel" to chCode,
                "amount_usd" to amt
            )
            if (pin.isNotEmpty()) payload["pin"] = pin
            performAction("Submitting China CNY payout...", payload) {
                binding.etChinaName.setText("")
                binding.etChinaAccount.setText("")
                binding.etChinaAmount.setText("")
                loadInfo()
            }
        }
    }

    private fun submitStablecoin() {
        if (kycRequired) { snack("Complete KYC verification first"); return }
        val token = scTokens.getOrNull(binding.spinnerScToken.selectedItemPosition) ?: "USDC"
        val network = scNetworks.getOrNull(binding.spinnerScNetwork.selectedItemPosition) ?: "TRC20"
        val address = binding.etScAddress.text?.toString()?.trim() ?: ""
        val amt = binding.etScAmount.text?.toString()?.trim()?.toDoubleOrNull() ?: 0.0
        if (address.length < 10 || amt < 1.0) {
            snack("Enter a valid wallet address and amount ($1+)")
            return
        }
        confirmWithPin("Confirm $token ($network) Payout") { pin ->
            val payload = mutableMapOf<String, Any>(
                "action" to "submit_stablecoin",
                "route_snapshot" to routeSnapshot,
                "request_key" to requestKey,
                "token" to token,
                "network" to network,
                "wallet_address" to address,
                "amount" to amt
            )
            if (pin.isNotEmpty()) payload["pin"] = pin
            performAction("Submitting $token payout...", payload) {
                binding.etScAddress.setText("")
                binding.etScAmount.setText("")
                loadInfo()
            }
        }
    }

    private fun createPaymentLink() {
        if (kycRequired) { snack("Complete KYC verification first"); return }
        val cur = vaCurrencies.getOrNull(binding.spinnerLinkCurrency.selectedItemPosition) ?: "GHS"
        val amt = binding.etLinkAmount.text?.toString()?.trim()?.toDoubleOrNull() ?: 0.0
        if (amt <= 0) {
            snack("Enter a valid collection amount")
            return
        }
        performAction(
            "Generating payment link...",
            mapOf("action" to "create_payment_link", "currency" to cur, "amount" to amt)
        ) { body ->
            val link = body["payment_link"] as? String ?: ""
            val ref = body["reference"] as? String ?: ""
            binding.tvLinkResult.text = if (link.isNotBlank()) "Payment Link:\n$link\nReference: $ref" else "Reference: $ref"
        }
    }

    private fun checkFxQuote() {
        val from = fxCurrencies.getOrNull(binding.spinnerFxFrom.selectedItemPosition) ?: "NGN"
        val toList = listOf("GHS", "USD", "CNY", "NGN", "ZAR")
        val to = toList.getOrNull(binding.spinnerFxTo.selectedItemPosition) ?: "USD"
        val amt = binding.etFxAmount.text?.toString()?.trim()?.toDoubleOrNull() ?: 100.0
        binding.tvFxResult.text = "Checking live FX quote..."
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().finpay(
                    mapOf("api_key" to prefs.getApiKey(), "action" to "fx_quote", "from" to from, "to" to to, "amount" to amt)
                )
                val body = resp.body()
                if (_binding == null) return@launch
                binding.tvFxResult.text = body?.get("quote_note") as? String ?: extractError(resp, "Quote unavailable")
            } catch (_: Exception) {
                if (_binding != null) binding.tvFxResult.text = "Quote unavailable"
            }
        }
    }

    private fun performAction(
        loadingMsg: String,
        extra: Map<String, Any>,
        onSuccess: (Map<String, Any>) -> Unit
    ) {
        LoadingOverlay.show(requireContext(), loadingMsg)
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val payload = mutableMapOf<String, Any>("api_key" to prefs.getApiKey())
                payload.putAll(extra)
                val resp = RetrofitClient.getService().finpay(payload)
                val body = resp.body()
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                if (resp.isSuccessful && body?.get("status") == "success") {
                    requestKey = body["request_key"] as? String ?: requestKey
                    snack(body["message"] as? String ?: "Completed successfully")
                    onSuccess(body)
                } else {
                    snack(extractError(resp, "Request failed"))
                }
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                snack("Network error. Please retry.")
            }
        }
    }

    private fun renderHistory(ledger: List<Map<String, Any>>, requests: List<Map<String, Any>>) {
        val box = binding.llHistory
        box.removeAllViews()
        if (ledger.isEmpty() && requests.isEmpty()) {
            box.addView(TextView(requireContext()).apply {
                text = "No FinPay multi-currency activity yet."
                textSize = 13f
                tag = "brand:text=on_surface"
            })
            return
        }
        requests.forEach { row ->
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
        ledger.forEach { row ->
            val card = LinearLayout(requireContext()).apply {
                orientation = LinearLayout.VERTICAL
                setPadding(16, 12, 16, 12)
                tag = "brand:bg=surface"
                val lp = LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT)
                lp.bottomMargin = 8
                layoutParams = lp
            }
            val ref = row["reference"] as? String ?: ""
            val cur = row["currency"] as? String ?: ""
            val amt = (row["amount"] as? Number)?.toDouble() ?: 0.0
            val dir = row["direction"] as? String ?: ""
            val note = row["narration"] as? String ?: ""
            val created = row["created_at"] as? String ?: ""
            card.addView(TextView(requireContext()).apply {
                text = "$dir $cur ${String.format("%.2f", amt)} · $ref"
                textSize = 13f
                setTypeface(typeface, android.graphics.Typeface.BOLD)
                tag = "brand:text=on_surface"
            })
            card.addView(TextView(requireContext()).apply {
                text = "$note\n$created"
                textSize = 12f
                tag = "brand:text=on_surface"
            })
            box.addView(card)
        }
    }

    private fun confirmWithPin(title: String, onPin: (String) -> Unit) {
        if (!pinRequired) { onPin(""); return }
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
