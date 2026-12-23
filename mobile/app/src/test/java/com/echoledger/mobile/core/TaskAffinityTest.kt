package com.echoledger.mobile.core

import java.io.File
import javax.xml.parsers.DocumentBuilderFactory
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.w3c.dom.Element

/**
 * No other app's screen can be placed in EchoLedger's task (task hijacking): the launcher activity, which keeps one task
 * of its own (singleTask), and every activity that starts a task of its own have no task affinity. The share targets are
 * the one other kind another app may open: they run in the sharing app's own task (standard launch), never in EchoLedger's,
 * and stay out of Recents.
 */
class TaskAffinityTest {
    private val android = "http://schemas.android.com/apk/res/android"

    private val activities: List<Element> by lazy {
        val factory = DocumentBuilderFactory.newInstance().apply { isNamespaceAware = true }
        val document = factory.newDocumentBuilder().parse(File("src/main/AndroidManifest.xml"))
        val nodes = document.getElementsByTagName("activity")
        (0 until nodes.length).map { nodes.item(it) as Element }
    }

    private fun Element.attr(name: String): String? = if (hasAttributeNS(android, name)) getAttributeNS(android, name) else null

    @Test
    fun `the launcher activity and every activity with a task of its own have no task affinity`() {
        val main = activities.single { it.attr("name") == ".MainActivity" }
        assertEquals("singleTask", main.attr("launchMode"))
        assertEquals("MainActivity", "", main.attr("taskAffinity"))
        activities.filter { it.attr("launchMode") in setOf("singleTask", "singleInstance", "singleInstancePerTask") }.forEach {
            assertEquals(it.attr("name"), "", it.attr("taskAffinity"))
        }
    }

    @Test
    fun `every activity another app may open has no task affinity, or is a share target in the sharing app's task`() {
        val exported = activities.filter { it.attr("exported") == "true" }
        assertTrue(exported.isNotEmpty())
        exported.forEach {
            val name = it.attr("name")
            val standard = it.attr("launchMode") == null
            val shareTarget = standard && it.attr("excludeFromRecents") == "true" && name.orEmpty().startsWith(".share.")
            assertTrue("$name: no task affinity, or a share target", it.attr("taskAffinity") == "" || shareTarget)
        }
    }
}
