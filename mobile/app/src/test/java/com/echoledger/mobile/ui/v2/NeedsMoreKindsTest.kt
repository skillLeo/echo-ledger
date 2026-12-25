package com.echoledger.mobile.ui.v2

import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.calls.MissedItem
import com.echoledger.mobile.calls.SkippedCalls
import com.echoledger.mobile.core.ReadyChip
import com.echoledger.mobile.data.ActivityItemDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.ActivityBadge
import com.echoledger.mobile.ui.v2.home.HomeModel
import com.echoledger.mobile.ui.v2.home.LibraryTop
import com.echoledger.mobile.ui.v2.home.LibraryTopActions
import com.echoledger.mobile.ui.v2.home.NeedsAction
import com.echoledger.mobile.ui.v2.home.NeedsBanner
import com.echoledger.mobile.ui.v2.home.V2LibraryTop
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Needs action says what the computer's Home says too (bugs/PARITY.md section 3): short calls skipped in the last day
 * and the notifications that need the person, after calls waiting, uploads and transcripts; Review opens Activity.
 */
class NeedsMoreKindsTest : ScreenTest() {
    private var reviewed = 0

    private fun skipped(id: String) = HomeFixtures.waiting(id, "Omar", 4_000, state = SkippedCalls.STATE)

    private fun note(id: String, kind: String, read: Boolean = false, resolved: Boolean = false, missed: String? = null) =
        ActivityItemDto(id, kind, "Title $id", "Body $id", null, read, missedRecordingId = missed, resolved = resolved)

    private fun mine(serverId: String?) =
        MissedItem("ref", "whatsapp", 0, 30, "detection", "The call was not detected", 0, serverId = serverId)

    @Test
    fun skippedShortCallsAndNotificationsThatNeedYouComeAfterTheRest() {
        val failed = HomeFixtures.waiting("r2", "Bilal Ahmed", 61_000, state = "failed")
        val facts = HomeFixtures.facts(pending = listOf(failed, skipped("s1"), skipped("s2"))).copy(noticesNeedingYou = 3)
        val needs = HomeModel.needsAction(facts)
        assertEquals(NeedsAction.FailedUploads(listOf("r2")), needs.first())
        assertEquals(listOf(NeedsAction.Skipped(2), NeedsAction.Notifications(3)), needs.takeLast(2))
        val none = HomeModel.needsAction(HomeFixtures.facts(library = false))
        assertTrue("nothing skipped and nothing unread: neither line", none.isEmpty())
    }

    @Test
    fun theNotificationsThatNeedYouAreTheOnesActivityListsAsNeedingAction() {
        val items = listOf(
            note("a", "transcription_failed"),
            note("b", "budget_reached"),
            note("c", "upgrade_approved"),
            note("d", "transcript_ready"),
            note("e", "transcription_failed", read = true),
            note("f", "upload_failed", resolved = true),
            note("g", "missed_recording", missed = "row-1")
        )
        assertEquals(4, ActivityBadge.notifications(items, emptyList()))
        assertEquals("this phone's own missed recording counts once", 4, ActivityBadge.notifications(items, listOf(mine("row-1"))))
        assertEquals("one the server hasn't got yet counts too", 5, ActivityBadge.notifications(items, listOf(mine(null))))
        assertEquals(0, ActivityBadge.notifications(null, emptyList()))
    }

    private fun show(banner: NeedsBanner, language: EchoLanguage = EchoLanguage.English) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            val actions = LibraryTopActions({}, {}, {}, {}, {}, onFix = {}, onReview = { reviewed++ }, onRetryUploads = {})
            V2LibraryTop(emptyList(), setupHidden = true, banner = banner, actions = actions)
        }
    }

    @Test
    fun theLibraryBannerSaysSoAndReviewOpensActivity() {
        val banner = LibraryTop.banner(ReadyChip.READY, listOf(NeedsAction.Skipped(2), NeedsAction.Notifications(1)))!!
        assertEquals(NeedsBanner(NeedsBanner.Kind.Skipped, 2, 1), banner)
        show(banner)
        compose.onNodeWithText("2 short calls were skipped in the last day · 1 more").assertExists()
        compose.onNodeWithText("Review").performClick()
        assertEquals(1, reviewed)
        val hidden = mapOf(NeedsBanner.Kind.Skipped to 2)
        val next = LibraryTop.banner(ReadyChip.READY, listOf(NeedsAction.Skipped(2), NeedsAction.Notifications(1)), hidden = hidden)
        assertEquals("× on the skipped line shows the next", NeedsBanner(NeedsBanner.Kind.Notifications, 1, 0), next)
    }

    @Test
    fun inUrduTheNotificationsLineIsInUrdu() {
        show(LibraryTop.banner(ReadyChip.READY, listOf(NeedsAction.Notifications(1)))!!, EchoLanguage.Urdu)
        compose.onNodeWithText("1 اطلاع آپ کی منتظر ہے").assertExists()
    }
}
