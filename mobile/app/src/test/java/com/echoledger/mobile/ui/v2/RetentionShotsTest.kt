package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextReplacement
import com.echoledger.mobile.account.AccountActions
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.data.RetentionDto
import com.echoledger.mobile.data.RetentionOptionDto
import com.echoledger.mobile.data.RetentionRangeDto
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.account.LocalAccountActions
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.StoragePage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * STO-A's pictures (docs/v2/design-review/RET-01/phone), at the S25's size: Settings › Storage with Keep recordings for
 * and What to delete, the choices (locked ones and Custom…), Custom… with its live line, and the confirm that shows what a
 * shorter time deletes now; light and dark, English and Urdu.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class RetentionShotsTest : ScreenTest() {
    private val out = File(
        File(System.getProperty("screenshots.dir") ?: "build/screenshots").parentFile!!.parentFile,
        "v2/design-review/RET-01/phone"
    )
    private var language by mutableStateOf(EchoLanguage.English)
    private var dark by mutableStateOf(false)

    private val retention = RetentionDto(
        days = null,
        scope = "audio",
        effectiveDays = 30,
        defaultDays = 30,
        maxDays = 60,
        neverAllowed = false,
        options = listOf(7, 14, 30, 60, 90).map { days ->
            RetentionOptionDto(days, available = days <= 60, lowestPlan = if (days > 60) "pro" else null)
        } + RetentionOptionDto(0, available = false, lowestPlan = "ultra"),
        custom = RetentionRangeDto(1, 60),
        trashDays = 7,
        trashHours = 168
    )

    private fun click(text: String) {
        val nodes = compose.onAllNodes(hasText(text) and hasClickAction())
        nodes[nodes.fetchSemanticsNodes().size - 1].performSemanticsAction(SemanticsActions.OnClick)
        compose.mainClock.advanceTimeBy(1_000)
        compose.waitForIdle()
    }

    @Test
    fun screenshots() {
        server.on(
            "GET",
            "/api/settings/retention/preview",
            FakeServer.json(200, """{"days": 7, "scope": "audio", "recordings": 42, "bytes": 3328599654, "trash_days": 7}""")
        )
        val client = ApiClient(server.baseUrl, emptyList(), token = "7|eld_test")
        val storage = StorageDto(recordingsBytes = 1_500_000_000, recordingsCount = 12, retentionDays = 30)
        val plan = LimitDto(limit = 10_000_000_000, used = 1_500_000_000)
        show {
            EchoV2Theme(darkTheme = dark, language = language) {
                CompositionLocalProvider(
                    LocalEchoToasts provides rememberEchoToastState(),
                    LocalAccountActions provides AccountActions { client }
                ) {
                    StoragePage({ storage }, plan, 168, null, {}, retention = retention)
                }
            }
        }
        for ((l, d) in listOf(
            EchoLanguage.English to false,
            EchoLanguage.English to true,
            EchoLanguage.Urdu to false,
            EchoLanguage.Urdu to true
        )) {
            language = l
            dark = d
            compose.waitForIdle()
            val ur = l == EchoLanguage.Urdu
            val variant = "${if (d) "dark" else "light"}-${if (ur) "ur" else "en"}"
            pumpUntil("the storage") {
                compose.onAllNodes(hasText(if (ur) "صرف آڈیو" else "Audio only")).fetchSemanticsNodes().isNotEmpty()
            }
            captureScreenRoboImage(File(out, "storage-retention-$variant.png"))
            click(if (ur) "ریکارڈنگز کتنے دن رکھیں" else "Keep recordings for")
            captureScreenRoboImage(File(out, "storage-retention-choices-$variant.png"))
            click(if (ur) "اپنی مرضی…" else "Custom…")
            compose.onAllNodes(hasSetTextAction()).onFirst().performTextReplacement("45")
            compose.mainClock.advanceTimeBy(1_000)
            compose.waitForIdle()
            captureScreenRoboImage(File(out, "storage-retention-custom-$variant.png"))
            androidx.test.espresso.Espresso.pressBack()
            compose.mainClock.advanceTimeBy(1_000)
            compose.waitForIdle()
            click(if (ur) "ریکارڈنگز کتنے دن رکھیں" else "Keep recordings for")
            click(if (ur) "7 دن" else "7 days")
            pumpUntil("the confirm") {
                compose.onAllNodes(
                    hasText(if (ur) "ریکارڈنگز 7 دن رکھیں؟" else "Keep recordings for 7 days?")
                ).fetchSemanticsNodes().isNotEmpty()
            }
            captureScreenRoboImage(File(out, "storage-retention-shorten-confirm-$variant.png"))
            click(if (ur) "منسوخ کریں" else "Cancel")
        }
    }
}
