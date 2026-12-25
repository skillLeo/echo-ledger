package com.echoledger.mobile.ui

import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Before
import org.junit.Test

/**
 * BW-111: a page left while it loads or saves says nothing. Its job is stopped, and that stop was caught as a failure: the
 * person read "The coroutine scope left the composition", or that something could not be saved.
 */
class LeftPageTest : AppTest() {
    private lateinit var vm: MainViewModel

    @Before
    fun setUp() {
        vm = MainViewModel(app).clearedAfterTest()
        runBlocking { app.pairLocally(server) }
    }

    /** Runs [call] as a page does, leaves the page while the server still works on [path], and lets the server answer. */
    private fun leaveDuring(method: String, path: String, answer: String, call: suspend () -> Unit) {
        val asked = CountDownLatch(1)
        val answered = CountDownLatch(1)
        server.on(method, path) {
            asked.countDown()
            answered.await(10, TimeUnit.SECONDS)
            FakeServer.json(200, answer)
        }
        val page = Job()
        val load = CoroutineScope(Dispatchers.Default + page).launch { call() }
        pumpUntil("the request to $path") { asked.count == 0L }
        page.cancel(CancellationException("The coroutine scope left the composition"))
        answered.countDown()
        pumpUntil("the page's job to end") { load.isCompleted }
    }

    @Test
    fun `a page left while it loads says nothing`() {
        leaveDuring("GET", "/api/clients/c1/shares", """{"data":[]}""") { vm.projectShares("c1") }
        assertNull(vm.message.value)
    }

    @Test
    fun `a page left while it saves or makes a file says nothing`() {
        leaveDuring("DELETE", "/api/shares/l1", "{}") { vm.revokeShare("l1") }
        assertNull("a link turned off", vm.message.value)
        leaveDuring("GET", "/api/transcripts/t1/export", "text") { vm.export("t1", "txt") }
        assertNull("an export", vm.message.value)
    }

    @Test
    fun `a page that is still open says what went wrong, never a connection's own words`() {
        server.on("GET", "/api/clients/c1/shares", FakeServer.json(403, """{"message":"Only an admin can see these links."}"""))
        runBlocking { vm.projectShares("c1") }
        assertEquals("Only an admin can see these links.", vm.message.value)
        server.close()
        runBlocking { vm.projectShares("c1") }
        assertEquals(Problems.OFFLINE, vm.message.value)
    }
}
