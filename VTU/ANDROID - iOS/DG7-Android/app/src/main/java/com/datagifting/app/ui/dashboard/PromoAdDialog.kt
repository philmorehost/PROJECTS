package com.datagifting.app.ui.dashboard

import android.app.Dialog
import android.content.Context
import android.graphics.*
import android.graphics.drawable.ColorDrawable
import android.graphics.drawable.Drawable
import android.graphics.drawable.GradientDrawable
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.view.Window
import android.widget.FrameLayout
import android.widget.LinearLayout
import android.widget.TextView
import kotlin.math.cos
import kotlin.math.sin

object PromoAdDialog {
    private data class ThemeSpec(
        val cardStart: Int,
        val cardEnd: Int,
        val glowColor: Int,
        val headlineTop: Int,
        val headlineBottom: Int,
        val ctaStart: Int,
        val ctaEnd: Int,
        val ctaText: Int,
        val pillBg: Int,
        val pillText: Int,
        val motif: String,
        val goldHero: Boolean
    )

    private fun resolveTheme(key: String): ThemeSpec = when (key) {
        "emerald_wallet" -> ThemeSpec(
            Color.parseColor("#D922C55E"), Color.parseColor("#E6065F46"),
            Color.parseColor("#8822C55E"),
            Color.parseColor("#FEF08A"), Color.parseColor("#F59E0B"),
            Color.parseColor("#FDE047"), Color.parseColor("#F59E0B"), Color.parseColor("#451A03"),
            Color.parseColor("#FDE047"), Color.parseColor("#451A03"),
            "wallet_cash", true
        )
        "coral_gold" -> ThemeSpec(
            Color.parseColor("#D9F87171"), Color.parseColor("#E6B91C1C"),
            Color.parseColor("#8CEf4444"),
            Color.parseColor("#FEF3C7"), Color.parseColor("#F97316"),
            Color.parseColor("#FDE047"), Color.parseColor("#F59E0B"), Color.parseColor("#451A03"),
            Color.parseColor("#FDE047"), Color.parseColor("#451A03"),
            "gifts_coins", true
        )
        "ocean_blue" -> ThemeSpec(
            Color.parseColor("#D90EA5E9"), Color.parseColor("#E61E3A8A"),
            Color.parseColor("#880EA5E9"),
            Color.parseColor("#E0F2FE"), Color.parseColor("#38BDF8"),
            Color.parseColor("#FDE047"), Color.parseColor("#EAB308"), Color.parseColor("#0F172A"),
            Color.parseColor("#33FFFFFF"), Color.WHITE,
            "wifi_coins", false
        )
        "sunset_amber" -> ThemeSpec(
            Color.parseColor("#D9FB923C"), Color.parseColor("#E6C2410C"),
            Color.parseColor("#88F97316"),
            Color.parseColor("#FEF9C3"), Color.parseColor("#FBBF24"),
            Color.WHITE, Color.parseColor("#FEF3C7"), Color.parseColor("#9A3412"),
            Color.parseColor("#FEF08A"), Color.parseColor("#7C2D12"),
            "gifts_coins", true
        )
        "midnight_neon" -> ThemeSpec(
            Color.parseColor("#D9334155"), Color.parseColor("#E60F172A"),
            Color.parseColor("#8838BDF8"),
            Color.parseColor("#67E8F9"), Color.parseColor("#A855F7"),
            Color.parseColor("#38BDF8"), Color.parseColor("#6366F1"), Color.WHITE,
            Color.parseColor("#38BDF8"), Color.parseColor("#0F172A"),
            "wifi_coins", false
        )
        else -> ThemeSpec(
            Color.parseColor("#D98B5CF6"), Color.parseColor("#E64C1D95"),
            Color.parseColor("#948B5CF6"),
            Color.parseColor("#F8FAFC"), Color.parseColor("#7DD3FC"),
            Color.parseColor("#38BDF8"), Color.parseColor("#0284C7"), Color.WHITE,
            Color.parseColor("#33FFFFFF"), Color.WHITE,
            "wifi_coins", false
        )
    }

    private class SunburstView(context: Context, private val glowColor: Int) : View(context) {
        private val paint = Paint(Paint.ANTI_ALIAS_FLAG)
        private val rayPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply { color = Color.argb(30, 255, 255, 255) }
        override fun onDraw(canvas: Canvas) {
            val cx = width / 2f
            val cy = height / 2f
            val r = minOf(width, height) * 0.5f
            paint.shader = RadialGradient(cx, cy, r, glowColor, Color.TRANSPARENT, Shader.TileMode.CLAMP)
            canvas.drawCircle(cx, cy, r, paint)
            val path = Path()
            for (i in 0 until 14) {
                val a1 = Math.toRadians((i * 25.7))
                val a2 = Math.toRadians((i * 25.7 + 10.0))
                path.reset()
                path.moveTo(cx, cy)
                path.lineTo((cx + cos(a1) * r).toFloat(), (cy + sin(a1) * r).toFloat())
                path.lineTo((cx + cos(a2) * r).toFloat(), (cy + sin(a2) * r).toFloat())
                path.close()
                canvas.drawPath(path, rayPaint)
            }
        }
    }

    private class GlassArtworkView(
        context: Context,
        private val motif: String,
        private val d: Float
    ) : View(context) {
        private val p = Paint(Paint.ANTI_ALIAS_FLAG)
        private val stroke = Paint(Paint.ANTI_ALIAS_FLAG).apply { style = Paint.Style.STROKE }
        private val txt = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            textAlign = Paint.Align.CENTER
            typeface = Typeface.DEFAULT_BOLD
        }

        private fun drawCoin(c: Canvas, cx: Float, cy: Float, radius: Float, glyph: String) {
            p.shader = LinearGradient(
                cx - radius, cy - radius, cx + radius, cy + radius,
                intArrayOf(Color.parseColor("#FEF08A"), Color.parseColor("#FACC15"), Color.parseColor("#D97706")),
                null, Shader.TileMode.CLAMP
            )
            c.drawCircle(cx, cy, radius, p)
            p.shader = null
            stroke.color = Color.parseColor("#FFFBEB")
            stroke.strokeWidth = 1.8f * d
            c.drawCircle(cx, cy, radius, stroke)
            txt.color = Color.parseColor("#78350F")
            txt.textSize = radius * 1.05f
            c.drawText(glyph, cx, cy + radius * 0.36f, txt)
        }

        private fun drawBill(c: Canvas, cx: Float, cy: Float, w: Float, h: Float, angle: Float, glyph: String, bg: Int, rim: Int, fg: Int) {
            c.save()
            c.translate(cx, cy)
            c.rotate(angle)
            val rect = RectF(-w / 2f, -h / 2f, w / 2f, h / 2f)
            p.color = bg
            c.drawRoundRect(rect, 5f * d, 5f * d, p)
            stroke.color = rim
            stroke.strokeWidth = 1.5f * d
            c.drawRoundRect(rect, 5f * d, 5f * d, stroke)
            txt.color = fg
            txt.textSize = h * 0.56f
            c.drawText(glyph, 0f, h * 0.2f, txt)
            c.restore()
        }

        private fun drawSparkle(c: Canvas, cx: Float, cy: Float, r: Float, color: Int) {
            p.color = color
            val path = Path().apply {
                moveTo(cx, cy - r); lineTo(cx + r * 0.28f, cy - r * 0.28f)
                lineTo(cx + r, cy); lineTo(cx + r * 0.28f, cy + r * 0.28f)
                lineTo(cx, cy + r); lineTo(cx - r * 0.28f, cy + r * 0.28f)
                lineTo(cx - r, cy); lineTo(cx - r * 0.28f, cy - r * 0.28f)
                close()
            }
            c.drawPath(path, p)
        }

        override fun onDraw(canvas: Canvas) {
            val w = width.toFloat()
            val h = height.toFloat()
            when (motif) {
                "wallet_cash" -> {
                    // Fanned bills behind wallet top
                    drawBill(canvas, w * 0.36f, h * 0.16f, 76f * d, 42f * d, -15f, "$", Color.parseColor("#4ADE80"), Color.parseColor("#DCFCE7"), Color.parseColor("#065F46"))
                    drawBill(canvas, w * 0.62f, h * 0.14f, 78f * d, 44f * d, 13f, "$", Color.parseColor("#22C55E"), Color.parseColor("#DCFCE7"), Color.parseColor("#052E16"))
                    // Flying side bills
                    drawBill(canvas, w * 0.12f, h * 0.24f, 50f * d, 28f * d, 20f, "$", Color.parseColor("#E64ADE80"), Color.parseColor("#DCFCE7"), Color.parseColor("#065F46"))
                    drawBill(canvas, w * 0.88f, h * 0.24f, 50f * d, 28f * d, -22f, "$", Color.parseColor("#E64ADE80"), Color.parseColor("#DCFCE7"), Color.parseColor("#065F46"))
                    drawBill(canvas, w * 0.11f, h * 0.72f, 48f * d, 26f * d, -20f, "$", Color.parseColor("#D922C55E"), Color.parseColor("#BBF7D0"), Color.parseColor("#052E16"))
                    drawBill(canvas, w * 0.89f, h * 0.70f, 50f * d, 28f * d, 18f, "$", Color.parseColor("#D922C55E"), Color.parseColor("#BBF7D0"), Color.parseColor("#052E16"))
                    // Coins
                    drawCoin(canvas, w * 0.45f, h * 0.15f, 16f * d, "$")
                    drawCoin(canvas, w * 0.09f, h * 0.48f, 13f * d, "$")
                    drawCoin(canvas, w * 0.91f, h * 0.48f, 13f * d, "$")
                    drawCoin(canvas, w * 0.15f, h * 0.86f, 15f * d, "$")
                    drawCoin(canvas, w * 0.84f, h * 0.82f, 21f * d, "$")
                    drawSparkle(canvas, w * 0.22f, h * 0.36f, 9f * d, Color.parseColor("#FEF08A"))
                    drawSparkle(canvas, w * 0.78f, h * 0.34f, 8f * d, Color.parseColor("#FEF08A"))
                }
                "gifts_coins" -> {
                    // Open gift boxes top left & right
                    drawBill(canvas, w * 0.22f, h * 0.18f, 40f * d, 32f * d, -14f, "★", Color.parseColor("#FB7185"), Color.parseColor("#FEF2F2"), Color.parseColor("#FDE047"))
                    drawBill(canvas, w * 0.78f, h * 0.18f, 40f * d, 32f * d, 14f, "★", Color.parseColor("#FB7185"), Color.parseColor("#FEF2F2"), Color.parseColor("#FDE047"))
                    // Naira notes & red envelopes
                    drawBill(canvas, w * 0.11f, h * 0.40f, 48f * d, 24f * d, -20f, "₦", Color.parseColor("#FEF3C7"), Color.parseColor("#F59E0B"), Color.parseColor("#92400E"))
                    drawBill(canvas, w * 0.89f, h * 0.38f, 48f * d, 24f * d, 22f, "₦", Color.parseColor("#FEF3C7"), Color.parseColor("#F59E0B"), Color.parseColor("#92400E"))
                    drawBill(canvas, w * 0.11f, h * 0.62f, 42f * d, 28f * d, -16f, "✉", Color.parseColor("#EF4444"), Color.parseColor("#FECACA"), Color.parseColor("#FDE047"))
                    drawBill(canvas, w * 0.89f, h * 0.60f, 42f * d, 28f * d, 18f, "✉", Color.parseColor("#EF4444"), Color.parseColor("#FECACA"), Color.parseColor("#FDE047"))
                    // Top & bottom coins
                    drawCoin(canvas, w * 0.40f, h * 0.14f, 15f * d, "₵")
                    drawCoin(canvas, w * 0.52f, h * 0.11f, 18f * d, "₵")
                    drawCoin(canvas, w * 0.63f, h * 0.15f, 15f * d, "₵")
                    drawCoin(canvas, w * 0.16f, h * 0.85f, 19f * d, "★")
                    drawCoin(canvas, w * 0.84f, h * 0.84f, 20f * d, "₵")
                    drawSparkle(canvas, w * 0.28f, h * 0.88f, 9f * d, Color.parseColor("#FEF08A"))
                    drawSparkle(canvas, w * 0.90f, h * 0.48f, 8f * d, Color.parseColor("#FEF08A"))
                }
                else -> {
                    // Glowing WiFi arcs top-left & top-right
                    stroke.strokeCap = Paint.Cap.ROUND
                    stroke.strokeWidth = 4.2f * d
                    stroke.color = Color.parseColor("#7DD3FC")
                    canvas.drawArc(RectF(w * 0.08f, h * 0.10f, w * 0.26f, h * 0.28f), 220f, 100f, false, stroke)
                    stroke.color = Color.parseColor("#C4B5FD")
                    canvas.drawArc(RectF(w * 0.11f, h * 0.14f, w * 0.23f, h * 0.26f), 220f, 100f, false, stroke)
                    stroke.color = Color.parseColor("#C4B5FD")
                    canvas.drawArc(RectF(w * 0.74f, h * 0.10f, w * 0.92f, h * 0.28f), 220f, 100f, false, stroke)
                    stroke.color = Color.parseColor("#7DD3FC")
                    canvas.drawArc(RectF(w * 0.77f, h * 0.14f, w * 0.89f, h * 0.26f), 220f, 100f, false, stroke)

                    // Signal bars left
                    p.color = Color.parseColor("#38BDF8")
                    canvas.drawRoundRect(RectF(w * 0.05f, h * 0.56f, w * 0.08f, h * 0.62f), 3f * d, 3f * d, p)
                    canvas.drawRoundRect(RectF(w * 0.09f, h * 0.52f, w * 0.12f, h * 0.62f), 3f * d, 3f * d, p)
                    p.color = Color.parseColor("#A78BFA")
                    canvas.drawRoundRect(RectF(w * 0.13f, h * 0.47f, w * 0.16f, h * 0.62f), 3f * d, 3f * d, p)

                    // Floating glass cards
                    drawBill(canvas, w * 0.13f, h * 0.74f, 46f * d, 28f * d, -18f, "", Color.parseColor("#44C4B5FD"), Color.parseColor("#B3FFFFFF"), Color.WHITE)
                    drawBill(canvas, w * 0.87f, h * 0.44f, 46f * d, 28f * d, 14f, "", Color.parseColor("#447DD3FC"), Color.parseColor("#B3FFFFFF"), Color.WHITE)
                    drawBill(canvas, w * 0.36f, h * 0.13f, 34f * d, 42f * d, -14f, "≡", Color.parseColor("#3AA5F3FC"), Color.parseColor("#B3E0F2FE"), Color.WHITE)

                    // Gold coins & lens flares
                    drawCoin(canvas, w * 0.56f, h * 0.13f, 12f * d, "₦")
                    drawCoin(canvas, w * 0.15f, h * 0.86f, 17f * d, "₦")
                    drawCoin(canvas, w * 0.85f, h * 0.82f, 15f * d, "★")
                    drawCoin(canvas, w * 0.88f, h * 0.60f, 12f * d, "₦")
                    drawSparkle(canvas, w * 0.25f, h * 0.30f, 9f * d, Color.parseColor("#E0F2FE"))
                    drawSparkle(canvas, w * 0.76f, h * 0.88f, 9f * d, Color.parseColor("#FEF08A"))
                }
            }
        }
    }

    private fun makeGlassCardDrawable(spec: ThemeSpec, d: Float): Drawable = object : Drawable() {
        private val fillPaint = Paint(Paint.ANTI_ALIAS_FLAG)
        private val sheenPaint = Paint(Paint.ANTI_ALIAS_FLAG)
        private val borderPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply { style = Paint.Style.STROKE }
        private val innerBorderPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply { style = Paint.Style.STROKE }

        override fun draw(canvas: Canvas) {
            val rect = RectF(bounds)
            val r = 24f * d
            fillPaint.shader = LinearGradient(0f, 0f, rect.width(), rect.height(), spec.cardStart, spec.cardEnd, Shader.TileMode.CLAMP)
            canvas.drawRoundRect(rect, r, r, fillPaint)

            sheenPaint.shader = LinearGradient(
                0f, 0f, rect.width() * 0.75f, rect.height() * 0.65f,
                intArrayOf(Color.argb(108, 255, 255, 255), Color.argb(22, 255, 255, 255), Color.TRANSPARENT),
                null, Shader.TileMode.CLAMP
            )
            canvas.drawRoundRect(rect, r, r, sheenPaint)

            borderPaint.color = Color.argb(145, 255, 255, 255)
            borderPaint.strokeWidth = 2f * d
            canvas.drawRoundRect(rect, r, r, borderPaint)

            val inset = RectF(rect.left + 5f * d, rect.top + 5f * d, rect.right - 5f * d, rect.bottom - 5f * d)
            innerBorderPaint.color = Color.argb(85, 255, 255, 255)
            innerBorderPaint.strokeWidth = 1.2f * d
            innerBorderPaint.pathEffect = if (spec.motif == "wallet_cash") DashPathEffect(floatArrayOf(6f * d, 4f * d), 0f) else null
            canvas.drawRoundRect(inset, r - 4f * d, r - 4f * d, innerBorderPaint)
        }

        override fun setAlpha(alpha: Int) {}
        override fun setColorFilter(colorFilter: ColorFilter?) {}
        @Deprecated("Deprecated in Java")
        override fun getOpacity(): Int = PixelFormat.TRANSLUCENT
    }

    private fun makeGlossyPillDrawable(spec: ThemeSpec, d: Float): Drawable = object : Drawable() {
        private val fillPaint = Paint(Paint.ANTI_ALIAS_FLAG)
        private val glossPaint = Paint(Paint.ANTI_ALIAS_FLAG)
        private val rimPaint = Paint(Paint.ANTI_ALIAS_FLAG).apply { style = Paint.Style.STROKE }

        override fun draw(canvas: Canvas) {
            val rect = RectF(bounds)
            val r = rect.height() / 2f
            fillPaint.shader = LinearGradient(0f, 0f, 0f, rect.height(), spec.ctaStart, spec.ctaEnd, Shader.TileMode.CLAMP)
            canvas.drawRoundRect(rect, r, r, fillPaint)

            val glossRect = RectF(rect.left + rect.width() * 0.08f, rect.top + 2f * d, rect.right - rect.width() * 0.08f, rect.height() * 0.48f)
            glossPaint.shader = LinearGradient(
                0f, glossRect.top, 0f, glossRect.bottom,
                Color.argb(135, 255, 255, 255), Color.argb(16, 255, 255, 255), Shader.TileMode.CLAMP
            )
            canvas.drawRoundRect(glossRect, r, r, glossPaint)

            rimPaint.color = Color.argb(170, 255, 255, 255)
            rimPaint.strokeWidth = 2f * d
            canvas.drawRoundRect(rect, r, r, rimPaint)
        }

        override fun setAlpha(alpha: Int) {}
        override fun setColorFilter(colorFilter: ColorFilter?) {}
        @Deprecated("Deprecated in Java")
        override fun getOpacity(): Int = PixelFormat.TRANSLUCENT
    }

    fun show(context: Context, ad: Map<String, Any>, onAction: (String) -> Unit) {
        val d = context.resources.displayMetrics.density
        fun dp(v: Int) = (v * d).toInt()

        val themeKey = ad["color_theme"]?.toString().orEmpty()
        val spec = resolveTheme(themeKey)
        val topHeadline = ad["top_headline"]?.toString().orEmpty()
        val badgeLabel = ad["badge_label"]?.toString().orEmpty()
        val heroValue = ad["hero_value"]?.toString().orEmpty()
        val subValue = ad["sub_value"]?.toString().orEmpty().trim()
        val tagline = ad["tagline"]?.toString().orEmpty().trim()
        val ctaText = ad["cta_text"]?.toString().orEmpty().ifBlank { "Explore Now" }
        val mobileSlug = ad["mobile_slug"]?.toString().orEmpty().ifBlank { "data" }

        val dialog = Dialog(context)
        dialog.requestWindowFeature(Window.FEATURE_NO_TITLE)
        dialog.window?.setBackgroundDrawable(ColorDrawable(Color.parseColor("#C2070B16")))
        dialog.setCancelable(true)

        val backdrop = FrameLayout(context).apply {
            setPadding(dp(16), dp(20), dp(16), dp(20))
            setOnClickListener { dialog.dismiss() }
        }

        val rootFrame = FrameLayout(context).apply {
            isClickable = true
        }
        rootFrame.addView(SunburstView(context, spec.glowColor), FrameLayout.LayoutParams(dp(360), dp(360), Gravity.CENTER))

        val stage = LinearLayout(context).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
        }

        if (topHeadline.isNotBlank()) {
            val headView = TextView(context).apply {
                text = topHeadline
                textSize = 27f
                setTypeface(typeface, Typeface.BOLD)
                setTextColor(spec.headlineTop)
                gravity = Gravity.CENTER
                setShadowLayer(20f, 0f, 4f, spec.glowColor)
                setPadding(0, 0, 0, dp(10))
            }
            headView.post {
                val h = headView.height.toFloat().coerceAtLeast(40f)
                headView.paint.shader = LinearGradient(0f, 0f, 0f, h, spec.headlineTop, spec.headlineBottom, Shader.TileMode.CLAMP)
                headView.invalidate()
            }
            stage.addView(headView)
        }

        val cardStage = FrameLayout(context).apply {
            clipChildren = false
            clipToPadding = false
        }
        cardStage.addView(
            GlassArtworkView(context, spec.motif, d),
            FrameLayout.LayoutParams(dp(336), dp(248), Gravity.CENTER)
        )

        val cardHolder = FrameLayout(context).apply {
            clipChildren = false
            rotation = when (spec.motif) {
                "wallet_cash" -> -5f
                "gifts_coins" -> -2.5f
                else -> 0f
            }
        }

        val card = LinearLayout(context).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            setPadding(dp(20), dp(22), dp(22), dp(22))
            background = makeGlassCardDrawable(spec, d)
            elevation = dp(14).toFloat()
        }

        if (badgeLabel.isNotBlank()) {
            card.addView(TextView(context).apply {
                text = badgeLabel
                textSize = 15f
                setTypeface(typeface, Typeface.BOLD)
                setTextColor(Color.parseColor("#F5FFFFFF"))
                gravity = Gravity.CENTER
            })
        }

        val heroMatch = Regex("^(.+?)\\s+(COINS|POINTS|CASH|BONUS)$", RegexOption.IGNORE_CASE).find(heroValue.trim())
        val heroMain = heroMatch?.groupValues?.get(1)?.trim() ?: heroValue
        val heroUnit = heroMatch?.groupValues?.get(2)?.uppercase().orEmpty()

        val heroView = TextView(context).apply {
            text = heroMain
            textSize = 38f
            setTypeface(typeface, Typeface.BOLD)
            setTextColor(Color.WHITE)
            gravity = Gravity.CENTER
            setShadowLayer(12f, 0f, 4f, Color.argb(95, 0, 0, 0))
            setPadding(0, dp(2), 0, dp(2))
        }
        if (spec.goldHero) {
            heroView.post {
                val h = heroView.height.toFloat().coerceAtLeast(48f)
                heroView.paint.shader = LinearGradient(
                    0f, 0f, 0f, h,
                    intArrayOf(Color.parseColor("#FEF9C3"), Color.parseColor("#FACC15"), Color.parseColor("#F59E0B")),
                    null, Shader.TileMode.CLAMP
                )
                heroView.invalidate()
            }
        }
        card.addView(heroView)
        if (heroUnit.isNotEmpty()) {
            card.addView(TextView(context).apply {
                text = heroUnit
                textSize = 18f
                setTypeface(typeface, Typeface.BOLD)
                setTextColor(Color.WHITE)
                gravity = Gravity.CENTER
                letterSpacing = 0.06f
            })
        }

        if (subValue.isNotBlank()) {
            val isPrice = subValue.length <= 14 && subValue.any { it.isDigit() || it in "₦$€£" }
            if (isPrice) {
                card.addView(TextView(context).apply {
                    text = subValue
                    textSize = 24f
                    setTypeface(typeface, Typeface.BOLD)
                    setTextColor(Color.WHITE)
                    gravity = Gravity.CENTER
                    setPadding(0, dp(2), 0, dp(2))
                })
            } else {
                card.addView(TextView(context).apply {
                    text = subValue
                    textSize = 12f
                    setTypeface(typeface, Typeface.BOLD)
                    setTextColor(spec.pillText)
                    gravity = Gravity.CENTER
                    setPadding(dp(14), dp(6), dp(14), dp(6))
                    background = GradientDrawable().apply {
                        setColor(spec.pillBg)
                        cornerRadius = dp(999).toFloat()
                    }
                }, LinearLayout.LayoutParams(-2, -2).apply { topMargin = dp(6) })
            }
        }

        if (tagline.isNotBlank()) {
            card.addView(TextView(context).apply {
                text = tagline
                textSize = 13f
                setTypeface(typeface, Typeface.BOLD)
                setTextColor(Color.parseColor("#F2FFFFFF"))
                gravity = Gravity.CENTER
                setPadding(0, dp(8), 0, 0)
            })
        }

        val cardWidth = if (spec.motif == "wifi_coins") dp(228) else dp(254)
        cardHolder.addView(card, FrameLayout.LayoutParams(cardWidth, -2, Gravity.CENTER))

        if (spec.motif == "wallet_cash") {
            val clasp = FrameLayout(context).apply {
                background = GradientDrawable(
                    GradientDrawable.Orientation.TL_BR,
                    intArrayOf(Color.parseColor("#22C55E"), Color.parseColor("#15803D"))
                ).apply {
                    cornerRadii = floatArrayOf(dp(8).toFloat(), dp(8).toFloat(), dp(16).toFloat(), dp(16).toFloat(), dp(16).toFloat(), dp(16).toFloat(), dp(8).toFloat(), dp(8).toFloat())
                    setStroke(dp(2), Color.argb(145, 255, 255, 255))
                }
                elevation = dp(16).toFloat()
            }
            val snap = View(context).apply {
                background = GradientDrawable(
                    GradientDrawable.Orientation.TL_BR,
                    intArrayOf(Color.parseColor("#FEF08A"), Color.parseColor("#D97706"))
                ).apply {
                    shape = GradientDrawable.OVAL
                    setStroke(dp(1), Color.parseColor("#FFFBEB"))
                }
            }
            clasp.addView(snap, FrameLayout.LayoutParams(dp(12), dp(12), Gravity.CENTER))
            cardHolder.addView(clasp, FrameLayout.LayoutParams(dp(36), dp(32), Gravity.END or Gravity.CENTER_VERTICAL).apply {
                marginEnd = -dp(12)
            })
        }

        cardStage.addView(cardHolder, FrameLayout.LayoutParams(-2, -2, Gravity.CENTER))
        stage.addView(cardStage, LinearLayout.LayoutParams(-2, -2))

        val ctaBtn = TextView(context).apply {
            text = ctaText
            textSize = 18f
            setTypeface(typeface, Typeface.BOLD)
            setTextColor(spec.ctaText)
            gravity = Gravity.CENTER
            setPadding(dp(44), dp(13), dp(44), dp(13))
            background = makeGlossyPillDrawable(spec, d)
            elevation = dp(12).toFloat()
            setOnClickListener {
                dialog.dismiss()
                onAction(mobileSlug)
            }
        }
        stage.addView(ctaBtn, LinearLayout.LayoutParams(-2, -2).apply { topMargin = dp(14) })

        val closeBtn = TextView(context).apply {
            text = "✕"
            textSize = 17f
            setTextColor(Color.WHITE)
            gravity = Gravity.CENTER
            background = GradientDrawable().apply {
                shape = GradientDrawable.OVAL
                setColor(Color.argb(36, 255, 255, 255))
                setStroke(dp(2), Color.argb(175, 255, 255, 255))
            }
            setOnClickListener { dialog.dismiss() }
        }
        stage.addView(closeBtn, LinearLayout.LayoutParams(dp(42), dp(42)).apply { topMargin = dp(14) })

        rootFrame.addView(stage, FrameLayout.LayoutParams(-2, -2, Gravity.CENTER))
        backdrop.addView(rootFrame, FrameLayout.LayoutParams(-1, -2, Gravity.CENTER))
        dialog.setContentView(backdrop)
        dialog.window?.setLayout(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        dialog.show()
    }
}
