package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Folder
import androidx.compose.material.icons.outlined.Notifications
import androidx.compose.material.icons.outlined.Person
import androidx.compose.material.icons.outlined.VideoLibrary
import androidx.compose.material.icons.rounded.Folder
import androidx.compose.material.icons.rounded.Notifications
import androidx.compose.material.icons.rounded.Person
import androidx.compose.material.icons.rounded.VideoLibrary
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onRoot
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.PlaceNames
import com.echoledger.mobile.ui.design.NavTab
import com.echoledger.mobile.ui.v2.components.EchoBottomBar
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.AccountEntry
import com.echoledger.mobile.ui.v2.shell.EchoRecordButton
import com.echoledger.mobile.ui.v2.shell.LocalAccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.V2Tab
import com.echoledger.mobile.ui.v2.shell.barDestination
import com.echoledger.mobile.ui.v2.shell.barLabels
import com.echoledger.mobile.ui.v2.shell.barWords
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.CardsActions
import com.echoledger.mobile.ui.v2.workspace.V2ProjectCards
import com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Pictures of the place that holds the projects under its new name ([PlaceNames], `md_people` on), on the narrowest phone:
 * the bottom bar, the page itself, a project's way back to it, and the classic bottom bar. In English and Urdu, light and
 * dark. Written to docs/design/screens/phone/people-name when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h720dp-xhdpi")
class PlaceNamesShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/people-name")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val whole = mapOf(EchoLanguage.English to "People & projects", EchoLanguage.Urdu to "لوگ اور پروجیکٹ")

    private fun page(content: @Composable () -> Unit) = show {
        key(round) {
            EchoV2Theme(darkTheme = dark, language = language) {
                CompositionLocalProvider(
                    LocalEchoToasts provides rememberEchoToastState(),
                    LocalAccountEntry provides AccountEntry("AK") {},
                    LocalPeopleNames provides true
                ) { Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) { content() } }
            }
        }
    }

    /** Each picture shows the new name, or it is not taken. */
    private fun each(name: String, languages: List<EchoLanguage> = listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
        for (l in languages) {
            for (d in listOf(false, true)) {
                dark = d
                language = l
                round++
                val new = whole.getValue(l)
                pumpUntil("$new on $name") {
                    compose.onAllNodes(hasText(new) or hasContentDescription(new)).fetchSemanticsNodes().isNotEmpty()
                }
                compose.waitForIdle()
                val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
                if (record) compose.onRoot().captureRoboImage(File(out, "$name-$variant.png").path)
            }
        }
    }

    @Test
    fun theBottomBar() {
        page {
            Column(Modifier.fillMaxSize(), verticalArrangement = Arrangement.Bottom) {
                val tabs = listOf(V2Tab.Library, V2Tab.Projects, V2Tab.Ask, V2Tab.Activity)
                EchoBottomBar(
                    destinations = tabs.map { barDestination(it, barLabels(), barWords()) },
                    selectedKey = V2Tab.Projects.name,
                    onSelect = {},
                    centreAt = 2,
                    centre = { EchoRecordButton(recording = false, onTap = {}, onLongPress = {}) }
                )
            }
        }
        each("bar")
    }

    @Test
    fun allProjects() {
        val live = listOf(
            ClientDto("b", "Bilal Traders", pinned = true, sessionCount = 12),
            ClientDto("a", "Acme Holdings", sessionCount = 7),
            ClientDto("r", "Rehman and Sons Textiles", sessionCount = 4)
        )
        page { V2ProjectCards(live, emptyList(), emptyList(), CardsActions(onOpen = {}, onNew = {}, onRequests = {})) }
        each("page")
    }

    @Test
    fun aProjectsWayBack() {
        WorkspaceFixtures.serve(server, vm, app)
        page {
            V2WorkspaceScreen(
                vm,
                WorkspaceFixtures.FOLDER,
                onBack = {},
                onOpenProject = {},
                onOpenRecording = {},
                onOpenAt = { _, _ -> }
            )
        }
        each("way-back")
    }

    @Test
    fun theClassicBottomBar() {
        val on = mapOf(PlaceNames.FLAG to true)
        page {
            Column(Modifier.fillMaxSize(), verticalArrangement = Arrangement.Bottom) {
                com.echoledger.mobile.ui.design.EchoBottomBar(
                    tabs = listOf(
                        NavTab("library", "Library", Icons.Outlined.VideoLibrary, Icons.Rounded.VideoLibrary),
                        NavTab(
                            "clients",
                            PlaceNames.classicBar(on),
                            Icons.Outlined.Folder,
                            Icons.Rounded.Folder,
                            name = PlaceNames.classic(on)
                        ),
                        NavTab("activity", "Activity", Icons.Outlined.Notifications, Icons.Rounded.Notifications),
                        NavTab("you", "You", Icons.Outlined.Person, Icons.Rounded.Person)
                    ),
                    current = "clients",
                    onSelect = {},
                    onReselect = {},
                    recording = false,
                    onRecord = {},
                    onRecordLongPress = {}
                )
            }
        }
        each("classic-bar", listOf(EchoLanguage.English))
    }
}
