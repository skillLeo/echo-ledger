package com.echoledger.mobile.assist

import android.graphics.Bitmap
import java.io.ByteArrayOutputStream

/**
 * Screen help on the phone (V23-28, the desktop's V23-17 and V23-18 rules; services/assist-relay/PROTOCOL.md
 * `screen_help`): the pure parts. One picture per press of Look at screen, through Android's own screen-capture dialog
 * each time; never in the background. The picture is checked first (a private app comes out black: refused), made
 * smaller as a JPEG within the relay's limits, and kept in memory only, for five minutes, so the chips, Go deeper, Look
 * closer and Keep can use it. Nothing is stored unless the person presses Keep while the recording runs.
 *
 * Unlike the desktop, the phone has no reader for the words in a picture (no on-device text recognition: no extra
 * libraries, RELEASE.md's privacy list) and no window picker (Android's dialog shares the whole screen). So it checks
 * only the typed question for a secret, and asks before the first picture of each call, and again after a new screen
 * share Android tells it about, whether to send a picture it couldn't check ([ScreenLooks]).
 */
object ScreenHelp {
    /** The last look (its picture and question) is forgotten after this. */
    const val KEEP_LAST_FOR_MS = 5 * 60_000L

    /** A picture goes out at most this wide and tall (a phone's tall screen: its height decides). */
    const val MAX_WIDTH = 1_280
    const val MAX_HEIGHT = 1_600

    /** Look closer: a new picture, larger (a phone's screen at its own size, on most phones). */
    const val CLOSER_WIDTH = 1_920
    const val CLOSER_HEIGHT = 2_400

    /** The largest picture sent, in base64 characters (the relay takes 1.4 MB decoded). */
    const val MAX_IMAGE = 1_800_000

    /** Screen looks left is said from this many down. */
    const val FEW_LOOKS = 5

    /** A request with no answer by then is given up. */
    const val ANSWER_WAIT_MS = 60_000L

    /** A question is cut to this many characters. */
    const val MAX_QUESTION = 4_000

    /** A code block shows this many lines, then Show all. */
    const val CODE_LINES = 14

    /** The window's name for the relay: the phone has no windows, so it says what the picture is. */
    const val SOURCE = "Phone screen"

    /** The recording notice's addition while screen help is on. */
    const val CONSENT_SCREEN = "and can read what's shared on screen when I ask"

    /** The recording notice with what screen help adds while it is on. */
    fun consentLine(base: String, on: Boolean): String {
        if (!on) return base
        val at = base.lastIndexOf(". Is that okay")
        return if (at < 0) "$base ($CONSENT_SCREEN)" else "${base.substring(0, at)}, $CONSENT_SCREEN${base.substring(at)}"
    }

    // ---- Test and exam pages -------------------------------------------------------------------------------------

    /** The assessment group (the desktop's list): screen help never looks at them. */
    val ASSESSMENT_SITES = listOf(
        "hackerrank.com", "codility.com", "coderpad.io", "codesignal.com", "testgorilla.com", "hirevue.com",
        "leetcode.com/assessment", "hackerearth.com", "mettl.com", "karat.com", "imocha.io", "examity.com", "proctoru.com",
        "honorlock.com"
    )

    /** Lockdown browsers and proctoring apps, by their names (whole words). */
    val PROCTORING_APPS = listOf(
        "lockdown browser", "respondus", "safe exam browser", "safeexambrowser", "examplify", "examsoft", "proctorio", "proctoru",
        "proctortrack", "honorlock", "examity", "talview", "inspera", "onvue", "guardian browser", "proctorexam"
    )

    private fun words(text: String): List<String> = text.lowercase().split(Regex("[^\\p{L}\\p{N}]+")).filter { it.isNotEmpty() }

    /** Whether [name] names a lockdown browser or a proctoring app, as whole words. */
    fun isProctoring(name: String): Boolean {
        val have = words(name)
        return PROCTORING_APPS.any { app ->
            val wanted = app.split(' ')
            have.windowed(wanted.size).any { it == wanted }
        }
    }

    /**
     * Whether [text] names a test site's host ("www.hackerrank.com/tests"), never the site's name alone, so code that
     * mentions "HackerRank" never trips it. LeetCode only at /assessment.
     */
    fun namesAssessmentHost(text: String): Boolean {
        val lower = text.lowercase()
        fun part(c: Char) = c.isLetterOrDigit() || c == '-' || c == '_'
        return ASSESSMENT_SITES.any { site ->
            val host = site.substringBefore('/')
            val path = site.substringAfter('/', "")
            var at = lower.indexOf(host)
            while (at >= 0) {
                val after = lower.substring(at + host.length)
                val clear = (at == 0 || !part(lower[at - 1])) && (after.isEmpty() || !part(after[0]))
                if (clear && (path.isEmpty() || (after.startsWith("/") && after.substring(1).startsWith(path)))) return@any true
                at = lower.indexOf(host, at + 1)
            }
            false
        }
    }

    /** A question about a test or exam page (the only text the phone reads): the look is refused. */
    fun atTest(question: String): Boolean = namesAssessmentHost(question) || isProctoring(question)

    // ---- The picture -----------------------------------------------------------------------------------------------

    /** The size a [width] × [height] picture goes out at: within the look's caps, its shape kept, never larger. */
    fun sendSize(width: Int, height: Int, closer: Boolean): Pair<Int, Int> {
        val maxW = if (closer) CLOSER_WIDTH else MAX_WIDTH
        val maxH = if (closer) CLOSER_HEIGHT else MAX_HEIGHT
        val scale = minOf(maxW.toDouble() / width.coerceAtLeast(1), maxH.toDouble() / height.coerceAtLeast(1), 1.0)
        return Math.round(width * scale).toInt().coerceAtLeast(1) to Math.round(height * scale).toInt().coerceAtLeast(1)
    }

    /**
     * A private app's picture: Android draws a window that keeps its screen private (a password manager, a banking app,
     * a private browser tab, an exam app) black in every capture. Below the status bar and above the navigation bar
     * (the middle 80%), nearly every pixel is black.
     */
    fun looksPrivate(pixels: IntArray, width: Int, height: Int): Boolean {
        if (width <= 0 || height <= 0 || pixels.size < width * height) return false
        val top = height / 10
        val bottom = height - height / 10
        var seen = 0
        var lit = 0
        val step = maxOf(1, minOf(width, height) / 200)
        var y = top
        while (y < bottom) {
            var x = 0
            while (x < width) {
                val p = pixels[y * width + x]
                val r = (p shr 16) and 0xFF
                val g = (p shr 8) and 0xFF
                val b = p and 0xFF
                seen++
                if (maxOf(r, g, b) > BLACK) lit++
                x += step
            }
            y += step
        }
        return seen > 0 && lit * 1_000 <= seen * LIT_PER_MILLE
    }

    /** A pixel this dark or darker counts as black (a captured private window is pure black). */
    private const val BLACK = 6

    /** At most this many pixels in a thousand may show something in a private app's picture. */
    private const val LIT_PER_MILLE = 2

    /** A picture as the relay gets it: the JPEG (kept in memory for Keep), its base64 and its size. */
    class Encoded(val jpeg: ByteArray, val data: String, val width: Int, val height: Int) {
        override fun toString(): String = "Encoded(${width}x$height, <${data.length} chars>)"
    }

    /**
     * [bitmap] as a JPEG within [maxChars] of base64: at the look's size and about quality 80, then less quality, then
     * smaller, until it fits; null when it never does or can't be made.
     */
    fun encode(bitmap: Bitmap, closer: Boolean, maxChars: Int = MAX_IMAGE): Encoded? {
        val (baseW, baseH) = sendSize(bitmap.width, bitmap.height, closer)
        for ((shrink, quality) in LADDER) {
            val w = (baseW * shrink).toInt().coerceAtLeast(1)
            val h = (baseH * shrink).toInt().coerceAtLeast(1)
            val scaled = if (w == bitmap.width && h == bitmap.height) bitmap else Bitmap.createScaledBitmap(bitmap, w, h, true)
            try {
                val out = ByteArrayOutputStream()
                if (!scaled.compress(Bitmap.CompressFormat.JPEG, quality, out)) return null
                val jpeg = out.toByteArray()
                val data = android.util.Base64.encodeToString(jpeg, android.util.Base64.NO_WRAP)
                if (data.length <= maxChars) return Encoded(jpeg, data, w, h)
            } finally {
                if (scaled !== bitmap) scaled.recycle()
            }
        }
        return null
    }

    private val LADDER = listOf(1.0 to 80, 1.0 to 65, 0.8 to 60, 0.64 to 50)

    // ---- Asking again ------------------------------------------------------------------------------------------------

    /** Asking again about the last look: Go deeper, or a chip that changes only what is said. */
    enum class Again(val ask: String) {
        Shorter("Say that again in one or two short sentences. Keep the same facts."),
        Detailed("Say that again in more detail: four to six spoken sentences with one example."),
        Urdu(
            "Explain this screen to me in simple Urdu so I understand it. Then give me one short English line I can say, " +
                "starting with \"Say:\"."
        ),
        Deeper("")
    }

    /** The question of [again] about the last request's [previous] question (the same picture goes with it). */
    fun againQuestion(previous: String, again: Again): String {
        if (again == Again.Deeper) return previous
        val question = if (previous.isBlank()) again.ask else "${previous.trim()}\n\n${again.ask}"
        return question.take(MAX_QUESTION)
    }

    // ---- The answer --------------------------------------------------------------------------------------------------

    /** Code that changes stored data (UPDATE, DELETE, DROP, ALTER, TRUNCATE): its check line says so. */
    fun changesData(code: String): Boolean =
        Regex("""(?i)\b(update|delete|drop|alter|truncate)\b""").containsMatchIn(code.replace(Regex("""(--|#|//)[^\n]*"""), ""))

    /** A code block's lines, cut to the first [CODE_LINES] until Show all: the lines shown and how many there are. */
    fun codeLines(code: String, all: Boolean): Pair<String, Int> {
        val lines = code.trimEnd('\n').split('\n')
        return (if (all) lines else lines.take(CODE_LINES)).joinToString("\n") to lines.size
    }

    /** What Copy puts on the clipboard: the words without their ⟦ ⟧ marks. */
    fun stripMarks(text: String): String = text.replace("⟦", "").replace("⟧", "")
}
