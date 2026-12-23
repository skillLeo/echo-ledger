package com.echoledger.mobile.ui

import android.app.DatePickerDialog
import android.app.TimePickerDialog
import android.content.DialogInterface
import android.view.View
import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.platform.ViewRootForTest
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.window.PopupPositionProvider
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.design.AlertDialog
import com.echoledger.mobile.ui.design.DatePickerDialog
import com.echoledger.mobile.ui.design.Dialog
import com.echoledger.mobile.ui.design.DropdownMenu
import com.echoledger.mobile.ui.design.ModalBottomSheet
import com.echoledger.mobile.ui.design.Popup
import com.echoledger.mobile.ui.v2.assistant.pickDateAndTime
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import java.util.Calendar
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotSame
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.shadows.ShadowDialog

/**
 * Dialogs, sheets, menus and pop-ups open windows of their own, which the screen's refusal of taps through another
 * app's window doesn't reach (ObscuredTouchesTest): each of the app's drops them in its own window, and the app opens
 * no other kind.
 */
@OptIn(ExperimentalMaterial3Api::class)
class ObscuredWindowsTest : ScreenTest() {
    private val atTheTop = object : PopupPositionProvider {
        override fun calculatePosition(
            anchorBounds: IntRect,
            windowSize: IntSize,
            layoutDirection: LayoutDirection,
            popupContentSize: IntSize
        ) = IntOffset.Zero
    }

    @Composable
    private fun V2(content: @Composable () -> Unit) = EchoV2Theme(darkTheme = false, language = EchoLanguage.English, content = content)

    /** The root view of the window [words] are drawn in. */
    private fun windowRootOf(words: String): View =
        (compose.onAllNodes(hasText(words)).onFirst().fetchSemanticsNode().root as ViewRootForTest).view.rootView

    /** Shows [window] over a page: its own window (where [words] are), not the page's, drops taps through another app's. */
    private fun assertOwnWindowDropsObscuredTaps(words: String, window: @Composable () -> Unit) {
        show {
            Text("Recordings")
            window()
        }
        val root = windowRootOf(words)
        assertNotSame("drawn in a window of its own", windowRootOf("Recordings"), root)
        assertDropsObscuredTaps(root)
    }

    @Test
    fun `the v2 dialog drops taps through another app's window in its own window`() =
        assertOwnWindowDropsObscuredTaps("Delete this recording?") {
            V2 { EchoDialog("Delete this recording?", "It stays in Trash for 30 days.", "Delete", {}, "Cancel", {}, destructive = true) }
        }

    @Test
    fun `the v2 sheet drops them in its own window`() = assertOwnWindowDropsObscuredTaps("Link to the transcript") {
        V2 { EchoBottomSheet(onDismiss = {}, title = "Share") { Text("Link to the transcript") } }
    }

    @Test
    fun `an alert drops them in its own window`() = assertOwnWindowDropsObscuredTaps("Sign out everywhere?") {
        AlertDialog(onDismissRequest = {}, confirmButton = { Text("Sign out") }, title = { Text("Sign out everywhere?") })
    }

    @Test
    fun `a sheet drops them in its own window`() = assertOwnWindowDropsObscuredTaps("Import a recording") {
        ModalBottomSheet(onDismissRequest = {}) { Text("Import a recording") }
    }

    @Test
    fun `a dialog drops them in its own window`() = assertOwnWindowDropsObscuredTaps("The full picture") {
        Dialog(onDismissRequest = {}) { Text("The full picture") }
    }

    @Test
    fun `a menu drops them in its own window`() = assertOwnWindowDropsObscuredTaps("Move to trash") {
        Box { DropdownMenu(expanded = true, onDismissRequest = {}) { DropdownMenuItem(text = { Text("Move to trash") }, onClick = {}) } }
    }

    @Test
    fun `a pop-up drops them in its own window`() = assertOwnWindowDropsObscuredTaps("Your account is here") {
        Popup(atTheTop) { Text("Your account is here") }
    }

    @Test
    fun `a date picker drops them in its own window`() = assertOwnWindowDropsObscuredTaps("Pick a day") {
        DatePickerDialog(onDismissRequest = {}, confirmButton = { Text("Save") }) { Text("Pick a day") }
    }

    @Test
    fun `one of the app's own dialogs drops them in its own window`() = assertOwnWindowDropsObscuredTaps("Cancel this request?") {
        CancelRequestDialog(onKeep = {}, onCancel = {})
    }

    @Test
    fun `the system's date and time pickers drop them too and still give the moment chosen`() {
        val activity = buildActivity(ComponentActivity::class.java).setup().get()
        val at = Calendar.getInstance().apply { add(Calendar.DAY_OF_MONTH, 1) }
        var picked: Long? = null
        pickDateAndTime(activity, at) { picked = it }
        val day = ShadowDialog.getLatestDialog() as DatePickerDialog
        assertDropsObscuredTaps(day.window!!.decorView)
        day.onClick(day, DialogInterface.BUTTON_POSITIVE)
        val time = ShadowDialog.getLatestDialog() as TimePickerDialog
        assertNotSame(day, time)
        assertDropsObscuredTaps(time.window!!.decorView)
        time.onClick(time, DialogInterface.BUTTON_POSITIVE)
        val minute = (at.clone() as Calendar).apply {
            set(Calendar.SECOND, 0)
            set(Calendar.MILLISECOND, 0)
        }
        assertEquals(minute.timeInMillis, picked)
    }

    @Test
    fun `the check catches a window opened past the guarded ones`() {
        val planted = """
            import androidx.compose.material3.AlertDialog
            import androidx.compose.ui.window.Popup
            androidx.compose.material3.ModalBottomSheet(onDismissRequest = {}) {}
                androidx.compose.ui.window.Dialog(onDismissRequest = {}) {}
            import androidx.compose.material3.DropdownMenu as Menu
            import androidx.compose.ui.window.DialogProperties
            import androidx.compose.ui.window.PopupProperties
            import androidx.compose.material3.DropdownMenuItem
            import androidx.compose.material3.ModalBottomSheetDefaults
            import com.echoledger.mobile.ui.design.DropdownMenu
            // androidx.compose.material3.AlertDialog in a comment
             * androidx.compose.ui.window.Dialog in a doc comment
        """.trimIndent()
        assertEquals(listOf("1", "2", "3", "4", "5"), unguardedWindows(planted).map { it.substringBefore(':') })
        val platform = "import android.app.TimePickerDialog\nTimePickerDialog(context, set, 9, 30, true).show()"
        assertEquals(1, unguardedWindows(platform).size)
        assertEquals(emptyList<String>(), unguardedWindows(platform.replace(".show()", ".showRefusingObscuredTouches()")))
    }

    @Test
    fun `every dialog, sheet, menu and pop-up of the app is a guarded one`() {
        val files = listOf("src/main/java", "src/debug/java", "src/full/java", "src/play/java").map(::File).filter { it.isDirectory }
            .flatMap { root -> root.walkTopDown().filter { it.isFile && it.extension == "kt" }.toList() }
        assertTrue("no sources found from ${File(".").absolutePath}", files.size > 100)
        val problems = files.filterNot { it.invariantSeparatorsPath.endsWith("ui/design/Dialogs.kt") }
            .flatMap { f -> unguardedWindows(f.readText()).map { "${f.path}:$it" } }
        assertTrue(problems.joinToString("\n"), problems.isEmpty())
    }
}

/** Compose's and Material's window openers, which ui/design/Dialogs.kt wraps. */
private val opener = Regex(
    """\bandroidx\.compose\.(?:material3\.(?:AlertDialog|BasicAlertDialog|ModalBottomSheet|DropdownMenu""" +
        """|DatePickerDialog|TimePickerDialog)|ui\.window\.(?:Dialog|Popup))\b"""
)

/** The platform's dialogs; each is shown with showRefusingObscuredTouches(). */
private val platformDialog =
    Regex("""\b(?:android\.app|androidx\.appcompat\.app)\.(?:Dialog|AlertDialog|DatePickerDialog|TimePickerDialog|ProgressDialog)\b""")
private val madeDialog = Regex("""\b(?:DatePickerDialog|TimePickerDialog|ProgressDialog|AlertDialog\.Builder)\(""")
private val guardedShow = Regex("""\.showRefusingObscuredTouches\(\)""")

/** The windows [source] opens that may take taps through another app's window, as "line: what". */
private fun unguardedWindows(source: String): List<String> {
    val code = source.lines().map { line ->
        line.substringBefore("//").trimStart().let { if (it.startsWith("*") || it.startsWith("/*")) "" else it }
    }
    val found = code.mapIndexedNotNull { i, line -> opener.find(line)?.let { "${i + 1}: ${it.value}" } }
    val all = code.joinToString("\n")
    if (!platformDialog.containsMatchIn(all)) return found
    val made = madeDialog.findAll(all).count()
    val guarded = guardedShow.findAll(all).count()
    return if (made > guarded) found + "$made platform dialogs, $guarded shown with showRefusingObscuredTouches()" else found
}
