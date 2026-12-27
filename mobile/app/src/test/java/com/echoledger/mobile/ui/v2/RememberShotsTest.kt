package com.echoledger.mobile.ui.v2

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
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isRoot
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.data.LearnOfferDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.v2.library.LearnOfferSheet
import com.echoledger.mobile.ui.v2.library.VocabularySheet
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The two offers after an edit with `md_people` on, "Remember this for Khalid?" and "Remember for Khalid:", on the narrowest
 * phone: a name in Latin and one in Arabic letters, a long project's name, letters of 100 and 200 %, in English and Urdu.
 * Each answer can be reached. Written to docs/design/screens/phone/remember when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h720dp-xhdpi")
class RememberShotsTest : ScreenTest() {
    private class Case(val name: String, val from: String, val to: String, val person: String)

    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/remember")
    private val record = System.getProperty("roborazzi.test.record") == "true"
    private val cases = listOf(
        Case("latin", "Fara", "Farah", "Khalid"),
        Case("arabic", "فارا", "فرح", "خالد"),
        Case("long", "Fara", "Farah", "Rehman and Sons Textiles, Faisalabad office")
    )

    private var case by mutableStateOf(cases.first())
    private var language by mutableStateOf(EchoLanguage.English)
    private var letters by mutableStateOf(1f)
    private var round by mutableIntStateOf(0)

    private fun each(name: String, answers: Map<EchoLanguage, List<String>>, sheet: @Composable (Case) -> Unit) {
        show {
            val screen = LocalDensity.current
            key(round) {
                CompositionLocalProvider(LocalDensity provides Density(screen.density, letters), LocalPeopleNames provides true) {
                    EchoV2Theme(darkTheme = false, language = language) {
                        Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) { sheet(case) }
                    }
                }
            }
        }
        for (one in cases) {
            for (l in listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
                for (size in listOf(1f, 2f)) {
                    case = one
                    language = l
                    letters = size
                    round++
                    val last = answers.getValue(l).last()
                    pumpUntil("$last on $name") {
                        compose.onAllNodes(hasText(last) and hasClickAction()).fetchSemanticsNodes().isNotEmpty()
                    }
                    compose.waitForIdle()
                    val variant = "${one.name}-${if (l == EchoLanguage.Urdu) "ur" else "en"}-${if (size == 2f) "200" else "100"}"
                    if (record) compose.onAllNodes(isRoot()).onLast().captureRoboImage(File(out, "$name-$variant.png").path)
                    for (answer in answers.getValue(l)) {
                        val button = compose.onNode(hasText(answer) and hasClickAction())
                        runCatching { button.performScrollTo() }
                        button.assertIsDisplayed()
                    }
                }
            }
        }
    }

    @Test
    fun aCorrectedName() {
        val answers = mapOf(EchoLanguage.English to listOf("Yes", "No"), EchoLanguage.Urdu to listOf("ہاں", "نہیں"))
        each("rule", answers) { LearnOfferSheet(LearnOfferDto(it.from, it.to, "p", it.person)) {} }
    }

    @Test
    fun newNames() {
        val answers = mapOf(EchoLanguage.English to listOf("Not now"), EchoLanguage.Urdu to listOf("ابھی نہیں"))
        each("words", answers) { VocabularySheet(listOf(it.to, "Bilal"), it.person, {}, {}) }
    }
}
