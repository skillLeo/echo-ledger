package com.echoledger.mobile.ui.v2.plan

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.core.PlanAsk
import com.echoledger.mobile.core.PlanCancel
import com.echoledger.mobile.data.PlanChangeDto
import com.echoledger.mobile.data.PlanNextDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.MainViewModel.PlanPreview
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.PlanPage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.util.FixedClockRule
import com.github.takahirom.roborazzi.captureRoboImage
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import java.time.Instant
import org.junit.Rule
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Lower plans on the phone (contract 2.0.0-ap) in English and Urdu, light and dark: Plan & usage with Higher plans and
 * Lower plans; the change waiting on the plan card with Cancel this change, and its "Stay on Business?"; Change plan to Pro (storage over first, what changes, the box
 * to tick); to Free (nothing to pay, Move to Free); and Free done. Written to docs/design/screens/phone/plan-down when
 * recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h1600dp-xhdpi")
class PlanDownShotsTest : ScreenTest() {
    /** The plans of these pictures start on 1 February 2027. */
    @get:Rule
    val clock = FixedClockRule(Instant.parse("2027-01-12T09:00:00Z"))

    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/plan-down")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    private fun variantName(d: Boolean, l: EchoLanguage) = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"

    private fun screen(content: @Composable (urdu: Boolean) -> Unit) = show {
        key(round) {
            EchoV2Theme(darkTheme = dark, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) { content(language == EchoLanguage.Urdu) }
                }
            }
        }
    }

    private fun shown(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()

    /** Each variant: drawn afresh, waited for [english] or [urdu], then [then] (a tap) and its words, then captured. */
    private fun shoot(
        name: String,
        english: String,
        urdu: String,
        /** A dialog over the page: the whole screen, every window. */
        screen: Boolean = false,
        then: ((Boolean) -> Pair<String, String>)? = null
    ) {
        variants.forEach { (d, l) ->
            dark = d
            language = l
            round++
            val ur = l == EchoLanguage.Urdu
            val words = if (ur) urdu else english
            pumpUntil("\"$words\"") { shown(words) }
            then?.invoke(ur)?.let { (button, after) ->
                compose.onAllNodes(hasText(button) and hasClickAction())[0].performClick()
                pumpUntil("\"$after\"") { shown(after) }
            }
            val file = File(out, "$name-${variantName(d, l)}.png").path
            if (record) if (screen) captureScreenRoboImage(file) else compose.onRoot().captureRoboImage(file)
        }
    }

    private fun urduKeeping(p: PlanChangeDto, urdu: Boolean) =
        if (urdu) p.copy(retentionDays = p.retentionDays.copy(message = PlanDownFixtures.URDU_KEEPING)) else p

    /** The plan text (feature names, descriptions) in the screen's language, as the server sends it since 2.0.0-ap. */
    private fun change(
        offer: (Boolean) -> PlanOfferDto,
        preview: (Boolean) -> PlanChangeDto,
        answer: PlanAsk = PlanAsk.Asked(PlanDownFixtures.approvedFree())
    ) = screen { urdu ->
        PlanChangePage(
            PlanDownFixtures.business(urdu = urdu),
            offer(urdu),
            load = { PlanPreview.Ready(preview(urdu)) },
            ask = { _, _ -> answer },
            onPay = {},
            onClose = {}
        )
    }

    @Test
    fun planAndUsageWithAChangeWaiting() {
        screen { urdu ->
            PlanPage(
                PlanDownFixtures.business(next = PlanNextDto("pro", "Pro", PlanDownFixtures.STARTS), urdu = urdu),
                highlight = null,
                onBack = {},
                onOpenKey = {},
                onFlow = {},
                cancelRequest = { null },
                canPay = true,
                cancelChange = { PlanCancel.Done(null) }
            )
        }
        shoot("plan-and-usage-waiting", "Your plan moves to Pro", "Pro ہو جائے گا")
    }

    @Test
    fun stayOnBusiness() {
        screen { urdu ->
            PlanPage(
                PlanDownFixtures.business(next = PlanNextDto("pro", "Pro", PlanDownFixtures.STARTS), urdu = urdu),
                highlight = null,
                onBack = {},
                onOpenKey = {},
                onFlow = {},
                cancelRequest = { null },
                canPay = true,
                cancelChange = { PlanCancel.Done(null) }
            )
        }
        shoot("stay-on-business", "Cancel this change", "یہ تبدیلی منسوخ کریں", screen = true) { ur ->
            if (ur) "یہ تبدیلی منسوخ کریں" to "Business پر ہی رہیں؟" else "Cancel this change" to "Stay on Business?"
        }
    }

    @Test
    fun planAndUsageListsLowerPlans() {
        screen { urdu ->
            PlanPage(PlanDownFixtures.business(urdu = urdu), highlight = null, onBack = {
            }, onOpenKey = {}, onFlow = {}, cancelRequest = { null }, canPay = true)
        }
        shoot("plan-and-usage", "Lower plans", "چھوٹے پلان")
    }

    @Test
    fun changeToPro() {
        change({ PlanDownFixtures.pro }, { urduKeeping(PlanDownFixtures.toPro(), it) })
        shoot("change-to-pro", "Request Pro", "Pro کی درخواست کریں")
    }

    @Test
    fun changeToFree() {
        change(PlanDownFixtures::free, { PlanDownFixtures.toFree() })
        shoot("change-to-free", "Move to Free", "Free پر جائیں")
    }

    @Test
    fun movedToFree() {
        change(PlanDownFixtures::free, { PlanDownFixtures.toFree() })
        shoot("moved-to-free", "Move to Free", "Free پر جائیں") { ur ->
            if (ur) "Free پر جائیں" to "تب تک آپ کا پلان ویسا ہی رہے گا" else "Move to Free" to "Your plan stays as it is until then."
        }
    }
}
