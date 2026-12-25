package com.echoledger.mobile.madad.call

import android.content.Context
import android.graphics.Rect
import android.os.SystemClock
import android.view.accessibility.AccessibilityWindowInfo
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import androidx.test.uiautomator.By
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.e2e.support.ScriptDriven
import com.echoledger.mobile.e2e.support.Shell
import com.echoledger.mobile.e2e.support.Ui
import com.echoledger.mobile.madad.CallPerson
import com.echoledger.mobile.madad.CallTexts
import com.echoledger.mobile.madad.keeper.KeptCall
import com.echoledger.mobile.madad.keeper.Keeper
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.keeper.ToRelay
import com.echoledger.mobile.madad.keeper.Watcher
import com.echoledger.mobile.madad.sound.SoundTap
import com.echoledger.mobile.overlay.CaptionFeed
import com.echoledger.mobile.overlay.CaptionPanel
import com.echoledger.mobile.overlay.FloatingWindow
import com.echoledger.mobile.recording.PillState
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.MutableStateFlow
import org.junit.After
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith

/**
 * "Who is this call with?" over another app on a real Android, where the system decides whose the keyboard, Back and the
 * touches are. The phone's settings stand for the call's app. It needs the library of the virtual phone
 * (services/madad-phone/build.sh --debug), so a script runs it:
 *
 *     am instrument -w -e class com.echoledger.mobile.madad.call.PickOnPhoneTest com.echoledger.mobile.debug.test/...
 *
 * Its pictures are in [PICTURES] on the phone.
 */
@ScriptDriven
@RunWith(AndroidJUnit4::class)
class PickOnPhoneTest {
    private val phone = InstrumentationRegistry.getInstrumentation()
    private val context: Context = phone.targetContext
    private val scope = CoroutineScope(Dispatchers.Main)
    private var locked = false
    private val people = CallPeople(
        object : PeopleHost {
            override suspend fun unlocked() = !locked || CallUnlock.ask(context)

            override suspend fun everybody() = NAMES.mapIndexed { i, name -> CallPerson("p_$i", name) }

            override suspend fun maybe() = WhoAnswer()

            override suspend fun add(name: String) = CallPerson("p_new", name)
        },
        scope
    )

    /** A call that hears nothing and has no relay: only its record is there. */
    private object Alone : CallParts {
        override fun record(first: Recorded, recordedMs: () -> Long, relay: ToRelay, watcher: Watcher) =
            KeptCall.start(InstrumentationRegistry.getInstrumentation().targetContext, first, recordedMs, relay, watcher)

        override fun ear(heard: Heard) = object : Ear {
            override fun captions(on: Boolean) = Unit
            override fun language() = Unit
            override fun put(stereo: ShortArray, recordedFrames: Long) = Unit
            override fun pause(on: Boolean) = Unit
            override fun mute(on: Boolean) = Unit
            override fun loudspeaker(on: Boolean) = Unit
            override fun names(input: String) = Unit
            override fun isWith(file: String?) = Unit
            override fun finish() = Unit
            override fun leave() = Unit
        }

        override fun way(call: String, tap: SoundTap, back: FromRelay): Way? = null
    }

    private lateinit var call: CheckedCall
    private lateinit var panel: CaptionPanel

    private fun word(key: String) = CallTexts.of(context).words.of(key, "en")

    @Before
    fun aCallOverTheSettings() {
        assertTrue("the virtual phone's library is not in the app", Keeper.load())
        Shell.run("appops set ${context.packageName} SYSTEM_ALERT_WINDOW allow")
        Shell.run("settings put secure show_ime_with_hard_keyboard 1")
        Shell.run("mkdir -p $PICTURES")
        // Else the pictures are black: this window is left out of them for our users.
        ShareGuard.setCaptureHidden(LiveWindow.CAPTIONS, false)
        Shell.run("am start -W -f 0x10008000 -a android.settings.SETTINGS")
        Ui.awaitCondition("the settings") { front(SETTINGS) }
        val began = SystemClock.elapsedRealtime()
        val news = object : CallNews {
            override fun withoutWords() = Unit
            override fun over() = Unit
        }
        val recorded = Recorded(false, "on", "WhatsApp", "en", "ur", null)
        call = CheckedCall(recorded, Alone, { SystemClock.elapsedRealtime() - began }, true, news)
        phone.runOnMainSync {
            panel = CaptionPanel(context, MutableStateFlow(CaptionFeed()), MutableStateFlow(PillState()), CaptionStyle(), {}, {}, {})
            panel.call = CallBubble(MutableStateFlow(call), { "en" }, {}, {}, people)
            panel.show()
        }
        Ui.awaitText(word("bar.3"))
    }

    @After
    fun close() {
        phone.runOnMainSync { panel.hide() }
        call.forget()
        Ui.device.setOrientationNatural()
        Ui.device.unfreezeRotation()
        if (locked) Shell.clearDevicePin(PIN)
    }

    private fun front(of: String) = Shell.run("dumpsys window").lineSequence().any { "mCurrentFocus=" in it && of in it }

    private fun picture(name: String) {
        Thread.sleep(700)
        Shell.run("screencap -p $PICTURES/$name.png")
    }

    private fun keyboard(): Rect? = phone.uiAutomation.windows
        .firstOrNull { it.type == AccessibilityWindowInfo.TYPE_INPUT_METHOD }
        ?.let { window -> Rect().also(window::getBoundsInScreen) }
        ?.takeIf { it.height() > 0 }

    private fun ask() {
        Ui.awaitText(word("bar.3")).click()
        Ui.awaitText(word("L.pickT"))
        Ui.awaitCondition("the window has the keyboard and Back") { front(FloatingWindow.CAPTIONS.title) }
    }

    /** What is typed and what is pressed below stands above the keyboard. */
    private fun typesAboveTheKeyboard(name: String) {
        Ui.awaitDescription(word("L.search")).click()
        Ui.awaitCondition("the keyboard") { keyboard() != null }
        Thread.sleep(700)
        val top = keyboard()!!.top
        for (what in listOf(By.desc(word("L.search")), By.text(word("L.noFile")))) {
            val place = Ui.await(what).visibleBounds
            assertTrue("$name: $what ends at ${place.bottom}, the keyboard begins at $top", place.bottom <= top && place.height() > 0)
        }
    }

    /** A touch beside the small window and Back are the call's app's: a page of it opens, and closes. */
    private fun theCallsAppIsUsable() {
        Ui.awaitCondition("the call's app has the keyboard and Back") { front(SETTINGS) }
        val rows = Ui.device.findObjects(By.res("android:id/title"))
        val row = rows.maxBy { it.visibleBounds.centerY() }
        val first = rows.minBy { it.visibleBounds.centerY() }.text
        Ui.device.click(row.visibleBounds.centerX(), row.visibleBounds.centerY())
        Ui.awaitTextGone(first)
        Ui.device.pressBack()
        Ui.awaitText(first)
    }

    @Test
    fun theKeyboardAndBackAreTheWindowsOnlyWhileItAsks() {
        picture("1-call")
        theCallsAppIsUsable()

        ask()
        Ui.awaitText(NAMES[0])
        picture("2-asks")
        typesAboveTheKeyboard("upright")
        Shell.typeText("noor")
        Ui.awaitTextGone(NAMES[0])
        Ui.awaitText(NOOR)
        picture("3-typed")

        // The first Back is the keyboard's, the next one the question's.
        Ui.device.pressBack()
        Ui.awaitCondition("the keyboard goes") { keyboard() == null }
        assertTrue("the question stays", people.now.value.open)
        Ui.device.pressBack()
        Ui.awaitTextGone(word("L.pickT"))
        assertFalse(people.now.value.open)
        theCallsAppIsUsable()

        ask()
        Ui.awaitText(NOOR).click()
        Ui.awaitTextGone(word("L.pickT"))
        Ui.awaitText(NOOR)
        picture("4-picked")
        theCallsAppIsUsable()
    }

    @Test
    fun itAsksOnAPhoneThatLiesOnItsSideToo() {
        Ui.device.setOrientationLeft()
        ask()
        Ui.awaitText(NAMES[0])
        picture("5-side")
        Ui.awaitDescription(word("L.search")).click()
        Ui.awaitCondition("the keyboard") { keyboard() != null }
        Shell.typeText("noor")
        picture("6-side-typed")
        val place = Ui.awaitDescription(word("L.search")).visibleBounds
        assertTrue("$place", place.bottom <= keyboard()!!.top && place.height() > 0)
        // It is closed under somebody's hands: nothing of the keyboard stays with it.
        phone.runOnMainSync { panel.hide() }
        Ui.awaitCondition("the call's app again") { front(SETTINGS) && keyboard() == null }
        assertFalse(people.now.value.open)
    }

    @Test
    fun theAppLockIsAskedBeforeAnyNameStandsThere() {
        Shell.setDevicePin(PIN)
        locked = true
        Ui.awaitText(word("bar.3")).click()
        Ui.awaitText(UNLOCK)
        picture("7-lock")
        assertFalse("a name before the lock is open", Ui.has(NAMES[0]) || people.now.value.open)
        repeat(3) {
            if (Ui.has(UNLOCK)) Ui.device.pressBack()
            Thread.sleep(800)
        }
        Ui.awaitCondition("the call's app again") { front(SETTINGS) }
        assertFalse("not unlocked", Ui.has(NAMES[0]) || people.now.value.open)

        Ui.awaitText(word("bar.3")).click()
        Ui.awaitText(UNLOCK)
        Thread.sleep(800)
        Shell.typeText(PIN)
        Shell.keyEvent("KEYCODE_ENTER")
        Ui.awaitText(NAMES[0])
        picture("8-unlocked")
        Ui.device.pressBack()
        Ui.awaitTextGone(NAMES[0])
        theCallsAppIsUsable()
    }

    private companion object {
        const val PICTURES = "/data/local/tmp/pick"
        const val SETTINGS = "com.android.settings"
        const val UNLOCK = "Unlock EchoLedger"
        const val PIN = "2468"
        const val NOOR = "Noor Trading"
        val NAMES = listOf("Harbor Foods", "Palm Studio", NOOR, "Blue Door", "Cedar Design", "North Gate", "Olive Print", "Stone Garden")
    }
}
