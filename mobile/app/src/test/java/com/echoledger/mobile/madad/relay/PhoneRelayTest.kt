package com.echoledger.mobile.madad.relay

import android.net.ConnectivityManager
import android.net.Network
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.testsupport.EndsTheApp
import java.util.concurrent.CopyOnWriteArrayList
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.shadows.ShadowLog
import org.robolectric.shadows.ShadowNetwork

/** The parts of the connection that ask Android something: the network of now, and the log. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class PhoneRelayTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val app = ApplicationProvider.getApplicationContext<android.app.Application>()
    private val manager = shadowOf(app.getSystemService(ConnectivityManager::class.java))

    @Test
    fun `another network is told once, the one of the start is not`() {
        var told = 0
        val watch = PhoneNetworks(app).watch { told++ }
        val callback = manager.networkCallbacks.single()
        val wifi = app.getSystemService(ConnectivityManager::class.java).activeNetwork!!
        val mobile: Network = ShadowNetwork.newInstance(77)
        callback.onAvailable(wifi)
        callback.onAvailable(wifi)
        assertEquals("the network of now", 0, told)
        callback.onLost(wifi)
        assertEquals("no network is no new network", 0, told)
        callback.onAvailable(mobile)
        assertEquals(1, told)

        watch.close()
        assertTrue("nobody listens any more", manager.networkCallbacks.isEmpty())
    }

    @Test
    fun `no ticket, no address and no word of the call is in the log`() {
        val relay = PretendRelay()
        val talk = PretendTalk().apply { failsOn = "marked words" }
        val news = CopyOnWriteArrayList<CallNews>()
        var asked = 0
        val ticket = TicketAnswer.Here(CallTicket(relay.url, "marked-ticket", 900_000, emptyList()))
        val call = CallRelay(
            tickets = { if (asked++ == 0) error("marked question") else ticket },
            talk = talk,
            sound = PretendSound(),
            networks = PhoneNetworks(app),
            policy = CallPolicy(backoffMs = listOf(10)),
            clock = { System.nanoTime() / 1_000_000 },
            awake = { System.nanoTime() / 1_000_000 }
        ) { news += it }
        try {
            call.start()
            waitFor { relay.connections.size == 1 && talk.readies == 1 }
            relay.connections[0].socket!!.send("""{"type":"result","text":"marked words"}""")
            waitFor { news.lastOrNull() is CallNews.Ended }
        } finally {
            call.leave()
            relay.close()
        }
        assertEquals(CallNews.Ended(CallEnd.Broken), news.last())
        val log = ShadowLog.getLogs().joinToString("\n") { "${it.tag} ${it.msg} ${it.throwable?.stackTraceToString()}" }
        assertTrue("the fault itself is in it", "the connection failed: IllegalStateException" in log)
        for (word in listOf("marked", "localhost", "/v1/call")) assertFalse(word, word in log)
    }

    private fun waitFor(check: () -> Boolean) {
        val until = System.nanoTime() + 10_000_000_000
        while (!check()) {
            check(System.nanoTime() < until) { "timed out waiting" }
            Thread.sleep(5)
        }
    }
}
