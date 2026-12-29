package com.echoledger.mobile.madad.people

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.v2.components.EchoSheetContent
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.AccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalAccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import java.io.IOException
import org.junit.After
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * People & projects in pictures: the list, one person, the proof with its answers, "Teach Madad" with its three steps,
 * nobody yet and no line, in English, Urdu and Arabic, light and dark, on the narrowest phone and with letters twice as
 * large. Written when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h1500dp-xhdpi")
class PeopleShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/people")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private class Look(val language: String, val dark: Boolean = false, val scale: Float = 1f) {
        override fun toString() = "$language-${if (dark) "dark" else "light"}${if (scale > 1f) "-${(scale * 100).toInt()}" else ""}"
    }

    private var look by mutableStateOf(Look("en"))

    private val all = listOf("en", "ur", "ar").flatMap { listOf(Look(it), Look(it, dark = true)) } +
        listOf(Look("en", scale = 2f), Look("ur", scale = 2f))

    @Before
    fun at() = AppClock.fix(PeopleSample.NOW, PeopleSample.ZONE)

    @After
    fun away() = AppClock.reset()

    private fun take(name: String, looks: List<Look> = all, until: (PeopleWords) -> String, page: @Composable () -> Unit) {
        lateinit var words: PeopleWords
        show {
            val now = look
            key(now) {
                CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, now.scale)) {
                    EchoV2Theme(darkTheme = now.dark, language = if (now.language == "ur") EchoLanguage.Urdu else EchoLanguage.English) {
                        CompositionLocalProvider(
                            LocalEchoToasts provides rememberEchoToastState(),
                            LocalAccountEntry provides AccountEntry("AK") {},
                            LocalPeopleNames provides true
                        ) {
                            PeopleTheme(now.language) {
                                words = LocalPeopleWords.current
                                Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) { page() }
                            }
                        }
                    }
                }
            }
        }
        for (one in looks) {
            look = one
            compose.waitForIdle()
            pumpUntil("$name in $one") { compose.onAllNodes(says(until(words))).fetchSemanticsNodes().isNotEmpty() }
            if (record) compose.onRoot().captureRoboImage(File(out, "$name-$one.png").path)
        }
    }

    private fun around(source: FakePeople = FakePeople()) = PeopleAround(source)

    @Test
    fun list() = take("list", until = { it.of(R.string.md_pe_last_agreed) }) { PeoplePages(PeopleSample.NAMES, around()) }

    @Test
    fun person() = take("person", until = { it.of(R.string.md_pe_counts) }) {
        PersonScreen("james", null, around(), onBack = {})
    }

    @Test
    fun twoWays() = take("two-ways", until = { it.of(R.string.md_pe_two_dates) }) {
        PersonScreen("james", null, around(FakePeople { PeopleSample.person(PeopleSample.TWO_WAYS) }), onBack = {})
    }

    @Test
    fun twoWaysTapped() = take("two-ways-tapped", until = { it.of(R.string.md_pe_promises) }) {
        PersonScreen("james", null, around(FakePeople { PeopleSample.person(PeopleSample.TAPPED) }), onBack = {})
    }

    @Test
    fun manOrWoman() = take("man-or-woman", until = { it.of(R.string.md_pe_form_why) }) {
        Box(Modifier.fillMaxSize(), contentAlignment = Alignment.BottomCenter) {
            EchoSheetContent(null, onClose = {}) { FormChoice(SpeakAnswer.Person("James", SpeakAnswer.HIM)) {} }
        }
    }

    private fun sheet(name: String, sheet: Sheet, until: Int) = take(name, until = { it.of(until) }) {
        Box(Modifier.fillMaxSize(), contentAlignment = Alignment.BottomCenter) {
            EchoSheetContent(null, onClose = {}) {
                FactSheetContent(sheet, LocalPeopleWords.current.short("James · Harbor Foods"), false, around(), { _, _, _ -> }) {}
            }
        }
    }

    private val page = PersonPage(PeopleSample.person())

    @Test
    fun proof() = sheet("proof", Sheet(page.waits.single()), R.string.md_pe_hear)

    @Test
    fun fix() = sheet("fix", Sheet(page.waits.single(), Step.Fix, Trouble.NeedsValue), R.string.md_pe_save)

    @Test
    fun notImportant() = sheet("not-important", Sheet(page.promises.last(), Step.NotImportant), R.string.md_pe_sure)

    private fun teach(name: String, calls: String, until: (PeopleWords) -> String) = take(name, until = until) {
        val source = FakeTeach().apply { this.calls = TeachSample.calls(calls) }
        TeachScreen("james", null, around(), source, onBack = {})
    }

    @Test
    @Config(qualifiers = "w360dp-h3600dp-xhdpi")
    fun teach() = teach("teach", TeachSample.OFFER) { it.count(R.plurals.md_pe_old_calls, 14) }

    @Test
    @Config(qualifiers = "w360dp-h3600dp-xhdpi")
    fun teachGoing() = teach("teach-going", TeachSample.GOING) { it.of(R.string.md_pe_old_going) }

    @Test
    @Config(qualifiers = "w360dp-h3600dp-xhdpi")
    fun teachWhich() = teach("teach-which", TeachSample.ASKS) { it.of(R.string.md_pe_which) }

    /** Every answer to a sentence, one under the other. */
    @Test
    fun teachAnswers() = take("teach-answers", until = { it.of(R.string.md_pe_private_rule) }) {
        val name = LocalPeopleWords.current.short("James · Harbor Foods")
        val answers = listOf(
            Tryout.Looking,
            Tryout.Card("", TeachSample.tried().card!!),
            Tryout.Card("", TeachSample.tried(TeachSample.RULE).card!!),
            Tryout.Quiet("The website is 5,000 riyals."),
            Tryout.Failed(WhyNot.NotChecked),
            Tryout.Failed(WhyNot.Offline)
        )
        Column(Modifier.padding(EchoTokens.Space.s16), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
            for (answer in answers) TryAnswer(answer, name)
        }
    }

    @Test
    fun teachPaste() = take("teach-paste", until = { it.of(R.string.md_pe_why_offline) }) {
        Box(Modifier.fillMaxSize(), contentAlignment = Alignment.BottomCenter) {
            EchoSheetContent(LocalPeopleWords.current.of(R.string.md_pe_paste), onClose = {}) {
                PasteContent(LocalPeopleWords.current.short("James · Harbor Foods"), false, WhyNot.Offline, onAdd = {}, onCancel = {})
            }
        }
    }

    @Test
    fun nobody() = take("nobody", until = { it.of(R.string.md_pe_nobody) }) {
        PeoplePages(emptyList(), around(FakePeople(PeopleAnswer())))
    }

    @Test
    fun offline() = take("offline", until = { it.of(R.string.md_pe_names_only) }) {
        PeoplePages(PeopleSample.NAMES, around(FakePeople().apply { fails = IOException("no route") }))
    }
}
