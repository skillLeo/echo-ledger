package com.echoledger.mobile.ui.v2

import android.content.res.Configuration
import androidx.compose.material3.Text
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.R
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * UX-11 and UX-16 part 2 on the narrowest phone (360 dp), English and Urdu, light and dark, at the phone's text size
 * and the largest: Settings in two levels (the root's nine groups under the profile card; a group's page with each of
 * its pages a titled section; Account & plan with Profile, the plan, Sign-in & security, Your data and Devices; a
 * search result opening its group at the setting) and the Library's line 2 with a state in place of the snippet.
 * Written to docs/design/screens/phone/ux-11 when recording, otherwise only drawn.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi")
class SettingsTwoLevelsShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/ux-11")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var scale by mutableFloatStateOf(1f)
    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val classic = ClassicScreens(
        home = { Text("") },
        library = { Text("") },
        live = { Text("") },
        ask = { Text("") },
        settings = { Text("") },
        upgrade = {}
    )

    private val v2 = UiFlags(
        mapOf("ui_v2.shell" to true, "ui_v2.library" to true, "ui_v2.live" to true, "ui_v2.ask" to true, "ui_v2.settings" to true)
    )

    private fun sample(name: String) = File("../../docs/api-samples/$name.json").readText()

    @Before
    fun seed() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        // No account language, so the pictures keep the language each one is drawn in.
        // A real-looking person in the pictures, not the sample's placeholder.
        val account = sample("account").replace("\"language\": \"en\"", "\"language\": null")
            .replace("Sample Owner", PROFILE_NAME).replace("sample@example.test", PROFILE_EMAIL)
        server.on("GET", "/api/account", FakeServer.json(200, account))
        server.on("GET", "/api/account/security", FakeServer.json(200, sample("account_security")))
        val storage = """{"recordings_bytes": 1500000000, "recordings_count": 12, "retention_days": 30}"""
        server.on("GET", "/api/storage", FakeServer.json(200, storage))
        val today = java.time.OffsetDateTime.now().withHour(9).withMinute(0).withSecond(0).withNano(0)
        fun at(daysAgo: Long) = today.minusDays(daysAgo).toString()
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(
                200,
                ServerFixtures.libraryPage(
                    listOf(
                        ServerFixtures.libraryItem("01JA", title = "Bilal Traders", startedAt = at(0), finalStatus = null),
                        ServerFixtures.libraryItem(
                            "01JB",
                            title = "Weekly sync",
                            sourceApp = "zoom",
                            startedAt = at(0),
                            finalStatus = "processing",
                            client = "Rehman Textiles"
                        ),
                        ServerFixtures.libraryItem(
                            "01JC",
                            title = "Shopping list",
                            sourceApp = "voice_note",
                            startedAt = at(1),
                            client = null
                        ),
                        ServerFixtures.libraryItem("01JD", title = "Karachi Cargo", sourceApp = "google_meet", startedAt = at(2))
                    )
                )
            )
        )
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0}"""))
        runBlocking {
            app.graph.library.refresh()
            app.graph.settings.update {
                // A plan with its real limits: the minutes once (the bar), the storage, the devices as Devices' count.
                val limits = mapOf(
                    "monthly_minutes" to com.echoledger.mobile.data.LimitDto(300, 120),
                    "storage_bytes" to com.echoledger.mobile.data.LimitDto(5_000_000_000, 1_500_000_000),
                    "devices" to com.echoledger.mobile.data.LimitDto(5, 3)
                )
                val plan = PlanState(name = "Pro", key = "pro", usedMinutes = 120, monthlyMinutes = 300, limits = limits)
                it.copy(setupCardHidden = true, recordHintDone = true, plan = plan)
            }
        }
    }

    private val variants = listOf(
        Triple(false, EchoLanguage.English, 1f),
        Triple(true, EchoLanguage.English, 1f),
        Triple(false, EchoLanguage.Urdu, 1f),
        Triple(true, EchoLanguage.Urdu, 1f),
        Triple(false, EchoLanguage.English, 2f),
        Triple(true, EchoLanguage.English, 2f),
        Triple(false, EchoLanguage.Urdu, 2f),
        Triple(true, EchoLanguage.Urdu, 2f)
    )

    private val all = listOf(
        "light-en",
        "dark-en",
        "light-ur",
        "dark-ur",
        "light-en-200",
        "dark-en-200",
        "light-ur-200",
        "dark-ur-200"
    )

    private fun words(id: Int) = V2Testing.resources(language).getString(id)

    private fun shoot(name: String, step: () -> Unit = {}): List<String> {
        show {
            val base = LocalContext.current
            val config = LocalConfiguration.current
            val scaled = remember(scale) { base.createConfigurationContext(Configuration(config).apply { fontScale = scale }) }
            CompositionLocalProvider(LocalDensity provides Density(scaled), LocalConfiguration provides scaled.resources.configuration) {
                key(round) { EchoV2Shell(vm, v2, darkTheme = dark, classic = classic, onSwitchToClassic = {}, language = language) }
            }
        }
        val drawn = mutableListOf<String>()
        for ((d, l, s) in variants) {
            dark = d
            language = l
            speak(l)
            scale = s
            round++
            compose.waitForIdle()
            compose.waitUntil(5_000) { compose.onAllNodes(isHeading()).fetchSemanticsNodes().isNotEmpty() }
            step()
            compose.waitForIdle()
            val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}${if (s > 1f) "-200" else ""}"
            if (record) captureScreenRoboImage(File(out, "$name-$variant.png").path)
            drawn += variant
        }
        return drawn
    }

    /** The account sheet › Settings (every avatar opens the account sheet). */
    private fun openSettings() {
        // Signed in with a name, the avatar is heard as Account and the name.
        val avatar = hasContentDescription(words(R.string.v2_account), substring = true) and hasClickAction()
        compose.onAllNodes(avatar).onFirst().performClick()
        compose.waitForIdle()
        compose.onAllNodes(hasText(words(R.string.v2_settings))).onFirst().performClick()
        compose.waitUntil(5_000) { compose.onAllNodes(hasText(words(R.string.v2_set_group_recording))).fetchSemanticsNodes().isNotEmpty() }
        // The profile card with the account's name, not its skeleton.
        compose.waitUntil(5_000) { compose.onAllNodes(hasText(PROFILE_NAME, substring = true)).fetchSemanticsNodes().isNotEmpty() }
    }

    /** The root's row of the group titled [title]. */
    private fun openGroup(title: Int) {
        val row = hasText(words(title)) and hasClickAction()
        compose.onAllNodes(hasScrollToIndexAction()).onFirst().performScrollToNode(row)
        // The row's own action, not a touch: at the largest text it is scrolled just into view at the bottom edge, where a
        // toast can lie over it.
        compose.onAllNodes(row).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    @Test
    fun theRoot() = assertEquals(all, shoot("settings-root") { openSettings() })

    @Test
    fun aGroupsPage() = assertEquals(
        all,
        shoot("settings-recording") {
            openSettings()
            openGroup(R.string.v2_set_group_recording)
        }
    )

    @Test
    fun accountAndPlan() = assertEquals(
        all,
        shoot("settings-account") {
            openSettings()
            openGroup(R.string.v2_set_group_account)
            val signIn = hasText(words(R.string.v2_set_page_account)) and isHeading()
            compose.waitUntil(5_000) { compose.onAllNodes(signIn).fetchSemanticsNodes().isNotEmpty() }
        }
    )

    @Test
    fun accountAndPlanFurtherDown() = assertEquals(
        all,
        shoot("settings-account-down") {
            openSettings()
            openGroup(R.string.v2_set_group_account)
            // Sign-in & security comes once the account has loaded.
            val title = hasText(words(R.string.v2_set_page_account)) and isHeading()
            compose.waitUntil(5_000) { compose.onAllNodes(title).fetchSemanticsNodes().isNotEmpty() }
            compose.waitForIdle()
            // Its last control at the bottom, so the whole section shows above it.
            compose.onNode(hasText(words(R.string.v2_data_everywhere)) and hasClickAction()).performScrollTo()
        }
    )

    @Test
    fun privacyAndDataWithYourData() = assertEquals(
        all,
        shoot("settings-privacy") {
            openSettings()
            openGroup(R.string.v2_set_group_privacy)
            // Export and Delete my account in the page, as on the computer: waited for, as the page comes in.
            val delete = hasText(words(R.string.v2_data_delete)) and hasClickAction()
            compose.waitUntil(5_000) { compose.onAllNodes(delete).fetchSemanticsNodes().isNotEmpty() }
            compose.onNode(delete).performScrollTo()
        }
    )

    @Test
    fun aSearchResultOpensItsGroupAtTheSetting() = assertEquals(
        all,
        shoot("settings-search") {
            openSettings()
            compose.onNode(hasSetTextAction()).performTextInput("kept")
            compose.waitForIdle()
            compose.onAllNodes(hasText(words(R.string.v2_set_item_storage_kept)) and hasClickAction()).onFirst().performClick()
            val kept = hasText(words(R.string.v2_set_item_storage_kept)) and isHeading()
            compose.waitUntil(5_000) { compose.onAllNodes(kept).fetchSemanticsNodes().isNotEmpty() }
        }
    )

    @Test
    fun theLibrarysLineTwoWithAState() = assertEquals(
        all,
        shoot("library-states") {
            // At the largest text the rows with a state start the list, so the bottom bar covers none of their line 2.
            if (scale > 1f) {
                val first = hasText("Bilal Traders", substring = true)
                compose.waitUntil(5_000) { compose.onAllNodes(first).fetchSemanticsNodes().isNotEmpty() }
                compose.onAllNodes(hasScrollToIndexAction()).onFirst().performScrollToNode(first)
            }
        }
    )
}
