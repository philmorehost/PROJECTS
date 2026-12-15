package com.datagifting.app.ui.dashboard

import android.app.Dialog
import android.content.Context
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.ColorDrawable
import android.graphics.drawable.GradientDrawable
import android.view.Gravity
import android.view.ViewGroup
import android.view.Window
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.TextView

object PromoAdDialog {
    private data class ThemeColors(
        val cardStart: Int,
        val cardEnd: Int,
        val headlineColor: Int,
        val ctaStart: Int,
        val ctaEnd: Int,
        val ctaText: Int,
        val pillBg: Int,
        val pillText: Int,
        val coinChar: String
    )

    private fun resolveTheme(key: String): ThemeColors = when (key) {
        "emerald_wallet" -> ThemeColors(
            Color.parseColor("#22C55E"), Color.parseColor("#065F46"),
            Color.parseColor("#FDE047"),
            Color.parseColor("#FDE047"), Color.parseColor("#F59E0B"), Color.parseColor("#451A03"),
            Color.parseColor("#FDE047"), Color.parseColor("#451A03"), "$"
        )
        "coral_gold" -> ThemeColors(
            Color.parseColor("#F87171"), Color.parseColor("#B91C1C"),
            Color.parseColor("#FDE68A"),
            Color.parseColor("#FDE047"), Color.parseColor("#F59E0B"), Color.parseColor("#451A03"),
            Color.parseColor("#FDE047"), Color.parseColor("#451A03"), "₦"
        )
        "ocean_blue" -> ThemeColors(
            Color.parseColor("#0EA5E9"), Color.parseColor("#1E3A8A"),
            Color.parseColor("#E0F2FE"),
            Color.parseColor("#FDE047"), Color.parseColor("#EAB308"), Color.parseColor("#0F172A"),
            Color.parseColor("#33FFFFFF"), Color.WHITE, "★"
        )
        "sunset_amber" -> ThemeColors(
            Color.parseColor("#FB923C"), Color.parseColor("#C2410C"),
            Color.parseColor("#FEF9C3"),
            Color.WHITE, Color.parseColor("#FEF3C7"), Color.parseColor("#9A3412"),
            Color.parseColor("#FEF08A"), Color.parseColor("#7C2D12"), "₦"
        )
        "midnight_neon" -> ThemeColors(
            Color.parseColor("#334155"), Color.parseColor("#0F172A"),
            Color.parseColor("#67E8F9"),
            Color.parseColor("#38BDF8"), Color.parseColor("#6366F1"), Color.WHITE,
            Color.parseColor("#38BDF8"), Color.parseColor("#0F172A"), "★"
        )
        else -> ThemeColors(
            Color.parseColor("#8B5CF6"), Color.parseColor("#4C1D95"),
            Color.parseColor("#BAE6FD"),
            Color.parseColor("#38BDF8"), Color.parseColor("#0284C7"), Color.WHITE,
            Color.parseColor("#33FFFFFF"), Color.WHITE, "₦"
        )
    }

    fun show(context: Context, ad: Map<String, Any>, onAction: (String) -> Unit) {
        val d = context.resources.displayMetrics.density
        fun dp(v: Int) = (v * d).toInt()

        val themeKey = ad["color_theme"]?.toString().orEmpty()
        val theme = resolveTheme(themeKey)
        val topHeadline = ad["top_headline"]?.toString().orEmpty()
        val badgeLabel = ad["badge_label"]?.toString().orEmpty()
        val heroValue = ad["hero_value"]?.toString().orEmpty()
        val subValue = ad["sub_value"]?.toString().orEmpty().trim()
        val tagline = ad["tagline"]?.toString().orEmpty().trim()
        val ctaText = ad["cta_text"]?.toString().orEmpty().ifBlank { "Explore Now" }
        val mobileSlug = ad["mobile_slug"]?.toString().orEmpty().ifBlank { "data" }

        val dialog = Dialog(context)
        dialog.requestWindowFeature(Window.FEATURE_NO_TITLE)
        dialog.window?.setBackgroundDrawable(ColorDrawable(Color.parseColor("#BF070B16")))
        dialog.setCancelable(true)

        val backdrop = FrameLayout(context).apply {
            setPadding(dp(24), dp(24), dp(24), dp(24))
            setOnClickListener { dialog.dismiss() }
        }

        val stage = LinearLayout(context).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            isClickable = true
        }

        if (topHeadline.isNotBlank()) {
            val headView = TextView(context).apply {
                text = topHeadline
                textSize = 26f
                setTypeface(typeface, Typeface.BOLD)
                setTextColor(theme.headlineColor)
                gravity = Gravity.CENTER
                setShadowLayer(18f, 0f, 4f, theme.cardStart)
                setPadding(0, 0, 0, dp(18))
            }
            stage.addView(headView)
        }

        val cardWrapper = FrameLayout(context).apply {
            clipChildren = false
            clipToPadding = false
        }

        val card = LinearLayout(context).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            setPadding(dp(22), dp(24), dp(22), dp(24))
            background = GradientDrawable(
                GradientDrawable.Orientation.TL_BR,
                intArrayOf(theme.cardStart, theme.cardEnd)
            ).apply {
                cornerRadius = dp(24).toFloat()
                setStroke(dp(2), Color.parseColor("#70FFFFFF"))
            }
            elevation = dp(12).toFloat()
        }

        if (badgeLabel.isNotBlank()) {
            card.addView(TextView(context).apply {
                text = badgeLabel
                textSize = 15f
                setTypeface(typeface, Typeface.BOLD)
                setTextColor(Color.parseColor("#F0FFFFFF"))
                gravity = Gravity.CENTER
            })
        }

        card.addView(TextView(context).apply {
            text = heroValue
            textSize = 36f
            setTypeface(typeface, Typeface.BOLD)
            setTextColor(Color.WHITE)
            gravity = Gravity.CENTER
            setPadding(0, dp(4), 0, dp(2))
        })

        if (subValue.isNotBlank()) {
            val isPrice = subValue.length <= 14 && subValue.any { it.isDigit() || it in "₦$€£" }
            if (isPrice) {
                card.addView(TextView(context).apply {
                    text = subValue
                    textSize = 24f
                    setTypeface(typeface, Typeface.BOLD)
                    setTextColor(Color.WHITE)
                    gravity = Gravity.CENTER
                    setPadding(0, dp(2), 0, dp(4))
                })
            } else {
                card.addView(TextView(context).apply {
                    text = subValue
                    textSize = 12f
                    setTypeface(typeface, Typeface.BOLD)
                    setTextColor(theme.pillText)
                    gravity = Gravity.CENTER
                    setPadding(dp(14), dp(6), dp(14), dp(6))
                    background = GradientDrawable().apply {
                        setColor(theme.pillBg)
                        cornerRadius = dp(999).toFloat()
                    }
                }, LinearLayout.LayoutParams(-2, -2).apply { topMargin = dp(8) })
            }
        }

        if (tagline.isNotBlank()) {
            card.addView(TextView(context).apply {
                text = tagline
                textSize = 13f
                setTextColor(Color.parseColor("#EBFFFFFF"))
                gravity = Gravity.CENTER
                setPadding(0, dp(8), 0, 0)
            })
        }

        cardWrapper.addView(card, FrameLayout.LayoutParams(dp(278), -2, Gravity.CENTER))

        fun makeCoin(glyph: String, gravityFlags: Int): TextView = TextView(context).apply {
            text = glyph
            textSize = 15f
            setTypeface(typeface, Typeface.BOLD)
            setTextColor(Color.parseColor("#78350F"))
            gravity = Gravity.CENTER
            background = GradientDrawable(
                GradientDrawable.Orientation.TL_BR,
                intArrayOf(Color.parseColor("#FEF08A"), Color.parseColor("#F59E0B"))
            ).apply {
                shape = GradientDrawable.OVAL
                setStroke(dp(2), Color.parseColor("#FFFBEB"))
            }
            elevation = dp(16).toFloat()
        }

        val coinSize = dp(34)
        cardWrapper.addView(makeCoin("★", Gravity.TOP or Gravity.START), FrameLayout.LayoutParams(coinSize, coinSize, Gravity.TOP or Gravity.START).apply {
            setMargins(-dp(8), -dp(10), 0, 0)
        })
        cardWrapper.addView(makeCoin(theme.coinChar, Gravity.TOP or Gravity.END), FrameLayout.LayoutParams(coinSize, coinSize, Gravity.TOP or Gravity.END).apply {
            setMargins(0, -dp(10), -dp(8), 0)
        })
        cardWrapper.addView(makeCoin(theme.coinChar, Gravity.BOTTOM or Gravity.START), FrameLayout.LayoutParams(coinSize, coinSize, Gravity.BOTTOM or Gravity.START).apply {
            setMargins(-dp(8), 0, 0, -dp(10))
        })
        cardWrapper.addView(makeCoin("★", Gravity.BOTTOM or Gravity.END), FrameLayout.LayoutParams(coinSize, coinSize, Gravity.BOTTOM or Gravity.END).apply {
            setMargins(0, 0, -dp(8), -dp(10))
        })

        stage.addView(cardWrapper, LinearLayout.LayoutParams(-2, -2).apply { setMargins(dp(12), dp(8), dp(12), dp(8)) })

        val ctaBtn = TextView(context).apply {
            text = ctaText
            textSize = 17f
            setTypeface(typeface, Typeface.BOLD)
            setTextColor(theme.ctaText)
            gravity = Gravity.CENTER
            setPadding(dp(42), dp(13), dp(42), dp(13))
            background = GradientDrawable(
                GradientDrawable.Orientation.TOP_BOTTOM,
                intArrayOf(theme.ctaStart, theme.ctaEnd)
            ).apply {
                cornerRadius = dp(999).toFloat()
                setStroke(dp(2), Color.parseColor("#8CFFFFFF"))
            }
            elevation = dp(10).toFloat()
            setOnClickListener {
                dialog.dismiss()
                onAction(mobileSlug)
            }
        }
        stage.addView(ctaBtn, LinearLayout.LayoutParams(-2, -2).apply { topMargin = dp(20) })

        val closeBtn = TextView(context).apply {
            text = "✕"
            textSize = 17f
            setTextColor(Color.WHITE)
            gravity = Gravity.CENTER
            background = GradientDrawable().apply {
                shape = GradientDrawable.OVAL
                setColor(Color.parseColor("#8C0F172A"))
                setStroke(dp(2), Color.parseColor("#B0FFFFFF"))
            }
            setOnClickListener { dialog.dismiss() }
        }
        stage.addView(closeBtn, LinearLayout.LayoutParams(dp(42), dp(42)).apply { topMargin = dp(16) })

        backdrop.addView(stage, FrameLayout.LayoutParams(-1, -2, Gravity.CENTER))
        dialog.setContentView(backdrop)
        dialog.window?.setLayout(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        dialog.show()
    }
}
