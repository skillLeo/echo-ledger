package com.echoledger.mobile.notify

import android.view.View
import android.view.ViewGroup
import android.widget.FrameLayout
import android.widget.TextView
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.assist.AssistQuickStart
import com.echoledger.mobile.assist.AssistQuickStart.NoticeAction
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.shortcuts.AppShortcuts
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.RuntimeEnvironment
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import org.robolectric.shadows.ShadowSettings

/**
 * The recording notification's one Call Assistant action (V23-10), by the state: Get help on this call while no
 * session runs, Show Call Assistant card while one does, none for a voice note or without card v2; on its
 * own row, so the four buttons never move. Pictures in docs/design/screens/phone/v23-10.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class AssistNoticeActionTest : AppTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/v23-10")

    private val on = AppSettings(uiFlags = mapOf(UiFlags.CARD_V2 to true, UiFlags.LIVE_ASSIST to true))

    @Test
    fun `the action follows the state`() {
        assertEquals(NoticeAction.GetHelp, AssistQuickStart.noticeAction(on, voiceNote = false, running = false))
        assertEquals(NoticeAction.ShowCard, AssistQuickStart.noticeAction(on, voiceNote = false, running = true))
        assertNull("none for a voice note", AssistQuickStart.noticeAction(on, voiceNote = true, running = false))
        assertNull(
            "none while the server turns card v2 off",
            AssistQuickStart.noticeAction(AppSettings(uiFlags = mapOf(UiFlags.CARD_V2 to false, UiFlags.LIVE_ASSIST to true)), false, false)
        )
        // Card v2 is the card from launch: before the server's flags come (or from one that doesn't send it), it is on.
        assertEquals(
            NoticeAction.GetHelp,
            AssistQuickStart.noticeAction(AppSettings(uiFlags = mapOf(UiFlags.LIVE_ASSIST to true)), false, false)
        )
        assertNull(
            "none without the Assistant",
            AssistQuickStart.noticeAction(AppSettings(uiFlags = mapOf(UiFlags.CARD_V2 to true)), false, false)
        )
    }

    /** A second tap on Get help on this call while its start is on the way does nothing; once it is done, a tap starts. */
    @Test
    fun `a start runs one at a time`() {
        val once = AssistQuickStart.OneAtATime()
        val scope = kotlinx.coroutines.CoroutineScope(kotlinx.coroutines.Dispatchers.Unconfined)
        val gate = kotlinx.coroutines.CompletableDeferred<Unit>()
        var started = 0
        assertEquals(
            true,
            once.run(scope) {
                started++
                gate.await()
            }
        )
        assertEquals(false, once.run(scope) { started++ })
        assertEquals(1, started)
        gate.complete(Unit)
        assertEquals(true, once.run(scope) { started++ })
        assertEquals(2, started)
    }

    private fun drawn(action: NoticeAction?): View {
        val n = Notifications.recording(app, "Recording call with Omar", "Both sides recorded", call = true, assist = action)
        val activity = buildActivity(androidx.activity.ComponentActivity::class.java).setup().get()
        val parent = FrameLayout(activity)
        val view = n.bigContentView.apply(activity, parent)
        val density = app.resources.displayMetrics.density
        val width = (360 * density).toInt()
        parent.addView(view, ViewGroup.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT))
        parent.setBackgroundColor(if (night()) 0xFF1F1F1F.toInt() else 0xFFFFFFFF.toInt())
        val margin = (16 * density).toInt()
        parent.setPadding(margin, margin / 2, margin, margin / 2)
        parent.measure(
            View.MeasureSpec.makeMeasureSpec(width, View.MeasureSpec.EXACTLY),
            View.MeasureSpec.makeMeasureSpec(0, View.MeasureSpec.UNSPECIFIED)
        )
        val height = parent.measuredHeight
        activity.setContentView(parent, ViewGroup.LayoutParams(width, height))
        parent.measure(
            View.MeasureSpec.makeMeasureSpec(width, View.MeasureSpec.EXACTLY),
            View.MeasureSpec.makeMeasureSpec(height, View.MeasureSpec.EXACTLY)
        )
        parent.layout(0, 0, width, height)
        return parent
    }

    private fun night() = app.resources.configuration.uiMode and android.content.res.Configuration.UI_MODE_NIGHT_MASK ==
        android.content.res.Configuration.UI_MODE_NIGHT_YES

    private fun top(view: View, id: Int) = IntArray(2).also { view.findViewById<View>(id).getLocationInWindow(it) }[1]

    @Test
    fun `the notification shows the action on its own row, and none leaves the buttons where they were`() {
        val none = drawn(null)
        assertEquals(View.GONE, none.findViewById<View>(R.id.rec_assist).visibility)
        val pauseAt = top(none, R.id.rec_pause)

        val help = drawn(NoticeAction.GetHelp)
        val helpButton = help.findViewById<TextView>(R.id.rec_assist)
        assertEquals(View.VISIBLE, helpButton.visibility)
        assertEquals("Get help on this call", helpButton.text.toString())
        assertEquals("the four buttons stay put", pauseAt, top(help, R.id.rec_pause))
        assertTrue("its own row, under the buttons", top(help, R.id.rec_assist) > top(help, R.id.rec_stop))
        assertTrue(helpButton.height >= (48 * app.resources.displayMetrics.density).toInt())

        assertEquals("Show Call Assistant card", drawn(NoticeAction.ShowCard).findViewById<TextView>(R.id.rec_assist).text.toString())
    }

    @Test
    fun `in urdu the action says it in urdu`() {
        runBlocking { app.graph.settings.update { it.copy(appLanguage = "ur") } }
        pumpUntil("Urdu") { app.graph.liveSettings.value?.appLanguage == "ur" }
        assertEquals(
            "${NoticeWords.RLM}اس کال میں مدد لیں",
            drawn(NoticeAction.GetHelp).findViewById<TextView>(R.id.rec_assist).text.toString()
        )
        assertEquals(
            "${NoticeWords.RLM}کال اسسٹنٹ کارڈ دکھائیں",
            drawn(NoticeAction.ShowCard).findViewById<TextView>(R.id.rec_assist).text.toString()
        )
    }

    /** Over the call when the card may show there; else the Assistant page, where the person allows it. */
    @Test
    fun `the action starts over the call with the card allowed, else opens the assistant page`() {
        ShadowSettings.setCanDrawOverlays(true)
        val service = shadowOf(Notifications.assistAction(app))
        assertTrue(service.isServiceIntent || service.isForegroundServiceIntent)
        assertEquals(RecordingService.ACTION_ASSIST, service.savedIntent.action)

        ShadowSettings.setCanDrawOverlays(false)
        val page = shadowOf(Notifications.assistAction(app))
        assertTrue(page.isActivityIntent)
        assertEquals(MainActivity::class.java.name, page.savedIntent.component?.className)
        assertEquals(AppShortcuts.OPEN_ASSIST, page.savedIntent.getStringExtra(MainActivity.EXTRA_OPEN))
    }

    /** What stopped a start from the notification is said (in a toast), in the app's language. */
    @Test
    fun `a start that did not happen says why`() {
        val en = AppWords.resources(app, "en")
        assertNull(AssistQuickStart.failureWords(en, AssistHub.Start.Started(org.mockito.kotlin.mock())))
        assertEquals(
            "Call Assistant is already on for this account. End that session to start here.",
            AssistQuickStart.failureWords(en, AssistHub.Start.Busy)
        )
        assertEquals(
            en.getString(R.string.v2_assist_offline),
            AssistQuickStart.failureWords(en, AssistHub.Start.Failed(com.echoledger.mobile.core.Problems.OFFLINE))
        )
        assertEquals("Not on your plan.", AssistQuickStart.failureWords(en, AssistHub.Start.Refused("Not on your plan.")))
        val ur = AppWords.resources(app, "ur")
        assertTrue(AssistQuickStart.failureWords(ur, AssistHub.Start.NoRecording)!!.any { it in '\u0600'..'\u06FF' })
    }

    @Test
    fun pictures() {
        for (language in listOf("en", "ur")) {
            runBlocking { app.graph.settings.update { it.copy(appLanguage = language) } }
            pumpUntil(language) { app.graph.liveSettings.value?.appLanguage == language }
            for (dark in listOf(false, true)) {
                RuntimeEnvironment.setQualifiers(if (dark) "+night" else "+notnight")
                val look = if (dark) "dark" else "light"
                drawn(NoticeAction.GetHelp).captureRoboImage(File(out, "notification-get-help-$language-$look.png"))
                drawn(NoticeAction.ShowCard).captureRoboImage(File(out, "notification-show-card-$language-$look.png"))
            }
        }
    }
}
