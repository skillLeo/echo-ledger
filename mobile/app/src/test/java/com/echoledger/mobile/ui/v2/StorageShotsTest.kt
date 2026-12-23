package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.R
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.FreeUpDto
import com.echoledger.mobile.data.FreeUpItemDto
import com.echoledger.mobile.data.FreeUpItemsDto
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.StorageBreakdownDto
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.data.StoragePlanDto
import com.echoledger.mobile.overlay.NotRecordedBannerContent
import com.echoledger.mobile.overlay.PillToolbar
import com.echoledger.mobile.overlay.PillView
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSheetContent
import com.echoledger.mobile.ui.v2.components.LocalHeaderBanner
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.library.LibraryState
import com.echoledger.mobile.ui.v2.library.RecordingHead
import com.echoledger.mobile.ui.v2.library.TranscriptState
import com.echoledger.mobile.ui.v2.library.UploadRow
import com.echoledger.mobile.ui.v2.library.V2LibraryContent
import com.echoledger.mobile.ui.v2.library.V2RecordingContent
import com.echoledger.mobile.ui.v2.settings.SettingsPageFrame
import com.echoledger.mobile.ui.v2.settings.StoragePage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.RecordSheetActions
import com.echoledger.mobile.ui.v2.shell.RecordSheetState
import com.echoledger.mobile.ui.v2.shell.V2RecordSheetBody
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.storage.AudioTrashLine
import com.echoledger.mobile.ui.v2.storage.FreeUpBody
import com.echoledger.mobile.ui.v2.storage.FreeUpView
import com.echoledger.mobile.ui.v2.storage.HeaderStorageBanner
import com.echoledger.mobile.ui.v2.storage.HeldSummary
import com.echoledger.mobile.ui.v2.storage.StorageFullBody
import com.echoledger.mobile.ui.v2.storage.getMoreWords
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import java.time.ZonedDateTime
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * STO-C on the phone in English and Urdu, light and dark: Settings › Storage (normal, near full, full with recordings
 * waiting on this phone), the banner under the header at warning, urgent and full, the once-a-day "Storage full" sheet,
 * Free up space, a recording kept on this phone, and audio in the Trash. Written to docs/design/screens/phone/sto-c when
 * recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi")
class StorageShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/sto-c")
    private val record = System.getProperty("roborazzi.test.record") == "true"
    private val now = ZonedDateTime.parse("2026-11-17T12:00:00+05:00[Asia/Karachi]")
    private val gb = StorageRules.GB
    private val mb = StorageRules.MB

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

    /** [page] behind, dimmed as behind a sheet, and [sheet] at the bottom. */
    private fun sheet(page: @Composable (Boolean) -> Unit, sheet: @Composable (Boolean) -> Unit) = screen { urdu ->
        page(urdu)
        Box(Modifier.fillMaxSize().background(Color.Black.copy(alpha = 0.32f)))
        Box(Modifier.fillMaxSize(), contentAlignment = Alignment.BottomCenter) { sheet(urdu) }
    }

    private fun shoot(name: String, english: String, urdu: String) {
        variants.forEach { (d, l) ->
            dark = d
            language = l
            round++
            val words = if (l == EchoLanguage.Urdu) urdu else english
            pumpUntil("\"$words\"") { compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty() }
            if (record) compose.onRoot().captureRoboImage(File(out, "$name-${variantName(d, l)}.png").path)
        }
    }

    private fun info(
        used: Long,
        total: Long?,
        level: String,
        hours: Double?,
        plan: StoragePlanDto,
        bonus: Long = 0,
        addon: Long = 0,
        addons: Boolean = false,
        trash: Long = 96 * mb
    ) = StorageInfoDto(
        usedBytes = used,
        totalBytes = total,
        freeBytes = total?.let { (it - used).coerceAtLeast(0) },
        percent = total?.let { used * 100.0 / it },
        level = level,
        hoursLeft = hours,
        bytesPerHour = 14 * mb,
        breakdown = StorageBreakdownDto(audio = used - 180 * mb - trash, screens = 140 * mb, files = 40 * mb, trash = trash),
        plan = plan,
        bonusBytes = bonus,
        addonBytes = addon,
        addonsAllowed = addons,
        fullDeviceDays = 7
    )

    private val free = StoragePlanDto("free", "Free", 2 * gb)
    private val pro = StoragePlanDto("pro", "Pro", 10 * gb)

    private val normal get() = info(1_181_116_006, 2 * gb, "ok", 62.4, free)
    private val near get() = info(13_743_895_347, 16 * gb, "notice", 172.0, pro, bonus = 1 * gb, addon = 5 * gb, addons = true).copy(
        // A running add-on under Extra storage, with its end (STO-D).
        addons = listOf(
            com.echoledger.mobile.data.StorageAddonDto(
                7,
                "+5 GB",
                5 * gb,
                "month",
                "2026-12-15T10:00:00+00:00",
                "2027-01-15T10:00:00+00:00"
            )
        )
    )
    private val warning get() = info(1_932_735_283, 2 * gb, "warning", 14.6, free)
    private val urgent get() = info(2_040_109_465, 2 * gb, "urgent", 7.2, free)
    private val full get() = info(2 * gb, 2 * gb, "full", 0.0, free)

    @Composable
    private fun Page(storage: StorageInfoDto, held: HeldSummary? = null, addons: com.echoledger.mobile.data.StorageAddonsDto? = null) {
        StoragePage(
            load = { StorageDto(recordingsBytes = storage.breakdown.audio, recordingsCount = 214, retentionDays = 30) },
            planStorage = null,
            keepHours = 168,
            highlight = null,
            onBack = {},
            storage = storage,
            held = held,
            onFreeUp = {},
            onGetMore = {},
            onChangePlan = {},
            loadAddons = { addons }
        )
    }

    /** Settings' list with Storage's own row, its line the storage now ([storage]) and how long recordings are kept. */
    @Composable
    private fun SettingsList(storage: StorageInfoDto) {
        androidx.compose.runtime.LaunchedEffect(storage) { com.echoledger.mobile.net.StorageWatch.take(app, storage) }
        com.echoledger.mobile.ui.v2.settings.V2SettingsRoot(
            com.echoledger.mobile.data.AppSettings(),
            com.echoledger.mobile.ui.v2.shell.ProfileState.Ready(
                com.echoledger.mobile.ui.v2.shell.Profile(
                    name = "Ayesha Siddiqui",
                    email = "ayesha@example.com",
                    plan = "Pro",
                    usedMinutes = null,
                    monthlyMinutes = null,
                    storageBytes = storage.usedBytes,
                    recordings = 214,
                    retentionDays = 30
                )
            ),
            true,
            {},
            {},
            { _, _ -> },
            {},
            {}
        )
    }

    @Composable
    private fun Library(urdu: Boolean, uploads: List<UploadRow> = emptyList()) {
        val locale = if (urdu) Locale.forLanguageTag("ur-PK") else Locale.UK
        val rows = LibraryModel.rows(V2Fixtures.library(urdu), emptySet(), "", now, v2Text, locale)
        V2LibraryContent(
            state = LibraryState.Ready(rows, uploads, offline = false, anyAtAll = true),
            query = "",
            onQuery = {},
            views = emptySet(),
            onToggleView = {},
            initials = if (urdu) "ع" else "AS",
            onOpen = {},
            onDelete = {},
            onRetryUpload = {},
            onRetry = {},
            onTrash = {},
            onAccount = {}
        )
    }

    @Composable
    private fun WithBanner(banner: StorageRules.Banner, storage: StorageInfoDto, content: @Composable () -> Unit) {
        val header: @Composable () -> Unit = {
            HeaderStorageBanner(banner, storage, {}, {}, onClose = if (StorageRules.closable(banner)) ({}) else null)
        }
        CompositionLocalProvider(LocalHeaderBanner provides header) { content() }
    }

    @Test
    fun theSettingsListWithStorageOnItsOwnRow() {
        screen { SettingsList(info(1_288_490_189, 10 * gb, "ok", 80.0, pro)) }
        shoot("settings-list-normal", "1.2\u00A0GB of 10\u00A0GB used · kept 30 days", "30 دن تک رکھی جاتی ہیں")
    }

    @Test
    fun theSettingsListWhenStorageIsFull() {
        screen { SettingsList(full) }
        shoot("settings-list-full", "2\u00A0GB of 2\u00A0GB used · kept 30 days", "30 دن تک رکھی جاتی ہیں")
    }

    /** The whole page, top to bottom, on a phone tall enough to hold it. */
    @Test
    @Config(sdk = [34], qualifiers = "w393dp-h1760dp-xhdpi")
    fun theStoragePageTopToBottom() {
        val renewal = com.echoledger.mobile.data.StorageAddonDto(
            8,
            "+5 GB",
            5 * gb,
            "month",
            "2027-01-15T10:00:00+00:00",
            "2027-02-15T10:00:00+00:00"
        )
        screen {
            Page(
                near,
                HeldSummary(2, 18 * mb),
                com.echoledger.mobile.data.StorageAddonsDto(allowed = true, active = near.addons, upcoming = listOf(renewal))
            )
        }
        shoot("storage-page-full-length", "When storage is full", "اسٹوریج بھر جانے پر")
    }

    @Test
    fun theStoragePage() {
        screen { Page(normal) }
        shoot("storage-normal", "about 62 hours of calls left", "تقریباً 62 گھنٹے")
    }

    @Test
    fun theStoragePageNearFull() {
        screen { Page(near) }
        shoot("storage-near", "You've used 80% of your storage", "80% استعمال")
    }

    @Test
    fun theStoragePageWhenFull() {
        screen { Page(full, HeldSummary(2, 15_309_209)) }
        shoot("storage-full", "Waiting on this phone", "اس فون پر انتظار میں")
    }

    @Test
    fun theWarningBanner() {
        screen { urdu -> WithBanner(StorageRules.Banner.WARNING, warning) { Library(urdu) } }
        shoot("banner-warning", "Storage almost full", "اسٹوریج تقریباً بھر گئی ہے")
    }

    @Test
    fun theUrgentBanner() {
        screen { urdu -> WithBanner(StorageRules.Banner.URGENT, urgent) { Library(urdu) } }
        shoot("banner-urgent", "Storage almost full", "اسٹوریج تقریباً بھر گئی ہے")
    }

    @Test
    fun theFullBanner() {
        screen { urdu -> WithBanner(StorageRules.Banner.FULL, full) { Library(urdu) } }
        shoot("banner-full", "Storage full: new recordings", "اسٹوریج بھر گئی ہے")
    }

    @Test
    fun theFullSheet() {
        var freeUp = 0
        var more = 0
        var later = 0
        sheet(
            page = { urdu -> WithBanner(StorageRules.Banner.FULL, full) { Library(urdu) } },
            sheet = {
                EchoSheetContent(stringResource(R.string.sto_full_title), onClose = {}) {
                    StorageFullBody(getMoreWords(full), onFreeUp = { freeUp++ }, onGetMore = { more++ }, onNotNow = { later++ })
                }
            }
        )
        shoot("full-sheet", "New recordings stay on this phone", "نئی ریکارڈنگز اس فون پر رہتی ہیں")
        language = EchoLanguage.English
        round++
        compose.waitForIdle()
        compose.onAllNodesWithText("Free up space")[1].performClick()
        compose.onAllNodesWithText("Upgrade")[1].performClick()
        compose.onNodeWithText("Not now").performClick()
        assertEquals(Triple(1, 1, 1), Triple(freeUp, more, later))
    }

    private val preview = FreeUpDto(
        preview = true,
        items = FreeUpItemsDto(
            oldAudio = FreeUpItemDto(38, 1_181_116_006, freesNow = false),
            largeImports = FreeUpItemDto(3, 272_629_760, freesNow = false),
            emptyTrash = FreeUpItemDto(6, 209_715_200, freesNow = true, permanent = true)
        )
    )

    @Test
    fun freeUpSpace() {
        var view by mutableStateOf(FreeUpView(preview = preview, loading = false, oldAudio = true, largeImports = true))
        sheet(
            page = { _ -> Page(full) },
            sheet = {
                EchoSheetContent(stringResource(R.string.sto_free_up), onClose = {}) {
                    FreeUpBody(
                        view,
                        onDays = { view = view.copy(days = it) },
                        onOldAudio = { view = view.copy(oldAudio = it) },
                        onLargeImports = { view = view.copy(largeImports = it) },
                        onEmptyTrash = { view = view.copy(emptyTrash = it) },
                        onFree = {},
                        onRetry = {}
                    )
                }
            }
        )
        shoot("free-up", "Free 1.4 GB", "1.4 GB")
        language = EchoLanguage.English
        round++
        compose.waitForIdle()
        // The sum follows the choices; none chosen, the button is off.
        compose.onNodeWithText("Empty Trash").performClick()
        compose.onNodeWithText("Free 1.5 GB").assertExists()
        compose.onNodeWithText("Empty Trash").performClick()
        compose.onNodeWithText("Delete old audio of transcribed recordings").performClick()
        compose.onNodeWithText("Delete audio of large imported files you've already transcribed").performClick()
        compose.onNodeWithText("Free up").assertExists()
        assertEquals(0L, view.chosenBytes)
        assertTrue(compose.onAllNodesWithText("Can't be undone", substring = true).fetchSemanticsNodes().isNotEmpty())
    }

    @Test
    fun aRecordingKeptOnThisPhone() {
        screen { urdu ->
            Library(
                urdu,
                uploads = listOf(
                    UploadRow("h1", if (urdu) "علی رضا" else "Ali Raza", "12:04", "whatsapp", "Ali Raza", false, StorageRules.HELD),
                    UploadRow(
                        "h2",
                        if (urdu) "بلال ٹریڈرز" else "Bilal Traders",
                        "31:40",
                        "phone_call",
                        "Bilal Traders",
                        false,
                        StorageRules.HELD,
                        heldTooLong = true
                    )
                )
            )
        }
        shoot("row-device-only", "On this phone only", "صرف اس فون پر")
    }

    @Composable
    private fun RecordingPage(urdu: Boolean, head: RecordingHead) {
        val lines = listOf(
            SegmentDto(
                0,
                "Ali",
                0,
                9_000,
                if (urdu) "السلام علیکم، کل والی بات پر بات کر لیں؟" else "Assalam o alaikum, can we go over yesterday's order?"
            ),
            SegmentDto(
                1,
                "Client",
                9_000,
                21_000,
                if (urdu) "جی ضرور، قیمت وہی رہے گی۔" else "Sure, the price stays the same as last month."
            )
        )
        V2RecordingContent(
            item = V2Fixtures.library(urdu).first(),
            transcript = TranscriptState.Lines(lines),
            positionMs = 0,
            durationMs = 728_000,
            playing = false,
            speed = 1f,
            onPlayPause = {},
            onSeek = {},
            onSpeed = {},
            onShare = {},
            onDelete = {},
            onRetry = {},
            onBack = {},
            head = head
        )
    }

    @Test
    fun audioInTheTrash() {
        screen { urdu ->
            RecordingPage(
                urdu,
                RecordingHead(showPlayer = false, audioTrash = {
                    AudioTrashLine(gone = false, restoring = false, onRestore = {})
                })
            )
        }
        shoot("audio-trash", "Audio is in the Trash", "آڈیو ردی میں ہے")
    }

    @Test
    fun theBannerOnARecording() {
        screen { urdu -> WithBanner(StorageRules.Banner.URGENT, urgent) { RecordingPage(urdu, RecordingHead()) } }
        shoot("banner-recording", "Storage almost full", "اسٹوریج تقریباً بھر گئی ہے")
    }

    @Test
    fun theBannerOnASettingsPage() {
        screen {
            WithBanner(StorageRules.Banner.FULL, full) {
                SettingsPageFrame(stringResource(R.string.v2_set_page_language), onBack = {}) {
                    EchoGroupCard(Modifier.padding(top = EchoTokens.Space.s8)) {
                        EchoSettingRow(
                            stringResource(R.string.v2_set_page_language),
                            value = if (language ==
                                EchoLanguage.Urdu
                            ) {
                                "اردو"
                            } else {
                                "English"
                            }
                        )
                    }
                }
            }
        }
        shoot("banner-settings", "Storage full: new", "اسٹوریج بھر گئی ہے")
    }

    @Test
    fun theStoragePageWithTheSafetyNetOff() {
        screen { Page(info(2 * gb, 2 * gb, "full", 0.0, free).copy(fullDeviceDays = 0)) }
        shoot("storage-full-off", "new calls aren't recorded", "نئی کالز ریکارڈ نہیں ہوتیں")
    }

    @Test
    fun recordSaysStorageAlmostFull() {
        val actions = RecordSheetActions({}, {}, {}, {}, {}, {}, {})
        sheet(
            page = { urdu -> WithBanner(StorageRules.Banner.URGENT, urgent) { Library(urdu) } },
            sheet = {
                EchoSheetContent(stringResource(R.string.v2_rs_title), onClose = {}) {
                    V2RecordSheetBody(RecordSheetState(false, false, null, storage = stringResource(R.string.sto_note_almost)), actions, {})
                }
            }
        )
        shoot("record-almost-full", "Storage almost full", "اسٹوریج تقریباً بھر گئی ہے")
    }

    @Test
    fun thePillSaysStorageFull() {
        screen { _ ->
            // The pill floats over other apps (92 % opaque); drawn on the plain page so its words read clearly.
            val words = stringResource(R.string.sto_note_full)
            Column(
                Modifier.fillMaxSize().padding(EchoTokens.Space.s16),
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16, Alignment.CenterVertically),
                horizontalAlignment = Alignment.End
            ) {
                PillView(PillState(elapsedMs = 252_000, call = true, storage = words))
                PillToolbar(PillState(mode = PillState.Mode.MENU, elapsedMs = 252_000, call = true, storage = words))
            }
        }
        shoot("pill-storage-full", "Storage full", "اسٹوریج بھر گئی ہے")
    }

    @Test
    fun aCallNotRecorded() {
        screen { urdu ->
            Library(urdu)
            Box(Modifier.fillMaxWidth().padding(top = EchoTokens.Space.s8)) {
                NotRecordedBannerContent(onFreeUp = {}, Modifier.padding(horizontal = EchoTokens.Space.s16))
            }
        }
        shoot("not-recorded", "Not recorded · storage full", "ریکارڈ نہیں ہوئی")
    }
}
