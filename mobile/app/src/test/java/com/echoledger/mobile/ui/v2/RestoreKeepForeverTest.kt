package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.performSemanticsAction
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.V2TrashScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Test

/**
 * The clean-up skips a recording restored in the last 7 days, then may take it again: so Trash's Restore (a whole
 * recording or an "Audio only" row) says Restored with Keep forever, which keeps that recording for good.
 */
class RestoreKeepForeverTest : ScreenTest() {
    @Before
    fun pair() {
        runBlocking { app.pairLocally(server) }
    }

    private fun shown(text: String) = compose.onAllNodes(hasText(text)).fetchSemanticsNodes().isNotEmpty()

    private fun tap(text: String) {
        val nodes = compose.onAllNodes(hasText(text) and hasClickAction())
        nodes[nodes.fetchSemanticsNodes().size - 1].performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    /** Restores [id] (titled [title]) from Trash in [language], then taps the toast's Keep forever. */
    private fun restoreAndKeep(id: String, title: String, language: EchoLanguage) {
        server.on("*", ".*", FakeServer.json(404, """{"code":"not_found"}"""))
        server.on(
            "GET",
            "/api/bin",
            FakeServer.json(200, """{"data":[{"id":"s1","title":"Kick-off"},{"id":"s2","title":"Standup","audio_only":true}]}""")
        )
        server.on("POST", "/api/sessions/$id/restore", FakeServer.json(200, """{"data":{}}"""))
        server.on("PATCH", "/api/sessions/$id", FakeServer.json(200, """{"data":{}}"""))
        show {
            EchoV2Theme(language = language) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    Box {
                        V2TrashScreen(vm, configKeepHours = 168, onBack = {})
                        EchoToastHost(toasts)
                    }
                }
            }
        }
        val res = V2Testing.resources(language)
        pumpUntil("Trash") { shown(title) }
        tap(title)
        tap(res.getString(R.string.v2_restore))
        pumpUntil("restored") { server.requestsTo("POST", "/api/sessions/$id/restore").isNotEmpty() }
        val keep = res.getString(R.string.v2_lib_keep)
        val restored = res.getString(R.string.v2_restored)
        pumpUntil("Restored, with Keep forever") {
            shown(restored) && compose.onAllNodes(hasText(keep) and hasClickAction()).fetchSemanticsNodes().isNotEmpty()
        }
        tap(keep)
        pumpUntil("kept") { server.requestsTo("PATCH", "/api/sessions/$id").isNotEmpty() }
        val body = ApiJson.parseToJsonElement(server.requestsTo("PATCH", "/api/sessions/$id").single().bodyText()).jsonObject
        assertEquals("true", body["keep"]!!.jsonPrimitive.content)
        assertEquals(setOf("keep"), body.keys)
        pumpUntil("said") { shown(res.getString(R.string.v2_rec_kept)) }
    }

    @Test
    fun restoreOffersKeepForeverInEnglish() = restoreAndKeep("s1", "Kick-off", EchoLanguage.English)

    @Test
    fun restoringAnAudioOnlyRowOffersKeepForeverInUrdu() = restoreAndKeep("s2", "Standup", EchoLanguage.Urdu)
}
