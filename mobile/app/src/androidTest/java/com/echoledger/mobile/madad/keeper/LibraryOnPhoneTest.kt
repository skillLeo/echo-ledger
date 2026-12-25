package com.echoledger.mobile.madad.keeper

import android.content.Context
import android.os.ParcelFileDescriptor
import android.os.SystemClock
import android.system.Os
import android.system.OsConstants
import android.util.Log
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import com.echoledger.mobile.e2e.support.ScriptDriven
import java.io.File
import java.io.FileDescriptor
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Test
import org.junit.runner.RunWith

/**
 * The library in the app on a real Android, when it goes wrong. The second fault ends the app, so a script drives this
 * class in three runs (madad-phone.yml, "On the virtual phone"), each in a process of its own:
 *
 *     am instrument -w -e phase fault -e class ...LibraryOnPhoneTest com.echoledger.mobile.debug.test/...
 *     (the script looks for [SAID] in the phone's whole log: it must not be there)
 *     am instrument -w -e phase crash ...   (the app ends in the middle of the call)
 *     am instrument -w -e phase after ...
 */
@ScriptDriven
@RunWith(AndroidJUnit4::class)
class LibraryOnPhoneTest {
    private val context: Context = InstrumentationRegistry.getInstrumentation().targetContext
    private val messages = LinkedBlockingQueue<JsonObject>()
    private var call: KeptCall? = null

    /** A record that breaks where the words say so. */
    private class Breaks(private val keeper: Keeper, private val ends: Boolean) : CallRecord by keeper {
        override fun app(at: CallTime, input: String): KeeperAnswer = if (SAID !in input) {
            keeper.app(at, input)
        } else {
            KeeperAnswer.read(KeeperLibrary.breakDown(keeper.handle, input.encodeToByteArray(), ends))
        }
    }

    private fun phase(name: String) =
        assumeTrue("run by the script with phase=$name", InstrumentationRegistry.getArguments().getString("phase") == name)

    private fun start(rules: () -> CallRecord): KeptCall {
        val recorded = Recorded(paused = false, captions = "on", app = "WhatsApp", reads = "ur", speaks = "en", with = null)
        val began = SystemClock.elapsedRealtime()
        return KeptCall.start(context, recorded, { SystemClock.elapsedRealtime() - began }, { _, _, _ -> true }, rules).also {
            call = it
            it.follow({ message -> messages.add(Json.parseToJsonElement(message.json).jsonObject) }, from = 1)
        }
    }

    private fun next(type: String): JsonObject {
        while (true) {
            val message = messages.poll(10, TimeUnit.SECONDS)
            assertNotNull("no $type in ten seconds", message)
            if (message!!.text("type") == type) return message
        }
    }

    private fun JsonObject.text(name: String) = getValue(name).jsonPrimitive.content

    private fun line(number: Long, text: String) =
        """{"in":"end","data":{"side":"them","ear_line":$number,"start_ms":100,"end_ms":900,"text":"$text","lang":"en"}}"""

    @After
    fun close() {
        call?.forget()
        call?.join(5_000)
    }

    @Test
    fun fault_theCallBeginsAgainAndTheWordsStayInside() {
        phase("fault")
        // A library writes past Android's log: what it says there is caught here.
        val file = File(context.cacheDir, "said-by-the-library")
        val out = ParcelFileDescriptor.open(file, ParcelFileDescriptor.parseMode("rwt"))
        val before = mapOf(OsConstants.STDOUT_FILENO to Os.dup(FileDescriptor.out), OsConstants.STDERR_FILENO to Os.dup(FileDescriptor.err))
        before.keys.forEach { Os.dup2(out.fileDescriptor, it) }
        try {
            val call = start { Breaks(Keeper(), ends = false) }
            val first = next("call.state")
            call.heard(1, line(1, "Good morning."))
            assertEquals(first.text("call"), next("line.final").text("call"))
            call.heard(2, line(2, SAID))
            val again = next("call.state")
            assertNotEquals("a new call", first.text("call"), again.text("call"))
            assertEquals("1", again.text("seq"))
            call.heard(3, line(3, "I can pay fifteen percent first."))
            assertEquals(again.text("call"), next("line.final").text("call"))
        } finally {
            before.forEach { (number, was) -> Os.dup2(was, number) }
        }
        assertEquals("", file.readText())
        file.delete()
    }

    @Test
    fun crash_theLibraryEndsTheApp() {
        phase("crash")
        val call = start { Breaks(Keeper(), ends = true) }
        assertEquals("on", next("call.state").getValue("data").jsonObject.text("checks"))
        assertTrue("the library is loaded", loaded())
        call.heard(1, line(1, SAID))
        Thread.sleep(20_000)
        error("the app is still there")
    }

    @Test
    fun after_theNextCallRunsWithoutTheLibrary() {
        phase("after")
        val call = start { error("the library may not work in this call") }
        val state = next("call.state").getValue("data").jsonObject
        assertEquals("paused", state.text("checks"))
        assertEquals("on", state.text("captions"))
        assertEquals("live", state.text("state"))
        call.ended(2_000)
        assertEquals("after", next("call.state").getValue("data").jsonObject.text("state"))
        assertFalse("the library is not loaded", loaded())
        Log.i("LibraryOnPhone", "the call ran without the library")
    }

    /** Asks it for something that does nothing. The phone's list of loaded files only names the app: the library is read out of it. */
    private fun loaded() = try {
        KeeperLibrary.close(0)
        true
    } catch (missing: LinkageError) {
        false
    }

    private companion object {
        /** Nowhere else in the app: the phone's log is searched for it. */
        const val SAID = "seven camels for the blue door"
    }
}
