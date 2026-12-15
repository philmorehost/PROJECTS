package com.datagifting.app.ui.profile

import android.os.Bundle
import android.text.InputFilter
import android.text.InputType
import android.view.View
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
import com.datagifting.app.databinding.FragmentAccountSettingsBinding
import com.datagifting.app.util.BrandTheme
import com.datagifting.app.util.Constants
import com.datagifting.app.util.LoadingOverlay
import com.datagifting.app.util.PreferenceManager
import com.datagifting.app.util.safeNavigate
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import com.google.android.material.snackbar.Snackbar
import kotlinx.coroutines.launch

class AccountSettingsFragment : Fragment(R.layout.fragment_account_settings) {

    private var _binding: FragmentAccountSettingsBinding? = null
    private val binding get() = _binding!!

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        _binding = FragmentAccountSettingsBinding.bind(view)

        binding.btnBack.setOnClickListener { requireActivity().onBackPressedDispatcher.onBackPressed() }
        binding.btnSaveProfile.setOnClickListener { saveProfile() }
        binding.btnSetPin.setOnClickListener { findNavController().safeNavigate(R.id.nav_set_pin) }
        binding.btnKyc.setOnClickListener { findNavController().safeNavigate(R.id.nav_kyc) }
        binding.btnSendChat.setOnClickListener { sendSupportMessage() }
        binding.btnEscalateChat.setOnClickListener { escalateChat() }
        binding.btnDeleteAccount.setOnClickListener { confirmAccountDeletion() }

        loadOverview()
    }

    private fun loadOverview() {
        LoadingOverlay.show(requireContext(), "Loading account settings...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().accountSettings(mapOf("api_key" to prefs.getApiKey()))
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                val body = resp.body()
                if (!resp.isSuccessful || body?.get("status") != "success") {
                    snack(body?.get("message") as? String ?: "Unable to load account settings")
                    return@launch
                }
                @Suppress("UNCHECKED_CAST")
                val data = body["data"] as? Map<String, Any> ?: emptyMap()
                binding.etFirstname.setText(data["firstname"] as? String ?: "")
                binding.etLastname.setText(data["lastname"] as? String ?: "")
                binding.etAddress.setText(data["home_address"] as? String ?: "")

                val uname = data["username"] as? String ?: ""
                val email = data["email"] as? String ?: ""
                val pinSet = data["security_pin_set"] as? Boolean ?: false
                val totp = data["totp_enabled"] as? Boolean ?: false
                binding.tvAccountMeta.text = "@$uname · $email · PIN: ${if (pinSet) "Set" else "Unset"} · 2FA: ${if (totp) "Enabled" else "Off"}"

                val supportEmail = data["support_email"] as? String ?: ""
                val supportWa = data["support_whatsapp"] as? String ?: ""
                binding.tvSupportContact.text = listOfNotNull(
                    supportEmail.takeIf { it.isNotBlank() }?.let { "Email: $it" },
                    supportWa.takeIf { it.isNotBlank() }?.let { "WhatsApp: $it" }
                ).joinToString(" · ")

                val chatEnabled = data["chat_enabled"] as? Boolean ?: false
                binding.cardSupport.visibility = if (chatEnabled) View.VISIBLE else View.GONE
                if (chatEnabled) loadSupportChat()

                val delPending = data["deletion_pending"] as? Boolean ?: false
                if (delPending) {
                    binding.tvDeleteStatus.text = "An account deletion request is currently pending admin review."
                    binding.btnDeleteAccount.isEnabled = false
                }
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                snack("Network error loading account settings")
            }
        }
    }

    private fun saveProfile() {
        val first = binding.etFirstname.text?.toString()?.trim() ?: ""
        val last = binding.etLastname.text?.toString()?.trim() ?: ""
        val addr = binding.etAddress.text?.toString()?.trim() ?: ""
        if (first.isBlank() || last.isBlank()) {
            snack("First name and last name are required")
            return
        }
        LoadingOverlay.show(requireContext(), "Saving profile...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().accountSettings(
                    mapOf(
                        "api_key" to prefs.getApiKey(),
                        "action" to "update_profile",
                        "firstname" to first,
                        "lastname" to last,
                        "home_address" to addr
                    )
                )
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                val body = resp.body()
                if (resp.isSuccessful && body?.get("status") == "success") {
                    prefs.saveString(Constants.KEY_FIRSTNAME, first)
                    prefs.saveString(Constants.KEY_LASTNAME, last)
                    snack(body["message"] as? String ?: "Profile updated")
                } else {
                    snack(body?.get("message") as? String ?: "Failed to update profile")
                }
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                snack("Network error saving profile")
            }
        }
    }

    private fun loadSupportChat() {
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().accountSettings(
                    mapOf("api_key" to prefs.getApiKey(), "action" to "support_open")
                )
                if (_binding == null || !resp.isSuccessful) return@launch
                @Suppress("UNCHECKED_CAST")
                val messages = resp.body()?.get("messages") as? List<Map<String, Any>> ?: emptyList()
                renderMessages(messages)
            } catch (_: Exception) {
            }
        }
    }

    private fun sendSupportMessage() {
        val msg = binding.etChatMessage.text?.toString()?.trim() ?: ""
        if (msg.isBlank()) return
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().accountSettings(
                    mapOf("api_key" to prefs.getApiKey(), "action" to "support_send", "message" to msg)
                )
                if (_binding == null) return@launch
                if (resp.isSuccessful && resp.body()?.get("status") == "success") {
                    binding.etChatMessage.setText("")
                    @Suppress("UNCHECKED_CAST")
                    val messages = resp.body()?.get("messages") as? List<Map<String, Any>> ?: emptyList()
                    renderMessages(messages)
                } else {
                    snack(resp.body()?.get("message") as? String ?: "Could not send message")
                }
            } catch (_: Exception) {
                snack("Network error sending message")
            }
        }
    }

    private fun escalateChat() {
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().accountSettings(
                    mapOf("api_key" to prefs.getApiKey(), "action" to "support_escalate")
                )
                if (_binding == null) return@launch
                if (resp.isSuccessful && resp.body()?.get("status") == "success") {
                    @Suppress("UNCHECKED_CAST")
                    val messages = resp.body()?.get("messages") as? List<Map<String, Any>> ?: emptyList()
                    renderMessages(messages)
                    snack("Support team notified")
                }
            } catch (_: Exception) {
                snack("Could not escalate chat")
            }
        }
    }

    private fun renderMessages(messages: List<Map<String, Any>>) {
        val box = binding.llChatMessages
        box.removeAllViews()
        if (messages.isEmpty()) {
            box.addView(TextView(requireContext()).apply {
                text = "Start a conversation with support."
                textSize = 13f
            })
            return
        }
        messages.takeLast(12).forEach { m ->
            val sender = m["sender_name"] as? String ?: m["sender_type"] as? String ?: "Support"
            val textBody = m["body"] as? String ?: ""
            box.addView(TextView(requireContext()).apply {
                text = "$sender: $textBody"
                textSize = 13f
                setPadding(6, 6, 6, 6)
                tag = "brand:text=on_surface"
            })
        }
    }

    private fun confirmAccountDeletion() {
        val box = LinearLayout(requireContext()).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(48, 16, 48, 8)
        }
        val reasonEt = EditText(requireContext()).apply {
            hint = "Optional reason for closing account"
        }
        val pinEt = EditText(requireContext()).apply {
            inputType = InputType.TYPE_CLASS_NUMBER or InputType.TYPE_NUMBER_VARIATION_PASSWORD
            filters = arrayOf(InputFilter.LengthFilter(4))
            hint = "4-digit Transaction PIN"
        }
        box.addView(reasonEt)
        box.addView(pinEt)

        val dlg = MaterialAlertDialogBuilder(requireContext())
            .setTitle("Request Account Deletion")
            .setMessage("Your account closure request will be reviewed by an administrator.")
            .setView(box)
            .setPositiveButton("Submit Request") { _, _ ->
                val pin = pinEt.text?.toString()?.trim() ?: ""
                if (pin.length != 4) {
                    snack("Enter your 4-digit Transaction PIN")
                    return@setPositiveButton
                }
                TransactionPin.current = pin
                submitDeletion(reasonEt.text?.toString()?.trim() ?: "", pin)
            }
            .setNegativeButton("Cancel", null)
            .show()
        dlg.window?.decorView?.let { BrandTheme.applyView(it) }
    }

    private fun submitDeletion(reason: String, pin: String) {
        LoadingOverlay.show(requireContext(), "Submitting deletion request...")
        lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val resp = RetrofitClient.getService().accountSettings(
                    mapOf(
                        "api_key" to prefs.getApiKey(),
                        "action" to "delete_request",
                        "reason" to reason,
                        "pin" to pin
                    )
                )
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                val body = resp.body()
                if (resp.isSuccessful && body?.get("status") == "success") {
                    binding.tvDeleteStatus.text = body["message"] as? String ?: "Deletion request submitted."
                    binding.btnDeleteAccount.isEnabled = false
                    snack(binding.tvDeleteStatus.text.toString())
                } else {
                    snack(body?.get("message") as? String ?: "Could not submit deletion request")
                }
            } catch (_: Exception) {
                if (_binding == null) return@launch
                LoadingOverlay.dismiss()
                snack("Network error submitting deletion request")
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
