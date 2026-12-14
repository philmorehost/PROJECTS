package com.datagifting.app.ui.services

import android.os.Bundle
import android.text.Editable
import android.text.InputFilter
import android.text.InputType
import android.text.TextWatcher
import android.view.View
import android.widget.AdapterView
import android.widget.ArrayAdapter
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
import com.datagifting.app.databinding.FragmentGlobalAirtimeBinding
import com.datagifting.app.util.BrandTheme
import com.datagifting.app.util.LoadingOverlay
import com.datagifting.app.util.PreferenceManager
import com.datagifting.app.util.safeNavigate
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import com.google.android.material.snackbar.Snackbar
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import java.util.Locale

class GlobalAirtimeFragment : Fragment(R.layout.fragment_global_airtime) {

    private var _binding: FragmentGlobalAirtimeBinding? = null
    private val binding get() = _binding!!

    private var routeSnapshot: String = ""
    private var requestKey: String = ""
    private var kycRequired: Boolean = false
    private var pinRequired: Boolean = true

    private var allCountries: List<Map<String, Any>> = emptyList()
    private var filteredCountries: List<Map<String, Any>> = emptyList()
    private var operators: List<Map<String, Any>> = emptyList()
    private var packages: List<Map<String, Any>> = emptyList()
    private var quoteJob: Job? = null
    private var lastPrefixFilled: String = ""

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        _binding = FragmentGlobalAirtimeBinding.bind(view)

        binding.btnBack.setOnClickListener { requireActivity().onBackPressedDispatcher.onBackPressed() }
        binding.btnGoKyc.setOnClickListener { findNavController().safeNavigate(R.id.nav_kyc) }
        binding.btnSubmit.setOnClickListener { validateAndConfirm() }

        binding.etCountrySearch.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
            override fun afterTextChanged(s: Editable?) {
                filterCountries(s?.toString() ?: "")
            }
        })

        binding.etSendAmount.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {}
            override fun afterTextChanged(s: Editable?) {
                scheduleRangeQuote()
            }
        })

        loadInfo()
    }

    private fun asDouble(v: Any?, default: Double = 0.0): Double = when (v) {
        is Number -> v.toDouble()
        is String -> v.toDoubleOrNull() ?: default
        else -> default
    }

    private fun loadInfo() {
        LoadingOverlay.show(requireContext(), "Loading Global Airtime...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().globalAirtime(
                    mapOf("api_key" to prefs.getApiKey(), "action" to "info")
                )
                val body = resp.body()
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()

                if (!resp.isSuccessful || body?.get("status") != "success") {
                    val msg = body?.get("message") as? String ?: "Global Airtime is unavailable right now."
                    binding.tvCoverageInfo.text = msg
                    binding.btnSubmit.isEnabled = false
                    return@launch
                }

                routeSnapshot = body["route_snapshot"] as? String ?: ""
                requestKey = body["request_key"] as? String ?: ""
                kycRequired = body["kyc_required"] as? Boolean ?: false
                pinRequired = body["pin_required"] as? Boolean ?: true

                val coverage = body["coverage"] as? String ?: "170+ Countries"
                val discountLabel = body["discount_label"] as? String ?: ""
                binding.tvCoverageInfo.text = coverage
                binding.tvDiscountBadge.text = discountLabel
                binding.cardKycNotice.visibility = if (kycRequired) View.VISIBLE else View.GONE
                binding.btnSubmit.isEnabled = !kycRequired

                @Suppress("UNCHECKED_CAST")
                allCountries = body["countries"] as? List<Map<String, Any>> ?: emptyList()
                filterCountries(binding.etCountrySearch.text?.toString() ?: "")

                if (allCountries.isEmpty()) {
                    val err = body["countries_error"] as? String ?: ""
                    if (err.isNotEmpty()) binding.tvCoverageInfo.text = err
                }

                @Suppress("UNCHECKED_CAST")
                val history = body["requests"] as? List<Map<String, Any>> ?: emptyList()
                renderHistory(history)
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                binding.tvCoverageInfo.text = "Unable to connect. Please try again."
                binding.btnSubmit.isEnabled = false
            }
        }
    }

    private fun filterCountries(query: String) {
        val q = query.trim().lowercase(Locale.US).replace("+", "")
        filteredCountries = if (q.isEmpty()) {
            allCountries
        } else {
            allCountries.filter { c ->
                val name = (c["name"] as? String ?: "").lowercase(Locale.US)
                val code = (c["code"] as? String ?: "").lowercase(Locale.US)
                val prefix = (c["prefix"] as? String ?: "").lowercase(Locale.US)
                name.contains(q) || code.contains(q) || prefix.contains(q)
            }
        }
        val labels = filteredCountries.map { c ->
            val emoji = c["emoji"] as? String ?: ""
            val name = c["name"] as? String ?: ""
            val prefix = c["prefix"] as? String ?: ""
            val pfx = if (prefix.isNotEmpty()) " (+$prefix)" else ""
            "$emoji $name$pfx".trim()
        }
        binding.spinnerCountry.adapter = ArrayAdapter(
            requireContext(),
            android.R.layout.simple_spinner_dropdown_item,
            if (labels.isEmpty()) listOf("No matching countries") else labels
        )
        binding.spinnerCountry.onItemSelectedListener = object : AdapterView.OnItemSelectedListener {
            override fun onItemSelected(parent: AdapterView<*>?, v: View?, pos: Int, id: Long) {
                val c = filteredCountries.getOrNull(pos) ?: return
                val code = c["code"] as? String ?: return
                val prefix = c["prefix"] as? String ?: ""
                val currentPhone = binding.etPhone.text?.toString()?.trim() ?: ""
                if (prefix.isNotEmpty() && (currentPhone.isEmpty() || currentPhone == lastPrefixFilled)) {
                    binding.etPhone.setText(prefix)
                    lastPrefixFilled = prefix
                }
                loadOperators(code)
            }
            override fun onNothingSelected(parent: AdapterView<*>?) {}
        }
    }

    private fun loadOperators(countryCode: String) {
        operators = emptyList()
        packages = emptyList()
        binding.cardQuote.visibility = View.GONE
        binding.llRangeAmount.visibility = View.GONE
        binding.spinnerOperator.adapter = ArrayAdapter(
            requireContext(),
            android.R.layout.simple_spinner_dropdown_item,
            listOf("Loading networks...")
        )
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().globalAirtime(
                    mapOf("api_key" to prefs.getApiKey(), "action" to "operators", "country" to countryCode)
                )
                val body = resp.body()
                if (_binding == null) return@launch
                if (!resp.isSuccessful || body?.get("status") != "success") {
                    val msg = body?.get("message") as? String ?: "No operators found"
                    binding.spinnerOperator.adapter = ArrayAdapter(
                        requireContext(),
                        android.R.layout.simple_spinner_dropdown_item,
                        listOf(msg)
                    )
                    return@launch
                }
                @Suppress("UNCHECKED_CAST")
                operators = body["operators"] as? List<Map<String, Any>> ?: emptyList()
                val labels = operators.map { it["name"] as? String ?: "Operator" }
                binding.spinnerOperator.adapter = ArrayAdapter(
                    requireContext(),
                    android.R.layout.simple_spinner_dropdown_item,
                    if (labels.isEmpty()) listOf("No operators available") else labels
                )
                binding.spinnerOperator.onItemSelectedListener = object : AdapterView.OnItemSelectedListener {
                    override fun onItemSelected(parent: AdapterView<*>?, v: View?, pos: Int, id: Long) {
                        val op = operators.getOrNull(pos) ?: return
                        val opId = op["id"] as? String ?: return
                        loadProducts(countryCode, opId)
                    }
                    override fun onNothingSelected(parent: AdapterView<*>?) {}
                }
            } catch (_: Exception) {
                if (_binding == null) return@launch
                snack("Failed to load operators")
            }
        }
    }

    private fun loadProducts(countryCode: String, operatorKey: String) {
        packages = emptyList()
        binding.cardQuote.visibility = View.GONE
        binding.llRangeAmount.visibility = View.GONE
        binding.spinnerPackage.adapter = ArrayAdapter(
            requireContext(),
            android.R.layout.simple_spinner_dropdown_item,
            listOf("Loading packages...")
        )
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().globalAirtime(
                    mapOf(
                        "api_key" to prefs.getApiKey(),
                        "action" to "products",
                        "country" to countryCode,
                        "operator" to operatorKey
                    )
                )
                val body = resp.body()
                if (_binding == null) return@launch
                if (!resp.isSuccessful || body?.get("status") != "success") {
                    val msg = body?.get("message") as? String ?: "No packages available"
                    binding.spinnerPackage.adapter = ArrayAdapter(
                        requireContext(),
                        android.R.layout.simple_spinner_dropdown_item,
                        listOf(msg)
                    )
                    return@launch
                }
                @Suppress("UNCHECKED_CAST")
                packages = body["packages"] as? List<Map<String, Any>> ?: emptyList()
                val labels = packages.map { p ->
                    val name = p["name"] as? String ?: "Package"
                    val type = p["type"] as? String ?: "fixed"
                    if (type == "range") name else {
                        @Suppress("UNCHECKED_CAST")
                        val q = p["quote"] as? Map<String, Any> ?: emptyMap()
                        val ngn = asDouble(q["user_ngn"])
                        "$name · ₦${String.format(Locale.US, "%,.2f", ngn)}"
                    }
                }
                binding.spinnerPackage.adapter = ArrayAdapter(
                    requireContext(),
                    android.R.layout.simple_spinner_dropdown_item,
                    labels
                )
                binding.spinnerPackage.onItemSelectedListener = object : AdapterView.OnItemSelectedListener {
                    override fun onItemSelected(parent: AdapterView<*>?, v: View?, pos: Int, id: Long) {
                        val pkg = packages.getOrNull(pos) ?: return
                        onPackageSelected(pkg)
                    }
                    override fun onNothingSelected(parent: AdapterView<*>?) {}
                }
            } catch (_: Exception) {
                if (_binding == null) return@launch
                snack("Failed to load packages")
            }
        }
    }

    private fun onPackageSelected(pkg: Map<String, Any>) {
        val type = pkg["type"] as? String ?: "fixed"
        if (type == "range") {
            val minS = asDouble(pkg["min_send"], 1.0)
            val maxS = asDouble(pkg["max_send"], 500.0)
            val cur = pkg["send_currency"] as? String ?: "USD"
            binding.llRangeAmount.visibility = View.VISIBLE
            binding.tvRangeHint.text = "Allowed range: $minS – $maxS $cur"
            if (binding.etSendAmount.text.isNullOrBlank()) {
                binding.etSendAmount.setText(minS.toString())
            }
            scheduleRangeQuote()
        } else {
            binding.llRangeAmount.visibility = View.GONE
            @Suppress("UNCHECKED_CAST")
            val q = pkg["quote"] as? Map<String, Any> ?: emptyMap()
            renderQuote(q)
        }
    }

    private fun scheduleRangeQuote() {
        val pkg = packages.getOrNull(binding.spinnerPackage.selectedItemPosition) ?: return
        if ((pkg["type"] as? String) != "range") return
        val amt = binding.etSendAmount.text?.toString()?.toDoubleOrNull() ?: 0.0
        if (amt <= 0) {
            binding.cardQuote.visibility = View.GONE
            return
        }
        val unitRate = asDouble(pkg["unit_ngn_rate"], 1.0)
        val faceNgn = amt * unitRate
        val comm = pkg["live_commission_pct"]?.toString() ?: ""

        quoteJob?.cancel()
        quoteJob = lifecycleScope.launch {
            delay(200)
            try {
                val prefs = PreferenceManager(requireContext())
                val payload = mutableMapOf<String, Any>(
                    "api_key" to prefs.getApiKey(),
                    "action" to "quote",
                    "face_ngn" to faceNgn
                )
                if (comm.isNotEmpty() && comm != "null") payload["live_commission"] = comm
                val resp = RetrofitClient.getService().globalAirtime(payload)
                val body = resp.body()
                if (_binding == null) return@launch
                if (resp.isSuccessful && body?.get("status") == "success") {
                    @Suppress("UNCHECKED_CAST")
                    val q = body["quote"] as? Map<String, Any> ?: emptyMap()
                    renderQuote(q)
                }
            } catch (_: Exception) {}
        }
    }

    private fun renderQuote(q: Map<String, Any>) {
        val pay = asDouble(q["user_ngn"])
        val face = asDouble(q["face_ngn"])
        val disc = asDouble(q["user_discount_pct"])
        val tier = (q["user_tier"] as? String ?: "personal").replaceFirstChar { it.uppercase() }
        binding.cardQuote.visibility = View.VISIBLE
        binding.tvQuotePay.text = "₦${String.format(Locale.US, "%,.2f", pay)}"
        binding.tvQuoteFace.text = "Standard Value: ₦${String.format(Locale.US, "%,.2f", face)}"
        binding.tvQuoteNote.text = if (disc > 0) {
            "Includes ${String.format(Locale.US, "%.2f", disc)}% $tier discount"
        } else {
            "$tier tier rate"
        }
    }

    private fun validateAndConfirm() {
        if (kycRequired) {
            snack("Complete KYC verification first")
            return
        }
        val country = filteredCountries.getOrNull(binding.spinnerCountry.selectedItemPosition)
        val operator = operators.getOrNull(binding.spinnerOperator.selectedItemPosition)
        val pkg = packages.getOrNull(binding.spinnerPackage.selectedItemPosition)
        if (country == null || operator == null || pkg == null) {
            snack("Select country, network operator, and package")
            return
        }

        val phoneDigits = (binding.etPhone.text?.toString() ?: "").replace(Regex("[^0-9]"), "")
        if (phoneDigits.length !in 7..16) {
            snack("Enter a valid international phone number (7–16 digits with country code)")
            return
        }

        var sendAmount = asDouble(pkg["face_send"])
        if ((pkg["type"] as? String) == "range") {
            val minS = asDouble(pkg["min_send"], 1.0)
            val maxS = asDouble(pkg["max_send"], 500.0)
            sendAmount = binding.etSendAmount.text?.toString()?.toDoubleOrNull() ?: 0.0
            if (sendAmount < minS || sendAmount > maxS) {
                snack("Send amount must be between $minS and $maxS")
                return
            }
        }

        if (pinRequired) {
            promptPin("Confirm Global Airtime") { pin ->
                submitPurchase(country, operator, pkg, sendAmount, phoneDigits, pin)
            }
        } else {
            submitPurchase(country, operator, pkg, sendAmount, phoneDigits, "")
        }
    }

    private fun submitPurchase(
        country: Map<String, Any>,
        operator: Map<String, Any>,
        pkg: Map<String, Any>,
        sendAmount: Double,
        phone: String,
        pin: String
    ) {
        LoadingOverlay.show(requireContext(), "Processing Global Airtime...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val payload = mutableMapOf<String, Any>(
                    "api_key" to prefs.getApiKey(),
                    "action" to "purchase",
                    "request_key" to requestKey,
                    "route_snapshot" to routeSnapshot,
                    "country" to (country["code"] as? String ?: ""),
                    "country_name" to (country["name"] as? String ?: ""),
                    "operator" to (operator["id"] as? String ?: ""),
                    "operator_name" to (operator["name"] as? String ?: ""),
                    "variation_code" to (pkg["variation_code"] as? String ?: ""),
                    "send_amount" to sendAmount,
                    "phone" to phone
                )
                if (pin.isNotEmpty()) payload["pin"] = pin

                val resp = RetrofitClient.getService().globalAirtime(payload)
                val body = resp.body()
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()

                val nextKey = body?.get("request_key") as? String
                if (!nextKey.isNullOrEmpty()) requestKey = nextKey

                @Suppress("UNCHECKED_CAST")
                val history = body?.get("requests") as? List<Map<String, Any>>
                if (history != null) renderHistory(history)

                if (resp.isSuccessful && body?.get("status") == "success") {
                    snack(body["message"] as? String ?: "Global Airtime delivered!")
                } else {
                    snack(body?.get("message") as? String ?: "Global Airtime failed.")
                }
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                snack("Network error. Retry safely.")
            }
        }
    }

    private fun renderHistory(rows: List<Map<String, Any>>) {
        val box = binding.llHistory
        box.removeAllViews()
        if (rows.isEmpty()) {
            box.addView(TextView(requireContext()).apply {
                text = "No Global Airtime orders yet."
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

    private fun snack(msg: String) {
        view?.let { Snackbar.make(it, msg, Snackbar.LENGTH_LONG).show() }
    }

    override fun onDestroyView() {
        quoteJob?.cancel()
        super.onDestroyView()
        _binding = null
    }
}
