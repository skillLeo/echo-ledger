package com.echoledger.mobile.ui.v2

import android.content.res.Configuration
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.PracticeEvent
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.CallAssistantDto
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.share.ShareChooserBody
import com.echoledger.mobile.share.ShareStep
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.assistant.AssistantHub
import com.echoledger.mobile.ui.v2.assistant.AssistantPlanSection
import com.echoledger.mobile.ui.v2.assistant.AssistantPrefs
import com.echoledger.mobile.ui.v2.assistant.AttachHow
import com.echoledger.mobile.ui.v2.assistant.BoxActions
import com.echoledger.mobile.ui.v2.assistant.CallKind
import com.echoledger.mobile.ui.v2.assistant.FakeGetReady
import com.echoledger.mobile.ui.v2.assistant.FakeRecorder
import com.echoledger.mobile.ui.v2.assistant.HubActions
import com.echoledger.mobile.ui.v2.assistant.HubUi
import com.echoledger.mobile.ui.v2.assistant.LibraryFile
import com.echoledger.mobile.ui.v2.assistant.PracticeActions
import com.echoledger.mobile.ui.v2.assistant.PracticePhase
import com.echoledger.mobile.ui.v2.assistant.PracticeScreen
import com.echoledger.mobile.ui.v2.assistant.PracticeUi
import com.echoledger.mobile.ui.v2.assistant.Prep
import com.echoledger.mobile.ui.v2.assistant.PrepBuild
import com.echoledger.mobile.ui.v2.assistant.PrepHost
import com.echoledger.mobile.ui.v2.assistant.PrepItem
import com.echoledger.mobile.ui.v2.assistant.PrepLimits
import com.echoledger.mobile.ui.v2.assistant.PrepResult
import com.echoledger.mobile.ui.v2.assistant.PrepScreen
import com.echoledger.mobile.ui.v2.assistant.PrepSession
import com.echoledger.mobile.ui.v2.assistant.VoiceNote
import com.echoledger.mobile.ui.v2.components.EchoDialogContent
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSheetContent
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.library.MenuRow
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import java.util.Locale
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import org.junit.After
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Call Assistant's page on the phone (V23-24), in English and Urdu, light and dark: the hub (first visit, and with a call
 * recording and sessions coming up), a prep's boxes and a voice note recording, "Here's what I understood", practice's
 * question, feedback and end, the share chooser and the plan rows; and a small phone at large text. Written to
 * docs/design/screens/phone/assistant when recording. The clock stands still: a recording's time and practice's
 * listening line tick on it.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class AssistantShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/assistant")
    private val record = System.getProperty("roborazzi.test.record") == "true"
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Unconfined)

    private var scale by mutableFloatStateOf(1f)
    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val urdu get() = language == EchoLanguage.Urdu

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    @Before
    fun freezeClock() {
        compose.mainClock.autoAdvance = false
    }

    @After
    fun stopSessions() = scope.cancel()

    private fun screen(content: @Composable ColumnScope.() -> Unit) = show {
        val density = LocalDensity.current
        CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale = scale)) {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    Column(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) { content() }
                }
            }
        }
    }

    /** The change reaches the screen: the main thread tells the composition first, then the frames draw it. */
    private fun pump() {
        compose.waitForIdle()
        repeat(4) { compose.mainClock.advanceTimeByFrame() }
        compose.waitForIdle()
    }

    private fun capture(name: String) {
        if (record) compose.onRoot().captureRoboImage(File(out, "$name.png").path)
    }

    /** [name] light and dark, in English and Urdu. */
    private fun shots(name: String, content: @Composable ColumnScope.() -> Unit) {
        screen(content)
        variants.forEach { (d, l) ->
            dark = d
            language = l
            round++
            pump()
            capture("$name-${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}")
        }
    }

    /** [name] on a small phone at large text (130%), in English and Urdu. */
    private fun largeText(name: String, content: @Composable ColumnScope.() -> Unit) {
        scale = 1.3f
        screen(content)
        listOf(EchoLanguage.English, EchoLanguage.Urdu).forEach { l ->
            language = l
            round++
            pump()
            capture("$name-large-text-${if (l == EchoLanguage.Urdu) "ur" else "en"}")
        }
    }

    // ---- the hub ----------------------------------------------------------------------------------------------------

    private val hubActions = object : HubActions {
        override fun choose(kind: CallKind) = Unit
        override fun open(prep: Prep) = Unit
        override fun start(prep: Prep) = Unit
        override fun helpNow(endOther: Boolean) = Unit
        override fun howSeen(practice: Boolean) = Unit
        override fun retry() = Unit
    }

    private fun comingUp(urdu: Boolean) = listOf(
        Prep(
            "p1",
            meetingType = "interview",
            title = if (urdu) "ایکمی میں ڈیزائن لیڈ" else "Design lead at Acme",
            counterpart = "Sara Khan",
            scheduledAt = "2026-12-23T10:00:00Z",
            status = "armed",
            build = PrepBuild(status = "ready")
        ),
        Prep(
            "p2",
            meetingType = "existing_client",
            title = if (urdu) "ہفتہ وار اپ ڈیٹ" else "Weekly update",
            counterpart = "Bilal",
            scheduledAt = "2026-12-24T07:30:00+00:00",
            status = "scheduled"
        ),
        Prep(
            "p3",
            meetingType = "new_client",
            title = if (urdu) "نیا کلائنٹ: بیکری" else "New client: the bakery",
            status = "draft"
        ),
        // An untitled draft: named by its kind, its first file says which one it is.
        Prep(
            "p4",
            meetingType = "interview",
            status = "draft",
            items = listOf(PrepItem("i1", "job", "file", name = if (urdu) "ملازمت کا اشتہار.pdf" else "Job ad.pdf"))
        )
    )

    private fun past(urdu: Boolean) = listOf(
        Prep(
            "p0",
            meetingType = "general",
            title = if (urdu) "سپلائر کال" else "Supplier call",
            scheduledAt = "2026-12-19T09:00:00Z",
            status = "done"
        )
    )

    @Composable
    private fun ColumnScope.Hub(ui: HubUi) {
        EchoTopBar(stringResource(R.string.v2_livetab_title), large = true)
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState())) { AssistantHub(ui, hubActions) }
    }

    @Composable
    private fun ColumnScope.BusyHub() = Hub(
        HubUi(
            chosen = CallKind.Interview,
            onCall = stringResource(R.string.ca_on_call) + " · 2:15",
            comingUp = comingUp(urdu),
            past = past(urdu),
            everyCall = false
        )
    )

    @Test
    fun hub() = shots("hub") { BusyHub() }

    /** A Coming up row's long press: its menu, with Delete. */
    @Test
    fun hubMenu() = shots("hub-menu") {
        Box(Modifier.fillMaxSize()) {
            Column(Modifier.fillMaxSize()) { BusyHub() }
            Box(
                Modifier.fillMaxSize().background(if (dark) EchoTokens.Dark.scrimDefault else EchoTokens.Light.scrimDefault),
                contentAlignment = Alignment.BottomCenter
            ) {
                EchoSheetContent(comingUp(urdu)[1].title, onClose = {}) {
                    MenuRow(EchoIcons.Delete, stringResource(R.string.ca_delete), {}, danger = true)
                }
            }
        }
    }

    /** Coming up's Delete asks first: the question over the hub. */
    @Test
    fun hubDelete() = shots("hub-delete") {
        Box(Modifier.fillMaxSize()) {
            Column(Modifier.fillMaxSize()) { BusyHub() }
            Box(
                Modifier.fillMaxSize().background(if (dark) EchoTokens.Dark.scrimDefault else EchoTokens.Light.scrimDefault),
                contentAlignment = Alignment.Center
            ) {
                EchoDialogContent(
                    stringResource(R.string.ca_delete_session_title),
                    stringResource(R.string.ca_delete_session_body),
                    stringResource(R.string.ca_delete),
                    {},
                    stringResource(R.string.ca_cancel),
                    {},
                    destructive = true,
                    modifier = Modifier.padding(horizontal = EchoTokens.Space.s24)
                )
            }
        }
    }

    @Test
    fun hubFirstVisit() = shots("hub-first") { Hub(HubUi(free = true, howSeen = false, comingUp = emptyList(), past = emptyList())) }

    /** A tablet or an unfolded phone (640 dp and wider): the three choices side by side. */
    @Test
    @Config(qualifiers = "w720dp-h1000dp-hdpi")
    fun hubWide() = shots("hub-wide") { BusyHub() }

    /** A small phone at large text: the three choices go one under another. */
    @Test
    @Config(qualifiers = "w360dp-h780dp-xhdpi")
    fun hubOnASmallPhone() = largeText("hub") { BusyHub() }

    // ---- a prep's boxes ---------------------------------------------------------------------------------------------

    private val host = object : PrepHost {
        override fun back() = Unit
        override fun start(endOther: Boolean) = Unit
        override fun practise(question: Int?) = Unit
        override fun speak(key: String) = Unit
        override fun pickTime() = Unit
        override fun copyConsent() = Unit
        override fun replace() = Unit
    }

    private fun box(session: PrepSession) = object : BoxActions {
        override suspend fun text(section: String, text: String) = true
        override fun attach(section: String, how: AttachHow) = Unit
        override fun saved(section: String, cv: LibraryFile) = Unit
        override suspend fun edit(item: PrepItem, text: String) = true
        override fun move(item: PrepItem, section: String) = Unit
        override fun remove(item: PrepItem) = Unit
        override fun voiceStart(section: String) = false
        override fun voiceSend() = Unit
        override fun voiceCancel() = Unit
        override fun level() = session.level().coerceAtLeast(0.45f)
    }

    private fun session(prep: Prep, data: FakeGetReady = FakeGetReady(), urdu: Boolean = false): PrepSession {
        val context = app.applicationContext
        // The page's own lines in the picture's language.
        val res = if (urdu) {
            context.createConfigurationContext(Configuration(context.resources.configuration).apply { setLocale(Locale("ur")) }).resources
        } else {
            context.resources
        }
        return PrepSession(
            CallKind.Interview,
            prep,
            data,
            scope,
            res,
            AssistantPrefs(context.getSharedPreferences("assistant-shots", 0)),
            VoiceNote(File(context.cacheDir, "shots-notes"), FakeRecorder()),
            null,
            tiersOn = true,
            profileName = "Ayesha",
            clock = { 1_000L }
        )
    }

    private fun interview(urdu: Boolean) = Prep(
        "p1",
        meetingType = "interview",
        myName = "Ayesha",
        items = listOf(
            PrepItem(
                "i1",
                "job",
                "text",
                text = if (urdu) {
                    "کراچی میں سینئر پروڈکٹ ڈیزائنر، فن ٹیک ٹیم۔ فگما، ریسرچ، ڈیزائن سسٹم۔"
                } else {
                    "Senior product designer, fintech team in Karachi. Figma, research, design systems."
                },
                position = 0
            ),
            PrepItem("i2", "job", "file", name = "Acme job post.pdf", mime = "application/pdf", pages = 2, position = 1),
            PrepItem("i3", "cv", "file", name = "Ayesha CV.pdf", mime = "application/pdf", pages = 3, position = 2),
            PrepItem(
                "i4",
                "cv",
                "voice",
                durationMs = 42_000,
                text = if (urdu) {
                    "میں نے دو سال تک پیمنٹس ایپ کا ڈیزائن سسٹم بنایا۔"
                } else {
                    "I built the payments app's design system over two years."
                },
                position = 3
            ),
            PrepItem("i5", "cv", "file", name = "Portfolio.jpg", mime = "image/jpeg", status = "reading", position = 4)
        ),
        limits = PrepLimits(
            files = 10,
            voiceNotes = 10,
            voiceSeconds = 180,
            fileMb = 20,
            tiers = listOf("light", "standard", "best"),
            defaultTier = "standard"
        )
    )

    private fun boxes(name: String, recording: Boolean = false, small: Boolean = false, cvOffer: Boolean = false) {
        val english = session(interview(false))
        val urdu = session(interview(true))
        if (recording) listOf(english, urdu).forEach { it.startVoice("cv") }
        val content: @Composable ColumnScope.() -> Unit = {
            val s = if (this@AssistantShotsTest.urdu) urdu else english
            val page by s.page.collectAsState()
            // "Save this CV for next time?" as it shows after the first CV sent while none is saved.
            PrepScreen(if (cvOffer) page.copy(cvOffer = "Ayesha CV.pdf") else page, s, box(s), host, now = { 1_000L + 42_000L })
        }
        if (small) largeText(name, content) else shots(name, content)
    }

    @Test
    @Config(qualifiers = "w411dp-h1500dp-420dpi")
    fun composer() = boxes("composer")

    @Test
    fun composerRecording() = boxes("composer-recording", recording = true)

    @Test
    @Config(qualifiers = "w411dp-h1500dp-420dpi")
    fun composerCvOffer() = boxes("composer-cv-offer", cvOffer = true)

    @Test
    @Config(qualifiers = "w360dp-h1500dp-xhdpi")
    fun composerOnASmallPhone() = boxes("composer", small = true)

    // ---- Here's what I understood -----------------------------------------------------------------------------------

    // The server reads a spoken answer and keeps nothing: the quick question has its microphone.
    private fun understood(urdu: Boolean): Prep = interview(urdu).copy(
        limits = PrepLimits(voiceWords = true),
        build = PrepBuild(
            status = "ready",
            tier = "standard",
            correctionsLeft = 4,
            result = PrepResult(
                summary = if (urdu) {
                    "فن ٹیک ٹیم میں سینئر پروڈکٹ ڈیزائنر کا کردار۔ آپ کا ڈیزائن سسٹم کا کام سب سے زیادہ میل کھاتا ہے۔"
                } else {
                    "A senior product designer role in a fintech team. Your design-system work is your strongest match."
                },
                summaryEn = "A senior product designer role in a fintech team. Your design-system work is your strongest match.",
                gaps = listOf("Accessibility audits", "Working with data teams"),
                intro = "I'm Ayesha, a product designer with five years in fintech. " +
                    "I built the payments app's design system and led research for two launches.",
                questions = listOf(
                    PrepResult.PreparedQuestion(
                        "Tell me about a design system you built.",
                        "At my last company I built the payments app's design system from scratch. It cut design time by about a third.",
                        "role",
                        own = true
                    ),
                    PrepResult.PreparedQuestion(
                        "How do you work with engineers?",
                        "I share early sketches and agree the components first.",
                        "role",
                        own = false
                    ),
                    PrepResult.PreparedQuestion(
                        "What is your expected salary?",
                        "I'd like to understand the role fully first.",
                        "out_of_scope",
                        own = false
                    )
                ),
                stories = listOf(PrepResult.Story("The payments redesign", "Checkout drop-off fell after we made the flow simpler.")),
                askThem = listOf("How big is the design team?", "What would success look like in six months?"),
                missingInfo = listOf(PrepResult.MissingInfo("notice", "What is your notice period?"))
            )
        )
    )

    @Test
    @Config(qualifiers = "w411dp-h2200dp-420dpi")
    fun understood() {
        val english = session(understood(false))
        val urdu = session(understood(true))
        shots("understood") {
            val s = if (this@AssistantShotsTest.urdu) urdu else english
            val page by s.page.collectAsState()
            PrepScreen(page, s, box(s), host)
        }
    }

    /** A quick question answered by speaking, while it records: Cancel and Done under its field. */
    @Test
    @Config(qualifiers = "w411dp-h2200dp-420dpi")
    fun understoodQuickRecording() {
        val english = session(understood(false)).also { it.startVoice("extra", quick = "notice") }
        val urdu = session(understood(true)).also { it.startVoice("extra", quick = "notice") }
        shots("understood-quick-recording") {
            val s = if (this@AssistantShotsTest.urdu) urdu else english
            val page by s.page.collectAsState()
            PrepScreen(page, s, box(s), host)
        }
    }

    /**
     * Each quick question's own line under it: a spoken answer that couldn't be heard (red, with its field), and the
     * note that speaking isn't available right now under the next one (the microphones go).
     */
    @Test
    @Config(qualifiers = "w411dp-h2200dp-420dpi")
    fun understoodQuickLines() {
        fun lines(urdu: Boolean): PrepSession {
            val prep = understood(urdu)
            val build = prep.build!!
            val questions = if (urdu) {
                listOf(
                    PrepResult.MissingInfo("notice", "آپ کا نوٹس پیریڈ کتنا ہے؟"),
                    PrepResult.MissingInfo("salary", "آپ کتنی تنخواہ کی توقع رکھتے ہیں؟")
                )
            } else {
                listOf(
                    PrepResult.MissingInfo("notice", "What is your notice period?"),
                    PrepResult.MissingInfo("salary", "What salary do you expect?")
                )
            }
            val data = FakeGetReady()
            val s = session(prep.copy(build = build.copy(result = build.result!!.copy(missingInfo = questions))), data, urdu)
            data.refuse["words p1"] = FakeGetReady.refusal(422, """{"code":"voice_unreadable"}""")
            s.startVoice("extra", quick = "notice")
            s.sendVoice()
            data.refuse["words p1"] = FakeGetReady.refusal(503, """{"code":"voice_not_set_up"}""")
            s.startVoice("extra", quick = "salary")
            s.sendVoice()
            check(s.page.value.quickLines.keys == setOf("notice", "salary")) { "both lines: ${s.page.value.quickLines}" }
            return s
        }
        val english = lines(false)
        val urdu = lines(true)
        shots("understood-quick-lines") {
            val s = if (this@AssistantShotsTest.urdu) urdu else english
            val page by s.page.collectAsState()
            PrepScreen(page, s, box(s), host)
        }
    }

    // ---- practice ---------------------------------------------------------------------------------------------------

    private val practiceActions = object : PracticeActions {
        override fun next() = Unit
        override fun done() = Unit
        override fun retry() = Unit
        override fun urduFirst() = Unit
        override fun inEnglish() = Unit
        override fun hintMore() = Unit
        override fun explain() = Unit
        override fun repeat() = Unit
        override fun setSlower(on: Boolean) = Unit
        override fun end() = Unit
        override fun again(questions: List<com.echoledger.mobile.assist.PracticeQuestion>?) = Unit
        override fun startCall() = Unit
        override fun close() = Unit
    }

    private val question = PracticeEvent.Question("q-2", "o-2", 2, 8, "Tell me about a design system you built.", prepared = true)
    private val prepared =
        "At my last company I built the payments app's ⟦design system⟧ from scratch. It cut ⟦design time⟧ by about a third."

    private fun feedback(urdu: Boolean) = PracticeUi(
        phase = PracticePhase.Feedback,
        question = question,
        spoke = true,
        heard = "So at my last job I, um, built the design system for the payments app and it, like, helped the team a lot.",
        feedback = PracticeEvent.Feedback(
            "q-2",
            1,
            if (urdu) "آپ نے اپنے کام سے ایک واضح مثال دی۔" else "You gave a clear example from your own work.",
            if (urdu) "نتیجہ پہلے بتائیں: کتنا وقت بچا۔" else "Say the result first: how much time it saved.",
            "I built the payments app's design system from scratch, and it cut design time by about a third.",
            "\"it helped the team a lot\" → \"it saved the team a lot of time\"",
            120,
            176,
            6,
            prepared
        ),
        prepared = prepared,
        asked = 2,
        total = 8,
        wpms = listOf(176)
    )

    @Test
    @Config(qualifiers = "w411dp-h1400dp-420dpi")
    fun practiceFeedback() = shots("practice-feedback") { PracticeScreen(feedback(urdu), practiceActions) }

    @Test
    fun practiceQuestion() = shots("practice-question") {
        PracticeScreen(
            PracticeUi(
                phase = PracticePhase.Question,
                question = question,
                prepared = prepared,
                hintStep = 1,
                pauseTip = true,
                listeningSinceMs = 0,
                asked = 2,
                total = 8
            ),
            practiceActions,
            now = { 4_000L }
        )
    }

    @Test
    fun practiceExplain() = shots("practice-explain") {
        PracticeScreen(
            PracticeUi(
                phase = PracticePhase.Question,
                question = question,
                suggestionId = "g-2",
                suggestion = "Say what you built and what it changed.\n" +
                    "Urdu: وہ پوچھ رہے ہیں کہ آپ نے کون سا ڈیزائن سسٹم بنایا اور اس سے کیا فرق پڑا۔",
                explain = true,
                listeningSinceMs = 0,
                asked = 2,
                total = 8
            ),
            practiceActions,
            now = { 4_000L }
        )
    }

    @Test
    fun practiceDone() = shots("practice-done") {
        PracticeScreen(
            PracticeUi(
                phase = PracticePhase.Done,
                asked = 8,
                total = 8,
                wentWell = if (urdu) {
                    listOf("آپ نے اپنے کام سے ایک واضح مثال دی۔", "آپ کا تعارف مختصر اور پرسکون تھا۔")
                } else {
                    listOf("You gave a clear example from your own work.", "Your introduction was short and calm.")
                },
                log = listOf(
                    com.echoledger.mobile.ui.v2.assistant.PracticeRecord("q-7", "What is your expected salary?", prepared = true),
                    com.echoledger.mobile.ui.v2.assistant.PracticeRecord("q-8", "Why do you want to leave your job?", prepared = true)
                )
            ),
            practiceActions,
            canStartCall = true
        )
    }

    // ---- share and plan ---------------------------------------------------------------------------------------------

    @Test
    fun shareChooser() = shots("share-chooser") {
        EchoTopBar(stringResource(R.string.ca_share_title))
        ShareChooserBody(ShareStep.Choose(comingUp(urdu)), {}, { _, _ -> }, {}, whenOf = { "23 Dec, 15:00" })
    }

    private val plan = PlanState(
        name = "Pro",
        key = "pro",
        limits = mapOf(
            "get_ready" to LimitDto(limit = 30, used = 2, usedUnits = 2.5),
            "go_deeper" to LimitDto(limit = 10, used = 3)
        ),
        callAssistant = CallAssistantDto(tiers = listOf("light", "standard"), features = listOf("screen_help", "project_folder"))
    )

    @Test
    fun planRows() = shots("plan-rows") {
        EchoTopBar(stringResource(R.string.v2_up_plans))
        AssistantPlanSection(plan, on = true)
    }
}
