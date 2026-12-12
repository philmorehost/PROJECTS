package com.datagifting.app.ui.services

import android.os.Bundle
import android.text.InputFilter
import android.text.InputType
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
import com.datagifting.app.databinding.FragmentTuitionBinding
import com.datagifting.app.util.BrandTheme
import com.datagifting.app.util.LoadingOverlay
import com.datagifting.app.util.PreferenceManager
import com.datagifting.app.util.safeNavigate
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import com.google.android.material.snackbar.Snackbar
import kotlinx.coroutines.launch

class TuitionFragment : Fragment(R.layout.fragment_tuition) {

    private var _binding: FragmentTuitionBinding? = null
    private val binding get() = _binding!!

    private var routeSnapshot: String = ""
    private var requestKey: String = ""
    private var kycRequired: Boolean = false
    private var pinRequired: Boolean = true
    private var universities: List<String> = listOf(
        "University of Toronto (Canada)",
        "University of Manchester (UK)",
        "Arizona State University (USA)",
        "Other Institution (Type Name Below)"
    )
    private var feeTypes: List<String> = listOf(
        "Tuition Fee",
        "Accommodation / Housing",
        "Application / Acceptance Deposit",
        "Health Insurance / Student Levy"
    )
    private var settlementCurrencies: List<String> = listOf("USD", "NGN", "GHS", "USDC")
    private var balances: Map<String, Double> = emptyMap()

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        _binding = FragmentTuitionBinding.bind(view)

        binding.btnBack.setOnClickListener { findNavController().popBackStack() }
        binding.btnGoKyc.setOnClickListener { findNavController().safeNavigate(R.id.nav_kyc) }
        binding.btnSubmit.setOnClickListener { validateAndConfirm() }

        binding.spinnerUniversity.onItemSelectedListener = object : AdapterView.OnItemSelectedListener {
            override fun onItemSelected(parent: AdapterView<*>?, v: View?, pos: Int, id: Long) {
                val chosen = universities.getOrNull(pos) ?: ""
                val isCustom = chosen.startsWith("Other Institution")
                binding.tilUniversity.visibility = if (isCustom) View.VISIBLE else View.GONE
                if (!isCustom) binding.etUniversity.setText(chosen)
                else if (binding.etUniversity.text?.toString()?.startsWith("Other Institution") == true) {
                    binding.etUniversity.setText("")
                }
            }
            override fun onNothingSelected(parent: AdapterView<*>?) {}
        }

        loadInfo()
    }

    private fun loadInfo() {
        LoadingOverlay.show(requireContext(), "Loading tuition payment desk...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().tuition(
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
                binding.tvProviderInfo.text = subNote.ifBlank { "Pay university tuition & accommodation directly in USD, GBP, CAD or EUR." }

                @Suppress("UNCHECKED_CAST")
                val rawBal = body["balances"] as? Map<String, Any> ?: emptyMap()
                balances = rawBal.mapValues { (_, v) -> (v as? Number)?.toDouble() ?: 0.0 }
                renderBalances()

                @Suppress("UNCHECKED_CAST")
                val uniRaw = body["universities"] as? List<Map<String, Any>> ?: emptyList()
                val uniNames = mutableListOf<String>()
                uniRaw.forEach { u ->
                    val name = u["name"] as? String ?: ""
                    val country = u["country"] as? String ?: ""
                    if (name.isNotBlank()) uniNames.add(if (country.isNotBlank()) "$name ($country)" else name)
                }
                uniNames.add("Other Institution (Type Name Below)")
                universities = uniNames
                binding.spinnerUniversity.adapter = ArrayAdapter(
                    requireContext(),
                    android.R.layout.simple_spinner_dropdown_item,
                    universities
                )

                @Suppress("UNCHECKED_CAST")
                val ftRaw = body["fee_types"] as? List<String>
                if (!ftRaw.isNullOrEmpty()) feeTypes = ftRaw
                binding.spinnerFeeType.adapter = ArrayAdapter(
                    requireContext(),
                    android.R.layout.simple_spinner_dropdown_item,
                    feeTypes
                )

                @Suppress("UNCHECKED_CAST")
                val scRaw = body["settlement_currencies"] as? List<String>
                if (!scRaw.isNullOrEmpty()) settlementCurrencies = scRaw
                binding.spinnerSettlementCurrency.adapter = ArrayAdapter(
                    requireContext(),
                    android.R.layout.simple_spinner_dropdown_item,
                    settlementCurrencies
                )

                @Suppress("UNCHECKED_CAST")
                val history = body["requests"] as? List<Map<String, Any>> ?: emptyList()
                renderHistory(history)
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
        listOf("NGN", "USD", "GHS", "USDC").forEach { cur ->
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

    private fun validateAndConfirm() {
        if (kycRequired) {
            snack("Complete KYC verification first")
            return
        }
        val chosen = universities.getOrNull(binding.spinnerUniversity.selectedItemPosition) ?: ""
        val uni = if (chosen.startsWith("Other Institution")) {
            binding.etUniversity.text?.toString()?.trim() ?: ""
        } else {
            binding.etUniversity.text?.toString()?.trim()?.ifBlank { chosen } ?: chosen
        }
        val feeType = feeTypes.getOrNull(binding.spinnerFeeType.selectedItemPosition) ?: "Tuition Fee"
        val settleCur = settlementCurrencies.getOrNull(binding.spinnerSettlementCurrency.selectedItemPosition) ?: "USD"
        val studentName = binding.etStudentName.text?.toString()?.trim() ?: ""
        val studentId = binding.etStudentId.text?.toString()?.trim() ?: ""
        val amt = binding.etAmountUsd.text?.toString()?.trim()?.toDoubleOrNull() ?: 0.0

        if (uni.isEmpty() || studentName.isEmpty() || studentId.isEmpty() || amt < 1.0) {
            snack("Enter institution, student name, student ID, and amount ($1+ USD)")
            return
        }

        if (pinRequired) {
            promptPin("Confirm Tuition Request") { pin ->
                submitTuition(uni, feeType, settleCur, studentName, studentId, amt, pin)
            }
        } else {
            submitTuition(uni, feeType, settleCur, studentName, studentId, amt, "")
        }
    }

    private fun submitTuition(
        uni: String,
        feeType: String,
        settleCur: String,
        studentName: String,
        studentId: String,
        amt: Double,
        pin: String
    ) {
        LoadingOverlay.show(requireContext(), "Submitting tuition request...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val payload = mutableMapOf<String, Any>(
                    "api_key" to prefs.getApiKey(),
                    "action" to "submit",
                    "route_snapshot" to routeSnapshot,
                    "request_key" to requestKey,
                    "university" to uni,
                    "fee_type" to feeType,
                    "settlement_currency" to settleCur,
                    "student_name" to studentName,
                    "student_id" to studentId,
                    "amount_usd" to amt
                )
                if (pin.isNotEmpty()) payload["pin"] = pin
                val resp = RetrofitClient.getService().tuition(payload)
                val body = resp.body()
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                if (resp.isSuccessful && body?.get("status") == "success") {
                    val msg = body["message"] as? String ?: "Tuition request received"
                    requestKey = body["request_key"] as? String ?: requestKey
                    @Suppress("UNCHECKED_CAST")
                    val history = body["requests"] as? List<Map<String, Any>> ?: emptyList()
                    renderHistory(history)
                    binding.etStudentName.setText("")
                    binding.etStudentId.setText("")
                    binding.etAmountUsd.setText("")
                    snack(msg)
                } else {
                    val code = body?.get("code") as? String ?: ""
                    val msg = extractError(resp, "Tuition submission failed")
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
                text = "No tuition requests yet."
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
