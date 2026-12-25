package com.echoledger.mobile.madad

import android.app.Application
import android.os.HandlerThread
import java.time.Duration
import java.util.Collections
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/** The way of the messages to the screen: in their order, on a thread of their own, and never more paints than a calm screen has. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class CallFeedTest {
    /** What was asked for, with the thread that asked. */
    private val asked = Collections.synchronizedList(ArrayList<Pair<Int?, String>>())
    private val before = threads()
    private val feed = CallFeed(needs = { asked += it to Thread.currentThread().name })
    private val thread = (threads() - before).single()
    private val story = SavedCall.messages("ur")

    private fun threads() = Thread.getAllStackTraces().keys.filterIsInstance<HandlerThread>().filter { it.name == "call-screen" }.toSet()

    private fun pass(ms: Long) = shadowOf(thread.looper).idleFor(Duration.ofMillis(ms))

    @After
    fun close() = feed.close()

    @Test
    fun `the screen gets the call as it stands in the end, however fast the messages come`() {
        story.forEach(feed::take)
        pass(200)
        val end = SavedCall.at("ur", Long.MAX_VALUE)
        val now = feed.now.value
        assertTrue(end.lines.size > 20)
        assertEquals(end.lines.map { it.line }, now.lines.map { it.line })
        assertEquals(listOf(end.state, end.card, end.say, end.agreed), listOf(now.state, now.card, now.say, now.agreed))
        assertTrue("nothing was missing", asked.isEmpty())
    }

    @Test
    fun `a flood of messages paints twelve times a second at most`() {
        val paints = Collections.synchronizedList(ArrayList<CallNow>())
        val watching = CoroutineScope(Dispatchers.Unconfined)
        watching.launch { feed.now.collect { paints += it } }
        paints.clear()
        for (message in story.take(100)) {
            feed.take(message)
            pass(10)
        }
        watching.cancel()
        assertTrue("${paints.size} paints in a second", paints.size in 2..12)
    }

    @Test
    fun `a message that is missing is asked for once, and not on the thread of the screen`() {
        feed.take(story[0])
        feed.take(story[2])
        feed.take(story[3])
        pass(0)
        assertEquals(listOf(2 to "call-screen"), asked.toList())
        story.drop(1).take(3).forEach(feed::take)
        pass(100)
        assertEquals("only once", 1, asked.size)
        feed.again { asked += it to Thread.currentThread().name }
        pass(0)
        assertEquals("and after a break from the next one on", 5 to "call-screen", asked.last())
    }

    @Test
    fun `a message after the end is let go`() {
        feed.take(story[0])
        pass(100)
        val last = feed.now.value
        feed.close()
        thread.join(5_000)
        story.drop(1).forEach(feed::take)
        assertEquals(last, feed.now.value)
    }
}
