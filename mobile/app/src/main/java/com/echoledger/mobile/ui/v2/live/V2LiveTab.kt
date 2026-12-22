package com.echoledger.mobile.ui.v2.live

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCard
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * What the Live tab opens (docs/v2/IA.md 3); [LiveTranslate] is Game translate and [WatchTranslate] Watch translate, as
 * classic's tiles.
 */
enum class LiveEntry { Record, VoiceNote, LiveAssist, LiveTranslate, WatchTranslate, Dictation, Captions, ImportAudio }

/**
 * What the Live tab says of the calls and Live Translate (v2.1 UX-15: they left the New sheet): auto-record on or off
 * with the calls' status, and Game and Watch translate on or off (or why the service refused).
 */
class LiveStatus(
    val armed: Boolean,
    val canArm: Boolean,
    val calls: String,
    val onArm: (Boolean) -> Unit,
    val game: String? = null,
    val watch: String? = null
)

/**
 * The recording notice's one-time question on Live (before calls are recorded): [onAnswer] with true for Remind me to
 * tell them (the default), false for I'll handle it myself ([com.echoledger.mobile.core.RecordingNotice]).
 */
class RecordingNoticeAsk(val onAnswer: (remind: Boolean) -> Unit)

/**
 * The Assistant tab v2 (behind `ui_v2.live`; "Live" until D1): Call Assistant first, only while `live_assist` is on for
 * this person, as the coach card at the top, then everything else under Tools as plain rows (auto-record, recording, a
 * voice note, Live Translate where the build has it, dictation and captions). Each row opens its screen. [notice]: the
 * recording notice's question, until it is answered.
 */
@Composable
fun V2LiveTab(
    liveAssist: Boolean,
    liveTranslate: Boolean,
    onOpen: (LiveEntry) -> Unit,
    modifier: Modifier = Modifier,
    status: LiveStatus? = null,
    notice: RecordingNoticeAsk? = null
) {
    // Call Assistant's own page (V23-24, behind `ca_prep_v2`): the hub here, and a prep or a practice over the tab.
    val prepV2 = liveAssist && com.echoledger.mobile.ui.v2.assistant.AssistantFlags.prepV2()
    val assistant = if (prepV2) com.echoledger.mobile.ui.v2.assistant.rememberAssistantHost(onOpen) else null
    assistant?.page?.let { page ->
        com.echoledger.mobile.ui.v2.assistant.AssistantPageView(assistant, page, modifier)
        return
    }
    Column(modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
        EchoTopBar(stringResource(R.string.v2_livetab_title), large = true) { com.echoledger.mobile.ui.v2.shell.AccountButton() }
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState())) {
            // Call Assistant, named for what it is, first: the interview and meeting coach (its hub with `ca_prep_v2`).
            if (assistant != null) {
                val onCall = com.echoledger.mobile.ui.v2.assistant.onCallLine()
                com.echoledger.mobile.ui.v2.assistant.AssistantHub(assistant.hub.copy(onCall = onCall), assistant)
            } else if (liveAssist) {
                CoachCard { onOpen(LiveEntry.LiveAssist) }
            }
            notice?.let { NoticeCard(it) }
            // The tools, under Tools (D1): recording, voice notes, translate, dictation and captions.
            EchoSectionHeader(stringResource(R.string.v2_livetab_tools_section))
            // Auto-record calls, with how calls stand (it was in the New sheet).
            status?.let { s ->
                // Its icon in the same column as the rows' icons below.
                androidx.compose.foundation.layout.Row(
                    Modifier.padding(start = EchoTokens.Layout.pagePaddingMobile),
                    verticalAlignment = androidx.compose.ui.Alignment.CenterVertically
                ) {
                    androidx.compose.material3.Icon(
                        EchoIcons.AutoRecordCalls,
                        null,
                        Modifier.size(EchoTokens.Icon.lg),
                        tint = if (s.canArm) EchoV2.colors.textSecondary else EchoV2.colors.textDisabled
                    )
                    com.echoledger.mobile.ui.v2.components.EchoSwitch(
                        checked = s.armed,
                        onCheckedChange = s.onArm,
                        label = stringResource(R.string.v2_rs_calls),
                        modifier = Modifier.weight(1f),
                        supporting = s.calls,
                        enabled = s.canArm
                    )
                }
            }
            EchoSettingRow(
                stringResource(R.string.v2_livetab_record),
                subtitle = stringResource(R.string.v2_livetab_record_help),
                icon = EchoIcons.Record,
                onClick = { onOpen(LiveEntry.Record) }
            )
            EchoSettingRow(
                stringResource(R.string.v2_livetab_voice_note),
                subtitle = stringResource(R.string.v2_livetab_voice_note_help),
                icon = EchoIcons.VoiceNote,
                onClick = { onOpen(LiveEntry.VoiceNote) }
            )
            if (liveTranslate) {
                EchoSettingRow(
                    stringResource(R.string.v2_rs_game),
                    subtitle = status?.game ?: stringResource(R.string.v2_livetab_game_help),
                    icon = EchoIcons.Games,
                    onClick = { onOpen(LiveEntry.LiveTranslate) }
                )
                EchoSettingRow(
                    stringResource(R.string.v2_rs_watch),
                    subtitle = status?.watch ?: stringResource(R.string.v2_livetab_watch_help),
                    icon = EchoIcons.Videos,
                    onClick = { onOpen(LiveEntry.WatchTranslate) }
                )
            }
            EchoSettingRow(
                stringResource(R.string.v2_livetab_dictation),
                subtitle = stringResource(R.string.v2_livetab_dictation_help),
                icon = EchoIcons.Transcribe,
                onClick = { onOpen(LiveEntry.Dictation) }
            )
            EchoSettingRow(
                stringResource(R.string.v2_livetab_captions),
                subtitle = stringResource(R.string.v2_livetab_captions_help),
                icon = EchoIcons.Captions,
                onClick = { onOpen(LiveEntry.Captions) }
            )
        }
    }
}

/** "Interview or important meeting coming up?": Call Assistant as the interview and meeting coach, with its Start button. */
@Composable
private fun CoachCard(onStart: () -> Unit) {
    val c = EchoV2.colors
    EchoCard(
        Modifier
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
            .padding(top = EchoTokens.Space.s8, bottom = EchoTokens.Space.s8)
            .testTag(COACH_TAG)
    ) {
        Row(verticalAlignment = Alignment.Top, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
            Box(
                Modifier.size(EchoTokens.Icon.lg + EchoTokens.Space.s16).background(c.accentSoft, CircleShape),
                contentAlignment = Alignment.Center
            ) {
                Icon(EchoIcons.Assist, null, Modifier.size(EchoTokens.Icon.lg), tint = c.accentText)
            }
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                Text(
                    stringResource(R.string.v2_coach_title),
                    style = EchoV2.type.bodyStrong,
                    color = c.textPrimary,
                    modifier = Modifier.semantics {
                        heading()
                    }
                )
                Text(stringResource(R.string.v2_coach_body), style = EchoV2.type.meta, color = c.textSecondary)
            }
        }
        EchoButton(stringResource(R.string.v2_assist_start), onStart, Modifier.fillMaxWidth(), icon = EchoIcons.Assist)
    }
}

/** The recording notice, asked once: Remind me to tell them (recommended) or I'll handle it myself. */
@Composable
private fun NoticeCard(ask: RecordingNoticeAsk) {
    val c = EchoV2.colors
    EchoCard(
        Modifier
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
            .padding(bottom = EchoTokens.Space.s8)
            .testTag(NOTICE_TAG)
    ) {
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
            Text(
                stringResource(R.string.v2_rn_title),
                style = EchoV2.type.bodyStrong,
                color = c.textPrimary,
                modifier = Modifier.semantics {
                    heading()
                }
            )
            Text(stringResource(R.string.v2_rn_body), style = EchoV2.type.meta, color = c.textSecondary)
        }
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
            EchoButton(stringResource(R.string.v2_rn_remind), { ask.onAnswer(true) }, Modifier.fillMaxWidth())
            Text(stringResource(R.string.v2_rn_remind_help), style = EchoV2.type.caption, color = c.textSecondary)
        }
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
            EchoButton(stringResource(R.string.v2_rn_self), {
                ask.onAnswer(false)
            }, Modifier.fillMaxWidth(), kind = EchoButtonKind.Secondary)
            Text(stringResource(R.string.v2_rn_self_help), style = EchoV2.type.caption, color = c.textSecondary)
        }
    }
}

/** The coach card, for tests. */
const val COACH_TAG = "live-coach"

/** The recording notice's question, for tests. */
const val NOTICE_TAG = "live-recording-notice"
