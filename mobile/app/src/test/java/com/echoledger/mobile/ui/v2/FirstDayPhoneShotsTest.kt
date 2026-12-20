package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoSheetContent
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.home.FirstDayInput
import com.echoledger.mobile.ui.v2.home.FirstDayState
import com.echoledger.mobile.ui.v2.home.FirstDayUi
import com.echoledger.mobile.ui.v2.home.HomeModel
import com.echoledger.mobile.ui.v2.home.LibraryTopActions
import com.echoledger.mobile.ui.v2.home.SampleRecording
import com.echoledger.mobile.ui.v2.home.UseCase
import com.echoledger.mobile.ui.v2.home.V2LibraryTop
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The first day at the top of Library on the phone (PR-H06), in English and Urdu, light and dark, at a normal (393 dp)
 * and a narrow (320 dp) width: the question with the trial's line, the checklist after "Interviews" (Live Assist's coach
 * first, the sample last), the done sample with its quiet Open, and the sample recording's sheet.
 * Written to docs/design/screens/phone/first-day when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi")
class FirstDayPhoneShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/first-day")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var which by mutableStateOf("question")
    private var round by mutableIntStateOf(0)
    private var narrow by mutableStateOf(false)

    private val fresh = HomeFixtures.facts(captureReady = false, mic = false, notifications = false, library = false, language = null)
    private val actions = LibraryTopActions({}, {}, {}, {}, {}, {}, {}, {})

    @Composable
    private fun Top(day: FirstDayState) {
        V2LibraryTop(
            HomeModel.checklist(fresh.copy(firstDay = FirstDayInput(day.useCase, day.sample, day.coach, coachAvailable = true))),
            false,
            null,
            actions,
            firstDay = FirstDayUi(day, {}, {}, {}, {}),
            trialDays = 5,
            onPlans = {}
        )
    }

    @Composable
    private fun Screen() {
        key(round) {
            EchoV2Theme(darkTheme = dark, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    val size = if (narrow) Modifier.width(NARROW).fillMaxHeight() else Modifier.fillMaxSize()
                    Box(size.testTag(SHOT).background(EchoV2.colors.bgCanvas)) {
                        when (which) {
                            "question" -> Column(Modifier.verticalScroll(rememberScrollState())) { Top(FirstDayState(eligible = true)) }

                            "interviews" -> Column(Modifier.verticalScroll(rememberScrollState())) {
                                Top(FirstDayState(eligible = true, useCase = UseCase.Interviews))
                            }

                            "sample-done" -> Column(Modifier.verticalScroll(rememberScrollState())) {
                                Top(FirstDayState(eligible = true, useCase = UseCase.Calls, sample = true))
                            }

                            "sample" -> Box(
                                Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas),
                                contentAlignment = Alignment.BottomCenter
                            ) {
                                EchoSheetContent(stringResource(R.string.v2_fd_sample_title), onClose = {}) { SampleRecording() }
                            }
                        }
                    }
                }
            }
        }
    }

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    private fun name(d: Boolean, l: EchoLanguage) = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"

    private fun shoot(width: String, screen: String, file: String, english: String, urdu: String) {
        which = screen
        variants.forEach { (d, l) ->
            dark = d
            language = l
            round++
            compose.waitForIdle()
            val words = if (l == EchoLanguage.Urdu) urdu else english
            pumpUntil("\"$words\"") { compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty() }
            if (record) compose.onNodeWithTag(SHOT).captureRoboImage(File(out, "$file-$width-${name(d, l)}.png").path)
        }
    }

    private fun all(width: String) {
        show { Screen() }
        shoot(width, "question", "question", "What will you use EchoLedger for?", "آپ EchoLedger کس کام کے لیے استعمال کریں گے؟")
        shoot(width, "interviews", "interviews-checklist", "Get ready with Call Assistant", "کال اسسٹنٹ کے ساتھ تیاری کریں")
        shoot(width, "sample-done", "sample-done", "Explore a sample recording", "نمونے کی ریکارڈنگ دیکھیں")
        shoot(width, "sample", "sample-recording", "Action items", "کرنے کے کام")
    }

    @Test
    fun normalWidth() = all("normal")

    @Test
    fun narrowWidth() {
        narrow = true
        all("narrow")
    }

    private companion object {
        const val SHOT = "first-day-shot"

        /** A small phone's width (the narrowest the app is checked at). */
        val NARROW = 320.dp
    }
}
