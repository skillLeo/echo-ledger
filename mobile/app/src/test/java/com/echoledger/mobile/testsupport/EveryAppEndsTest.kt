package com.echoledger.mobile.testsupport

import java.io.File
import kotlinx.coroutines.isActive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.Description
import org.junit.runner.RunWith
import org.junit.runners.model.Statement
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** No test leaves the app running for the tests after it in the same process. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class EveryAppEndsTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    @Test
    fun theAppEndsWithTheTestAlsoWhenTheTestFails() {
        val works = app().graph.scope
        assertTrue(works.isActive)
        val fails = object : Statement() {
            override fun evaluate() = error("a test that fails")
        }
        runCatching { EndsTheApp().apply(fails, Description.EMPTY).evaluate() }
        assertFalse(works.isActive)
    }

    @Test
    fun eachClassThatRunsInTheRealAppEndsIt() {
        val files = listOf("src/test", "src/testFull", "src/testPlay").flatMap { File(it).walk().filter { f -> f.extension == "kt" } }
        val starts = Regex(
            """@RunWith\(\w*RobolectricTestRunner::class\)(.*?)\bclass (\w+)(.*?)(?=\n@RunWith|\z)""",
            RegexOption.DOT_MATCHES_ALL
        )
        val classes = files.flatMap { starts.findAll(it.readText()).toList() }
        assertTrue("the classes are found: ${classes.size}", classes.size > 100)
        val open = classes.filterNot {
            val (head, name, body) = it.destructured
            name == "AppTest" || "application = Application::class" in head || "= EndsTheApp()" in body
        }
        assertEquals("these need EndsTheApp, or the plain Application", emptyList<String>(), open.map { it.groupValues[2] })
    }
}
