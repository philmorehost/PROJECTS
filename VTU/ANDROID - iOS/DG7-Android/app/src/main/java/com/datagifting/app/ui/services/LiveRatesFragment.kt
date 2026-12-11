package com.datagifting.app.ui.services

import android.os.Bundle
import android.view.View
import android.widget.ArrayAdapter
import androidx.fragment.app.Fragment
import androidx.lifecycle.lifecycleScope
import com.datagifting.app.R
import com.datagifting.app.api.RetrofitClient
import com.datagifting.app.databinding.FragmentLiveRatesBinding
import com.datagifting.app.util.LoadingOverlay
import com.datagifting.app.util.PreferenceManager
import com.google.android.material.snackbar.Snackbar
import kotlinx.coroutines.launch

class LiveRatesFragment : Fragment(R.layout.fragment_live_rates) {

    private var _binding: FragmentLiveRatesBinding? = null
    private val binding get() = _binding!!

    private var currencies = listOf("USD", "NGN", "GBP", "EUR", "GHS", "ZAR", "CAD", "KES", "AED")

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        _binding = FragmentLiveRatesBinding.bind(view)

        binding.btnBack.setOnClickListener { requireActivity().onBackPressedDispatcher.onBackPressed() }
        bindSpinners()

        binding.btnSwap.setOnClickListener {
            val fromPos = binding.spinnerFrom.selectedItemPosition
            val toPos = binding.spinnerTo.selectedItemPosition
            binding.spinnerFrom.setSelection(toPos)
            binding.spinnerTo.setSelection(fromPos)
        }

        binding.btnConvert.setOnClickListener { fetchQuote() }
        loadCurrencies()
    }

    private fun bindSpinners() {
        val adapter = ArrayAdapter(requireContext(), android.R.layout.simple_spinner_dropdown_item, currencies)
        binding.spinnerFrom.adapter = adapter
        binding.spinnerTo.adapter = adapter
        val usdIdx = currencies.indexOf("USD").coerceAtLeast(0)
        val ngnIdx = currencies.indexOf("NGN").coerceAtLeast(0)
        binding.spinnerFrom.setSelection(usdIdx)
        binding.spinnerTo.setSelection(ngnIdx)
    }

    private fun loadCurrencies() {
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().liveRates(mapOf("api_key" to prefs.getApiKey()))
                val body = resp.body()
                if (_binding == null || !resp.isSuccessful || body?.get("status") != "success") return@launch
                @Suppress("UNCHECKED_CAST")
                val list = (body["currencies"] as? List<String>)?.filter { it.isNotBlank() }
                if (!list.isNullOrEmpty()) {
                    currencies = list
                    bindSpinners()
                }
            } catch (_: Exception) {
            }
        }
    }

    private fun fetchQuote() {
        val amountStr = binding.etAmount.text?.toString()?.trim() ?: ""
        val amount = amountStr.toDoubleOrNull()
        if (amount == null || amount <= 0.0) {
            snack("Enter a valid amount greater than zero")
            return
        }
        val from = currencies.getOrNull(binding.spinnerFrom.selectedItemPosition) ?: "USD"
        val to = currencies.getOrNull(binding.spinnerTo.selectedItemPosition) ?: "NGN"

        LoadingOverlay.show(requireContext(), "Fetching live rate...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().liveRates(
                    mapOf(
                        "api_key" to prefs.getApiKey(),
                        "action" to "quote",
                        "from" to from,
                        "to" to to,
                        "amount" to amountStr
                    )
                )
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                val body = resp.body()
                if (resp.isSuccessful && body?.get("status") == "success") {
                    val rate = (body["rate"] as? Number)?.toDouble() ?: 0.0
                    val result = (body["result"] as? Number)?.toDouble() ?: 0.0
                    val asOf = body["as_of"] as? String ?: ""
                    binding.cardQuote.visibility = View.VISIBLE
                    binding.tvQuoteResult.text = String.format("%.2f %s", result, to)
                    binding.tvQuoteRate.text = String.format("1 %s = %.4f %s (as of %s)", from, rate, to, asOf)
                    binding.tvQuoteDisclaimer.text = "Indicative conversion quote only. No wallet funds are moved."
                } else {
                    snack(body?.get("message") as? String ?: "Live rate unavailable right now")
                }
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                snack("Network error while fetching live rate")
            }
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
