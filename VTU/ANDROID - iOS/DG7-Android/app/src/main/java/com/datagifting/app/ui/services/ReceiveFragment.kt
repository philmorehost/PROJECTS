package com.datagifting.app.ui.services

import android.content.Intent
import android.os.Bundle
import android.util.Patterns
import android.view.View
import androidx.fragment.app.Fragment
import androidx.lifecycle.lifecycleScope
import com.datagifting.app.R
import com.datagifting.app.api.RetrofitClient
import com.datagifting.app.databinding.FragmentReceiveBinding
import com.datagifting.app.util.LoadingOverlay
import com.datagifting.app.util.PreferenceManager
import com.datagifting.app.util.copyToClipboard
import com.google.android.material.snackbar.Snackbar
import kotlinx.coroutines.launch

class ReceiveFragment : Fragment(R.layout.fragment_receive) {

    private var _binding: FragmentReceiveBinding? = null
    private val binding get() = _binding!!

    private var lastLink: String = ""

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        _binding = FragmentReceiveBinding.bind(view)

        binding.btnBack.setOnClickListener { requireActivity().onBackPressedDispatcher.onBackPressed() }
        binding.btnCreateLink.setOnClickListener { createLink() }
        binding.btnCopyLink.setOnClickListener {
            if (lastLink.isNotBlank()) requireContext().copyToClipboard("Payment Link", lastLink)
        }
        binding.btnShareLink.setOnClickListener {
            if (lastLink.isNotBlank()) {
                val share = Intent(Intent.ACTION_SEND).apply {
                    type = "text/plain"
                    putExtra(Intent.EXTRA_TEXT, "Please pay using this secure link: $lastLink")
                }
                startActivity(Intent.createChooser(share, "Share Payment Link"))
            }
        }
    }

    private fun createLink() {
        val amountStr = binding.etAmount.text?.toString()?.trim() ?: ""
        val email = binding.etPayerEmail.text?.toString()?.trim() ?: ""
        val amount = amountStr.toDoubleOrNull()
        if (amount == null || amount < 1.0) {
            snack("Enter an amount of at least NGN 1")
            return
        }
        if (!Patterns.EMAIL_ADDRESS.matcher(email).matches()) {
            snack("Enter a valid payer email address")
            return
        }

        LoadingOverlay.show(requireContext(), "Creating payment link...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().receiveInvoice(
                    mapOf(
                        "api_key" to prefs.getApiKey(),
                        "action" to "create",
                        "amount" to amountStr,
                        "payer_email" to email
                    )
                )
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                val body = resp.body()
                if (resp.isSuccessful && body?.get("status") == "success") {
                    val ref = body["reference"] as? String ?: ""
                    lastLink = body["payment_link"] as? String ?: ""
                    binding.cardResult.visibility = View.VISIBLE
                    binding.tvRef.text = "Reference: $ref · NGN ${body["amount"] ?: amountStr}"
                    binding.tvLink.text = lastLink
                    snack(body["message"] as? String ?: "Payment link created")
                } else {
                    snack(body?.get("message") as? String ?: "Could not create payment link")
                }
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                snack("Network error while creating payment link")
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
