package com.echoledger.mobile.ui.v2

import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.core.ReadyChip
import com.echoledger.mobile.testsupport.ScreenTest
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
 * A Needs action line's × hides that one until its count changes, as the computer's Home rows (bugs/PARITY.md section
 * 3): the next one shows meanwhile; calls not recorded still just closes.
 */
class NeedsHideTest : ScreenTest() {
    private val waiting = listOf(
        NeedsAction.WaitingDecision(HomeFixtures.waiting("r1", "Omar", 60_000)),
        NeedsAction.WaitingDecision(HomeFixtures.waiting("r2", "Sana", 60_000))
    )
    private val uploads = NeedsAction.FailedUploads(listOf("a", "b", "c"))
    private val hidden = mutableListOf<NeedsBanner>()

    @Test
    fun aHiddenLineStaysHiddenAtItsCountAndTheNextShows() {
        val needs = waiting + uploads
        assertEquals(NeedsBanner(NeedsBanner.Kind.Waiting, 2, 1), LibraryTop.banner(ReadyChip.READY, needs))
        val hide = mapOf(NeedsBanner.Kind.Waiting to 2)
        assertEquals(NeedsBanner(NeedsBanner.Kind.FailedUploads, 3, 0), LibraryTop.banner(ReadyChip.READY, needs, hidden = hide))
        val third = NeedsAction.WaitingDecision(HomeFixtures.waiting("r3", "Bilal", 60_000))
        assertEquals(
            "another call waiting brings it back",
            NeedsBanner(NeedsBanner.Kind.Waiting, 3, 1),
            LibraryTop.banner(ReadyChip.READY, needs + third, hidden = hide)
        )
        assertEquals(
            "everything hidden: no banner",
            null,
            LibraryTop.banner(ReadyChip.READY, needs, hidden = hide + (NeedsBanner.Kind.FailedUploads to 3))
        )
        assertEquals(
            "calls not recorded is never hidden this way",
            NeedsBanner.Kind.CallsOff,
            LibraryTop.banner(ReadyChip.NOT_READY, needs, hidden = hide)?.kind
        )
    }

    private fun actions() = LibraryTopActions(
        onSetup = {},
        onAllow = {},
        onRecord = {},
        onChooseLanguage = {},
        onHideSetup = {},
        onFix = {},
        onReview = {},
        onRetryUploads = {},
        onHideNeeds = { hidden += it }
    )

    private fun show(banner: NeedsBanner, language: EchoLanguage = EchoLanguage.English) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            V2LibraryTop(emptyList(), setupHidden = true, banner = banner, actions = actions())
        }
    }

    @Test
    fun theCrossHidesUntilItChanges() {
        val banner = LibraryTop.banner(ReadyChip.READY, waiting + uploads)!!
        show(banner)
        compose.onNode(hasContentDescription("Hide until it changes") and hasClickAction()).performClick()
        assertEquals(listOf(banner), hidden)
    }

    @Test
    fun theCrossInUrdu() {
        val banner = LibraryTop.banner(ReadyChip.READY, listOf(uploads))!!
        show(banner, EchoLanguage.Urdu)
        compose.onNode(hasContentDescription("بدلنے تک چھپائیں") and hasClickAction()).performClick()
        assertEquals(listOf(banner), hidden)
    }

    @Test
    fun callsNotRecordedStillJustCloses() {
        show(LibraryTop.banner(ReadyChip.NOT_READY, emptyList())!!)
        compose.onNode(hasContentDescription("Close") and hasClickAction()).performClick()
        compose.waitForIdle()
        assertTrue(hidden.isEmpty())
        assertTrue(compose.onAllNodesWithText("Calls won't record", substring = true).fetchSemanticsNodes().isEmpty())
    }
}
