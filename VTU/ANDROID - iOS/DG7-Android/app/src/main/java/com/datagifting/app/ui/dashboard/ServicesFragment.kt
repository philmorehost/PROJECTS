package com.datagifting.app.ui.dashboard

import android.graphics.Color
import android.os.Bundle
import android.view.View
import android.view.ViewGroup
import android.widget.*
import androidx.fragment.app.Fragment
import androidx.lifecycle.lifecycleScope
import com.datagifting.app.api.RetrofitClient
import com.datagifting.app.util.PreferenceManager
import kotlinx.coroutines.launch

/** Tenant-controlled service groups, including new services without app hard-coded URLs. */
class ServicesFragment: Fragment() {
    private lateinit var list: LinearLayout
    override fun onCreateView(inflater: android.view.LayoutInflater, container: ViewGroup?, state: Bundle?): View {
        val scroll=ScrollView(requireContext())
        list=LinearLayout(requireContext()).apply { orientation=LinearLayout.VERTICAL; setPadding(24,24,24,24) }
        scroll.addView(list); return scroll
    }
    override fun onViewCreated(view: View, state: Bundle?) { load() }
    private fun load() {
        list.removeAllViews(); list.addView(TextView(requireContext()).apply { text="Loading available services…" })
        viewLifecycleOwner.lifecycleScope.launch {
            try {
                val prefs = PreferenceManager(requireContext())
                val response=RetrofitClient.getService().mobileHome(mapOf("api_key" to prefs.getApiKey()))
                val body=response.body()
                if(!response.isSuccessful || body?.get("status")!="success")throw IllegalStateException()
                @Suppress("UNCHECKED_CAST") val rawItems = body["services"] as? List<Map<String,String>> ?: emptyList()
                val slugs = rawItems.mapNotNull { it["id"] }.toSet()
                prefs.saveMobileDirectorySlugs(slugs)
                (activity as? com.datagifting.app.ui.MainActivity)?.applyMobileServiceVisibility(slugs, true)
                val items = rawItems.filter {
                    val id = it["id"] ?: ""
                    id !in setOf("cards", "giftcards", "crypto") || prefs.isWalletFeatureEnabled(id)
                }
                if(view==null)return@launch
                list.removeAllViews()
                items.groupBy { it["group"] ?: "Services" }.forEach { (group,services) ->
                    list.addView(TextView(requireContext()).apply { text=group; textSize=22f; setPadding(8,28,8,16) })
                    services.forEach { service -> list.addView(Button(requireContext()).apply {
                        text=service["title"] ?: "Service"; setOnClickListener { MobileServiceNavigator.launch(this@ServicesFragment,service["id"] ?: "") }
                    }) }
                }
                if(items.isEmpty())list.addView(TextView(requireContext()).apply { text="No services are enabled for this account." })
            } catch(_: Exception) {
                if(view!=null) { list.removeAllViews(); list.addView(TextView(requireContext()).apply { text="Services are temporarily unavailable." }); list.addView(Button(requireContext()).apply { text="Retry"; setOnClickListener { load() } }) }
            }
        }
    }
}
