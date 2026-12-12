package com.echoledger.mobile.ui.v2

import android.app.Application
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.selection.toggleable
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.unit.dp
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/** The accessibility check in [BugBash] itself (FIX-06): it must catch a control TalkBack can't name, and only that. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi", application = Application::class)
class BugBashSelfTest {
    @get:Rule
    val compose = createComposeRule()

    @Test
    fun aButtonOrSwitchWithNoNameFailsTheCheck() {
        val failure = assertThrows(AssertionError::class.java) {
            BugBash(compose, listOf(1f)).run("self-nameless") {
                Column {
                    Box(Modifier.size(48.dp).clickable {})
                    Switch(checked = false, onCheckedChange = {})
                }
            }
        }
        val message = failure.message.orEmpty()
        assertTrue(message, message.contains("controls TalkBack can't name"))
        assertTrue(message, message.contains("Switch"))
        assertTrue(message, message.contains("no role"))
    }

    @Test
    fun controlsWithANameOrWordsPass() {
        BugBash(compose, listOf(1f)).run("self-named") {
            Column {
                Box(Modifier.size(48.dp).semantics { contentDescription = "Close" }.clickable {})
                Row(Modifier.size(200.dp, 48.dp).toggleable(value = false, onValueChange = {})) {
                    Text("Captions")
                    Switch(checked = false, onCheckedChange = null)
                }
                Text("Open", Modifier.size(96.dp, 48.dp).clickable {})
            }
        }
    }
}
