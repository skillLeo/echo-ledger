package com.echoledger.mobile.ui.v2.meter

import android.app.Application
import android.content.Intent
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.R
import com.echoledger.mobile.core.AppFeedback
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.data.SupportDto
import com.echoledger.mobile.ui.v2.help.FeedbackSheetBody
import com.echoledger.mobile.ui.v2.help.FixtureHelpSource
import com.echoledger.mobile.ui.v2.help.HelpResult
import com.echoledger.mobile.ui.v2.help.V2HelpScreen
import com.echoledger.mobile.ui.v2.shell.Profile
import com.echoledger.mobile.ui.v2.shell.ProfileCardSlot
import com.echoledger.mobile.ui.v2.shell.ProfileMeters
import com.echoledger.mobile.ui.v2.shell.ProfileState
import com.echoledger.mobile.ui.v2.shell.UpgradeLook
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The free-plan meter on the profile card, and Help's Send feedback and WhatsApp support: what shows, what a tap does,
 * and the pictures (English and Urdu, light and dark) written to docs/design/screens/phone/meter-support when recording.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi", application = Application::class)
class MeterSupportScreensTest {
    @get:Rule
    val compose = createComposeRule()

    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/meter-support")
    private val record = System.getProperty("roborazzi.test.record") == "true"
    private val app get() = ApplicationProvider.getApplicationContext<Application>()

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val whatsApp = SupportDto("+92 310 1111571", "https://wa.me/923101111571")

    private val free = PlanState(
        name = "Free",
        key = "free",
        limits = mapOf(
            "monthly_minutes" to LimitDto(120, 68, "2027-01-01T00:00:00+05:00"),
            "assist_seconds" to LimitDto(900, 180, "2027-01-01T00:00:00+05:00")
        )
    )

    private fun profile(plan: PlanState) = Profile(
        "Ayesha Siddiqui",
        "ayesha@bilaltraders.pk",
        plan.name,
        plan.usedMinutes,
        plan.monthlyMinutes,
        2_254_857_830,
        31,
        meter = ProfileMeters.of(plan)
    )

    private fun help(source: FixtureHelpSource) = compose.setContent {
        key(round) {
            EchoV2Theme(darkTheme = dark, language = language) {
                Box(Modifier.testTag(SHOT)) { V2HelpScreen(source, onPhoneCheck = {}, onBack = {}, startTab = 2) }
            }
        }
    }

    private fun press(text: String) {
        compose.onAllNodes(hasText(text) and hasClickAction(), useUnmergedTree = false).onFirst().performScrollTo().performClick()
        compose.waitForIdle()
    }

    /** The sheet's own button or field: the sheet's window comes after the page's. */
    private fun pressInSheet(text: String) {
        compose.onAllNodes(hasText(text) and hasClickAction()).onLast().performClick()
        compose.waitForIdle()
    }

    private fun typeInSheet(text: String) {
        compose.onAllNodes(hasSetTextAction()).onLast().performTextInput(text)
        compose.waitForIdle()
    }

    private fun shows(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun theCardShowsTheFreeMeterAndLiveAssistAndKeepsUpgrade() {
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                ProfileCardSlot(ProfileState.Ready(profile(free)), {}, {}, showMinutes = false, upgrade = UpgradeLook.Filled)
            }
        }
        assertTrue(shows("52 of 120 free minutes left this month"))
        assertTrue(shows("Live Assist: 12 of 15 minutes left"))
        assertTrue(shows("Resets 1 Jan"))
        assertTrue(compose.onAllNodes(hasText("Upgrade") and hasClickAction()).fetchSemanticsNodes().size == 1)
        // The meter replaces the plain minutes line: the month's minutes are said once.
        assertTrue(!shows("minutes used this month"))
    }

    @Test
    fun theWhatsAppRowIsHiddenWithoutALink() {
        help(FixtureHelpSource())
        assertTrue(shows("Send feedback"))
        assertTrue(!shows("WhatsApp support"))
    }

    @Test
    fun theWhatsAppRowOpensTheLink() {
        help(FixtureHelpSource(whatsApp = whatsApp))
        assertTrue(shows("+92 310 1111571"))
        press("WhatsApp support")
        val started = shadowOf(app).nextStartedActivity
        assertEquals(Intent.ACTION_VIEW, started.action)
        assertEquals("https://wa.me/923101111571", started.dataString)
    }

    @Test
    fun feedbackSendsTheKindAndTheMessageAndSaysThanks() {
        val source = FixtureHelpSource()
        help(source)
        press("Send feedback")
        pressInSheet("Problem")
        typeInSheet("The widget shows yesterday's calls")
        pressInSheet("Send")
        compose.waitUntil(5_000) { source.feedbacks.isNotEmpty() }
        assertEquals(AppFeedback.Kind.Problem to "The widget shows yesterday's calls", source.feedbacks.single())
        compose.waitUntil(5_000) { shows(app.getString(R.string.v2_appfb_sent_title)) }
    }

    @Test
    fun feedbackSaysTooMany() {
        val busy = FixtureHelpSource(feedbackAnswer = HelpResult.Failed(false, null, R.string.v2_appfb_too_many))
        help(busy)
        press("Send feedback")
        typeInSheet("Idea")
        pressInSheet("Send")
        compose.waitUntil(5_000) { shows(app.getString(R.string.v2_appfb_too_many)) }
    }

    @Test
    fun feedbackOfflineSaysSo() {
        help(FixtureHelpSource(feedbackAnswer = HelpResult.Failed(true, null, null)))
        press("Send feedback")
        typeInSheet("Idea")
        pressInSheet("Send")
        compose.waitUntil(5_000) { shows(app.getString(R.string.v2_help_offline)) }
    }

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    private fun name(d: Boolean, l: EchoLanguage) = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"

    private fun shootEach(file: String, ready: (EchoLanguage) -> String) {
        variants.forEach { (d, l) ->
            dark = d
            language = l
            round++
            compose.waitForIdle()
            val words = ready(l)
            compose.waitUntil(5_000) { shows(words) }
            if (record) compose.onNodeWithTag(SHOT).captureRoboImage(File(out, "$file-${name(d, l)}.png").path)
        }
    }

    @Test
    fun pictures() {
        var which by mutableStateOf("card")
        val source = FixtureHelpSource(whatsApp = whatsApp)
        compose.setContent {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    Box(Modifier.testTag(SHOT).fillMaxWidth().background(EchoV2.colors.bgCanvas)) {
                        when (which) {
                            "card" -> ProfileCardSlot(ProfileState.Ready(profile(free)), {}, {}, upgrade = UpgradeLook.Filled)

                            "paid" -> ProfileCardSlot(
                                ProfileState.Ready(
                                    profile(
                                        PlanState(
                                            name = "Pro",
                                            key = "pro",
                                            limits = mapOf("monthly_minutes" to LimitDto(3000, 500, "2027-01-01T00:00:00+05:00"))
                                        )
                                    )
                                ),
                                {},
                                {},
                                upgrade = UpgradeLook.Outlined
                            )

                            "nolimit" -> ProfileCardSlot(
                                ProfileState.Ready(
                                    profile(
                                        PlanState(
                                            name = "Pro",
                                            key = "pro",
                                            limits = mapOf(
                                                "monthly_minutes" to LimitDto(3000, 500, "2027-01-01T00:00:00+05:00"),
                                                "assist_seconds" to LimitDto(null, 11700, "2027-01-01T00:00:00+05:00")
                                            )
                                        )
                                    )
                                ),
                                {},
                                {},
                                upgrade = null
                            )

                            "help" -> V2HelpScreen(source, onPhoneCheck = {}, onBack = {}, startTab = 2)

                            else -> FeedbackSheetBody(source, onClose = {}, inSheet = false)
                        }
                    }
                }
            }
        }
        val ur = { l: EchoLanguage -> l == EchoLanguage.Urdu }
        which = "card"
        shootEach("profile-meter-free") { if (ur(it)) "مفت منٹ باقی" else "free minutes left" }
        which = "paid"
        shootEach("profile-meter-paid") { if (ur(it)) "منٹ باقی ہیں" else "minutes left this month" }
        which = "nolimit"
        shootEach("profile-meter-no-limit") { if (ur(it)) "وقت کی کوئی حد نہیں" else "No time limit" }
        which = "help"
        shootEach("help-feedback-whatsapp") { if (ur(it)) "واٹس ایپ" else "WhatsApp support" }
        which = "sheet"
        shootEach("feedback-sheet") { if (ur(it)) "مسئلہ" else "Problem" }
    }

    private companion object {
        const val SHOT = "meter-support-shot"
    }
}
