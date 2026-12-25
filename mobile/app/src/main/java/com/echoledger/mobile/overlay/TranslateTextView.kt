package com.echoledger.mobile.overlay

import android.annotation.SuppressLint
import android.content.Context
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.DashPathEffect
import android.graphics.Paint
import android.graphics.RectF
import android.graphics.Typeface
import android.text.Layout
import android.text.SpannableStringBuilder
import android.text.Spanned
import android.text.StaticLayout
import android.text.TextDirectionHeuristics
import android.text.TextPaint
import android.text.TextUtils
import android.text.style.ForegroundColorSpan
import android.view.MotionEvent
import android.view.View
import androidx.compose.ui.graphics.toArgb
import androidx.core.content.res.ResourcesCompat
import com.echoledger.mobile.R
import com.echoledger.mobile.translate.BoxBackground
import com.echoledger.mobile.translate.TranslateLanguages
import com.echoledger.mobile.ui.DroppedTapNotice

/**
 * The text of Live Translate (plan B2/B4), drawn by hand so the window stays cheap while a game runs: no layout passes
 * (the window has a fixed size; lines scroll inside it), one StaticLayout per text change (at most 10 a second), no
 * blur or shadows except the 1 dp outline of text drawn without a background.
 *
 * Box: a rounded panel (dark 72 % / light 85 % / none), Inter 500, the newest [lines] lines; words still changing at 60 %.
 * Subtitles: centred white text with a dark outline, optionally on a black 60 % box. An optional small line of what was
 * said sits above. Urdu uses Noto Nastaliq with extra line height; Arabic and Urdu run right to left.
 *
 * At the bottom, the line that says who can see the box ([share], CA-A4): "Private · only you can see this" in green while
 * Private, with the quiet hairline every card has as its border; "Visible · others can see this…" in the warning colour,
 * the border tinted with it. From Android 15, until the phone is checked there, "Private · Change" in a muted colour:
 * Change is teal, and opens Privacy & data, only while the box is unlocked (it takes a touch then); locked, every touch
 * goes to the game, so it is muted as the rest of the line.
 */
@SuppressLint("ViewConstructor")
class TranslateTextView(context: Context, private val subtitles: Boolean) : View(context) {
    private val density = resources.displayMetrics.density
    private val scaled = resources.displayMetrics.scaledDensity
    private val inter = runCatching { ResourcesCompat.getFont(context, R.font.inter) }.getOrNull()?.let { Typeface.create(it, 500, false) }
    private val nastaliq = runCatching { ResourcesCompat.getFont(context, R.font.noto_nastaliq_urdu) }.getOrNull()
    private val naskh = runCatching { ResourcesCompat.getFont(context, R.font.noto_naskh_arabic) }.getOrNull()

    private val fill = TextPaint(Paint.ANTI_ALIAS_FLAG)
    private val stroke = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.STROKE
        strokeJoin = Paint.Join.ROUND
    }
    private val small = TextPaint(Paint.ANTI_ALIAS_FLAG)
    private val panel = Paint(Paint.ANTI_ALIAS_FLAG)
    private val outline = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.STROKE
        color = Color.WHITE
        // Made once: nothing is allocated while a frame is drawn over a game.
        strokeWidth = 1.5f * density
        pathEffect = DashPathEffect(floatArrayOf(6 * density, 4 * density), 0f)
    }
    private val rect = RectF()
    private val status = TextPaint(Paint.ANTI_ALIAS_FLAG)
    private val statusStroke = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.STROKE
        strokeJoin = Paint.Join.ROUND
    }
    private val shareBorder = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.STROKE
        strokeWidth = 1 * density
    }
    private val statusAction = TextPaint(Paint.ANTI_ALIAS_FLAG)

    private var textSp = 16
    private var lines = 2
    private var background = BoxBackground.DARK
    private var subtitleBox = false
    private var language: String? = null
    private var showOriginal = false

    private var finalText = ""
    private var partialText = ""
    private var original = ""
    private var originalLanguage: String? = null
    private var waiting = false
    private var notice: String? = null
    private var editing = false

    /** Private (true), Visible (false), or neither line nor border (null). */
    private var shareHidden: Boolean? = null

    /** The line for [shareHidden], cut to the box's width when it is built (nothing is made while a frame is drawn). */
    private var statusLine: CharSequence = ""

    /** "Change" after "Private ·" while the phone isn't checked (Android 15+); empty otherwise. */
    private var statusChange: String = ""

    /** "Private", " · ", "Change" and their widths, made when the line is built (never while a frame is drawn). */
    private val statusPieces = arrayOf("", STATUS_GAP, "")
    private val statusWidths = FloatArray(3)

    /** Where the line's three pieces start, in drawing order (from the right in Urdu); the whole line's start without Change. */
    private var statusX = 0f

    /** The original words' one line over the translation (its start kept, ellipsized at the front) and where it starts. */
    private var originalLine: CharSequence = ""
    private var originalLineX = 0f

    /** Change's span across the box, for a tap while unlocked. */
    private var changeFrom = 0f
    private var changeTo = 0f

    private var layoutFill: StaticLayout? = null
    private var layoutStroke: StaticLayout? = null
    private var dots = 0

    fun style(textSp: Int, lines: Int, background: BoxBackground, showOriginal: Boolean, language: String?, subtitleBox: Boolean = false) {
        this.textSp = textSp
        this.lines = lines
        this.background = background
        this.showOriginal = showOriginal
        this.language = language
        this.subtitleBox = subtitleBox
        rebuild()
    }

    /** New text (called at most 10 times a second by the overlay). [waiting]: someone speaks, no text yet. */
    fun content(finalText: String, partial: String, original: String, originalLanguage: String?, waiting: Boolean, notice: String?) {
        if (finalText == this.finalText && partial == partialText && original == this.original && waiting == this.waiting &&
            notice == this.notice
        ) {
            return
        }
        this.originalLanguage = originalLanguage
        this.finalText = finalText
        this.partialText = partial
        this.original = original
        this.notice = notice
        val startDots = waiting && !this.waiting
        this.waiting = waiting
        rebuild()
        if (startDots) postInvalidateDelayed(DOT_MS)
    }

    fun setEditing(on: Boolean) {
        if (on == editing) return
        editing = on
        // Change is teal only while it can be tapped.
        if (statusChange.isNotEmpty()) rebuild() else invalidate()
    }

    /** Whether a tap at ([x], [y]) is on "Change" (only while the box is unlocked, where it opens Privacy & data). */
    fun changeAt(x: Float, y: Float): Boolean {
        if (!editing || statusChange.isEmpty()) return false
        val reach = TOUCH_SLOP_DP * density
        return y >= height - statusHeight() - padV() - reach && x >= changeFrom - reach && x <= changeTo + reach
    }

    /** Live Translate's Private ([hidden]) or Visible state, or null for neither the line nor the border. */
    fun share(hidden: Boolean?) {
        if (hidden == shareHidden) return
        shareHidden = hidden
        rebuild()
    }

    /** The height that shows [lines] lines (and the original line and the share line) at the current size. */
    fun preferredHeight(): Int {
        val lineHeight = textSp * scaled * lineSpacing()
        val originalHeight = if (showOriginal) ORIGINAL_SP * scaled * 1.4f else 0f
        return (lines * lineHeight + originalHeight + statusHeight() + 2 * padV()).toInt()
    }

    private fun statusHeight(): Float = if (shareHidden != null) STATUS_SP * scaled * 1.4f else 0f

    private fun lineSpacing(): Float = if (language == "ur") 1.7f else 1.3f

    private fun padH() = if (subtitles) 8 * density else 12 * density

    private fun padV() = if (subtitles) 4 * density else 10 * density

    private fun rebuild() {
        val width = (width - 2 * padH()).toInt()
        if (width <= 0) {
            layoutFill = null
            layoutStroke = null
            invalidate()
            return
        }
        val face = when (language) {
            "ur" -> nastaliq
            "ar", "fa" -> naskh
            else -> inter
        } ?: Typeface.DEFAULT
        val onLight = !subtitles && background == BoxBackground.LIGHT
        val textColor = if (onLight) Color.rgb(0x1C, 0x20, 0x24) else Color.WHITE
        fill.typeface = face
        fill.textSize = textSp * scaled
        fill.color = textColor
        stroke.typeface = face
        stroke.textSize = textSp * scaled
        stroke.strokeWidth = 2 * density
        stroke.color = Color.argb(220, 0, 0, 0)
        small.typeface = naskh?.takeIf { TranslateLanguages.rtl(originalLanguage) } ?: inter ?: Typeface.DEFAULT
        small.textSize = ORIGINAL_SP * scaled
        small.color = if (onLight) Color.argb(178, 0x1C, 0x20, 0x24) else Color.argb(178, 255, 255, 255)
        // Measured here, once for each change, never while a frame is drawn.
        originalLine = if (showOriginal && original.isNotBlank()) {
            TextUtils.ellipsize(original.takeLast(200), small, width.toFloat(), TextUtils.TruncateAt.START)
        } else {
            ""
        }
        val originalWidth = small.measureText(originalLine, 0, originalLine.length)
        originalLineX = originalX(this.width.toFloat(), originalWidth, padH(), subtitles, TranslateLanguages.rtl(originalLanguage))
        shareHidden?.let { hidden ->
            // The app's own words, in its own direction; on the light panel the light theme's darker green and red.
            val colour = when {
                hidden && onLight -> LIGHT_PRIVATE
                hidden -> DARK_PRIVATE
                onLight -> LIGHT_VISIBLE
                else -> DARK_VISIBLE
            }
            status.typeface = (if (rtlApp()) naskh else inter) ?: Typeface.DEFAULT
            status.textSize = STATUS_SP * scaled
            // Private where it is not yet measured (Android 15+) is said quietly, never in the private colour.
            val checked = com.echoledger.mobile.core.ShareGuard.privateClaimChecked()
            status.color = when {
                !hidden || checked -> colour
                onLight -> LIGHT_UNCHECKED
                else -> DARK_UNCHECKED
            }
            statusStroke.typeface = status.typeface
            statusStroke.textSize = status.textSize
            statusStroke.strokeWidth = 2 * density
            statusStroke.color = Color.argb(220, 0, 0, 0)
            // Private: the quiet hairline every card has (the light panel's on the light box). Visible: tinted with its colour.
            shareBorder.color = when {
                !hidden -> Color.argb((BORDER_ALPHA * 255).toInt(), Color.red(colour), Color.green(colour), Color.blue(colour))
                onLight -> LIGHT_EDGE
                else -> DARK_EDGE
            }
            // Not yet measured (Android 15+): "Private · Change", as every window says it there; Privacy & data says the rest.
            statusAction.typeface = status.typeface
            statusAction.textSize = status.textSize
            // Teal, as every link, only while unlocked; locked it is not a button, so it is said as the rest of the line.
            statusAction.color = when {
                !editing -> status.color
                onLight -> LIGHT_ACTION
                else -> DARK_ACTION
            }
            statusChange = if (hidden && !checked) resources.getString(R.string.share_change) else ""
            val words = resources.getString(
                when {
                    !hidden -> R.string.share_visible_line
                    checked -> R.string.share_private_line
                    else -> R.string.share_private
                }
            )
            statusLine = if (statusChange.isEmpty()) {
                TextUtils.ellipsize(words, status, width.toFloat(), TextUtils.TruncateAt.END)
            } else {
                words
            }
            if (statusChange.isEmpty()) {
                val statusWidth = status.measureText(statusLine, 0, statusLine.length)
                statusX = originalX(this.width.toFloat(), statusWidth, padH(), subtitles, rtlApp())
            }
            if (statusChange.isNotEmpty()) {
                statusPieces[0] = words
                statusPieces[2] = statusChange
                statusWidths[0] = status.measureText(words)
                statusWidths[1] = status.measureText(STATUS_GAP)
                statusWidths[2] = statusAction.measureText(statusChange)
                // Across the whole box, as the line is drawn (this width here is the text's, inside the sides).
                statusX = originalX(this.width.toFloat(), statusWidths.sum(), padH(), subtitles, rtlApp())
                // Change is the last piece read: at the line's end, or its start in Urdu (drawn from the left).
                changeFrom = if (rtlApp()) statusX else statusX + statusWidths[0] + statusWidths[1]
                changeTo = changeFrom + statusWidths[2]
            }
        }

        val shown = SpannableStringBuilder()
        notice?.let { shown.append(it) } ?: run {
            shown.append(finalText)
            if (partialText.isNotEmpty()) {
                val start = shown.length
                shown.append(partialText)
                shown.setSpan(ForegroundColorSpan(withAlpha(textColor, 0.6f)), start, shown.length, Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
            }
        }
        val rtl = TranslateLanguages.rtl(language)
        val align = if (subtitles) Layout.Alignment.ALIGN_CENTER else Layout.Alignment.ALIGN_NORMAL
        fun build(paint: TextPaint) = StaticLayout.Builder.obtain(shown, 0, shown.length, paint, width)
            .setAlignment(align)
            .setTextDirection(if (rtl) TextDirectionHeuristics.RTL else TextDirectionHeuristics.FIRSTSTRONG_LTR)
            .setLineSpacing(0f, lineSpacing() * (textSp * scaled) / paint.fontSpacing.coerceAtLeast(1f))
            .setIncludePad(false)
            .build()
        layoutFill = build(fill)
        layoutStroke = if (outlined()) build(stroke) else null
        invalidate()
    }

    /** Text drawn without a panel needs the outline to read on any scene. */
    private fun outlined(): Boolean = if (subtitles) !subtitleBox else background == BoxBackground.NONE

    /** Unlocked (its only touchable state), a tap that came through another app's window is dropped, and says why. */
    override fun dispatchTouchEvent(event: MotionEvent): Boolean {
        DroppedTapNotice.onWindowTouch(context, event)
        return super.dispatchTouchEvent(event)
    }

    override fun onSizeChanged(w: Int, h: Int, oldw: Int, oldh: Int) {
        rebuild()
    }

    override fun onDraw(canvas: Canvas) {
        val w = width.toFloat()
        val h = height.toFloat()
        // The panel.
        val panelColor = when {
            subtitles && subtitleBox -> Color.argb(153, 0, 0, 0)
            subtitles -> Color.TRANSPARENT
            background == BoxBackground.DARK -> Color.argb(184, 0, 0, 0)
            background == BoxBackground.LIGHT -> Color.argb(217, 255, 255, 255)
            else -> Color.TRANSPARENT
        }
        val radius = if (subtitles) 6 * density else 14 * density
        if (panelColor != Color.TRANSPARENT) {
            panel.color = panelColor
            rect.set(0f, 0f, w, h)
            canvas.drawRoundRect(rect, radius, radius, panel)
        }
        if (editing) {
            rect.set(outline.strokeWidth, outline.strokeWidth, w - outline.strokeWidth, h - outline.strokeWidth)
            canvas.drawRoundRect(rect, radius, radius, outline)
        } else if (shareHidden != null) {
            val inset = shareBorder.strokeWidth / 2
            rect.set(inset, inset, w - inset, h - inset)
            canvas.drawRoundRect(rect, radius, radius, shareBorder)
        }
        // CA-A4: the line at the bottom, under the words.
        val bottom = h - statusHeight()
        if (shareHidden != null && statusLine.isNotEmpty()) {
            val y = h - padV() - status.descent()
            if (statusChange.isEmpty()) {
                if (outlined()) canvas.drawText(statusLine, 0, statusLine.length, statusX, y, statusStroke)
                canvas.drawText(statusLine, 0, statusLine.length, statusX, y, status)
            } else {
                // "Private", " · ", "Change": three pieces, from the right in Urdu, as built with the line.
                val rtl = rtlApp()
                var x = statusX
                for (n in 0 until 3) {
                    val i = if (rtl) 2 - n else n
                    if (outlined()) canvas.drawText(statusPieces[i], x, y, statusStroke)
                    canvas.drawText(statusPieces[i], x, y, if (i == 2) statusAction else status)
                    x += statusWidths[i]
                }
            }
        }
        var top = padV()
        if (originalLine.isNotEmpty() && notice == null) {
            canvas.drawText(originalLine, 0, originalLine.length, originalLineX, top - small.ascent(), small)
            top += ORIGINAL_SP * scaled * 1.4f
        }
        val layout = layoutFill
        if (layout == null || layout.text.isEmpty()) {
            if (waiting) drawDots(canvas, top)
            return
        }
        // The newest lines only: the layout is shifted up so its last [lines] lines fill the space.
        val first = (layout.lineCount - lines).coerceAtLeast(0)
        val shift = layout.getLineTop(first).toFloat()
        val save = canvas.save()
        canvas.clipRect(0f, top, w, bottom - padV() + 2 * density)
        canvas.translate(padH(), top - shift)
        layoutStroke?.draw(canvas)
        layout.draw(canvas)
        canvas.restoreToCount(save)
    }

    /** "…" while someone speaks and no text has come yet. */
    private fun drawDots(canvas: Canvas, top: Float) {
        dots = (dots + 1) % 3
        val r = 3 * density
        val y = top + textSp * scaled * 0.6f
        val x0 = if (subtitles) width / 2f - 10 * density else padH() + r
        for (i in 0..2) {
            fill.alpha = if (i == dots) 255 else 110
            canvas.drawCircle(x0 + i * 10 * density, y, r, fill)
        }
        fill.alpha = 255
        if (waiting) postInvalidateDelayed(DOT_MS)
    }

    private fun withAlpha(color: Int, alpha: Float) =
        Color.argb((alpha * 255).toInt(), Color.red(color), Color.green(color), Color.blue(color))

    /** The app's own language reads right to left (Urdu). */
    private fun rtlApp(): Boolean = resources.configuration.layoutDirection == LAYOUT_DIRECTION_RTL

    companion object {
        const val ORIGINAL_SP = 12

        /** The share line's size: small, under the box's words. */
        const val STATUS_SP = 11

        /** The share line's colours, as ShareCaptureColors (dark) and the light theme's success and warning. */
        private val DARK_PRIVATE = Color.rgb(0x4A, 0xDE, 0x80)
        private val DARK_VISIBLE = Color.rgb(0xFD, 0xB0, 0x22)
        private val LIGHT_PRIVATE = Color.rgb(0x0E, 0x76, 0x54)
        private val LIGHT_VISIBLE = Color.rgb(0xB5, 0x47, 0x08)
        private val DARK_UNCHECKED = Color.rgb(0xA1, 0xA1, 0xA6)
        private val LIGHT_UNCHECKED = Color.rgb(0x5C, 0x5C, 0x58)

        /** A private box's border: the hairline of every card (ShareCaptureColors.edge), and the light theme's on the light box. */
        private val DARK_EDGE = com.echoledger.mobile.ui.v2.components.ShareCaptureColors.edge.toArgb()
        private val LIGHT_EDGE = com.echoledger.mobile.ui.v2.tokens.EchoTokens.Light.borderDefault.toArgb()

        /** Change: plain teal, as every link in the app. */
        private val DARK_ACTION = com.echoledger.mobile.ui.v2.components.ShareCaptureColors.action.toArgb()
        private val LIGHT_ACTION = com.echoledger.mobile.ui.v2.tokens.EchoTokens.Light.accentText.toArgb()

        /** Between Private and Change. */
        private const val STATUS_GAP = " · "
        private const val BORDER_ALPHA = 0.7f

        /** How far around Change a tap still reaches it. */
        private const val TOUCH_SLOP_DP = 8
        private const val DOT_MS = 300L

        /**
         * Where the original's line starts in a box [width] wide: centred under subtitles, else from the side its
         * language reads from (an Urdu or Arabic line from the right).
         */
        internal fun originalX(width: Float, lineWidth: Float, pad: Float, subtitles: Boolean, rtl: Boolean): Float = when {
            subtitles -> (width - lineWidth) / 2
            rtl -> width - pad - lineWidth
            else -> pad
        }
    }
}
