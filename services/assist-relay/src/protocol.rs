//! The WebSocket messages (PROTOCOL.md; contract 1.9.0-f, docs/API_ASSIST.md). One JSON object per text frame, named
//! by `type`, with a per-direction `seq`.
//!
//! Every type that carries words someone said or wrote has a `Debug` that shows lengths only, so a stray `{:?}` can
//! never put call content in a log.

use std::fmt;

use serde::{Deserialize, Serialize};

use crate::config::Limits;
use crate::domain::{AnswerLanguage, AssistState, Channel, EffectiveMode, HintLevel, KeyWords, LanguageHelp, MeetingType, Mode, PracticeLevel, Thinking, UiLanguage};

/// The protocol version in `ready`. A breaking change bumps it and the URL path.
pub const PROTOCOL_VERSION: u32 = 1;

const MAX_ID_CHARS: usize = 64;
const MAX_FACT_CHARS: usize = 1000;
/// Prepared questions in `context_update.prep`, at most, and each question's and answer's length.
pub const MAX_PREPARED: usize = 20;
const MAX_PREPARED_QUESTION_CHARS: usize = 300;
const MAX_PREPARED_ANSWER_CHARS: usize = 1500;

/// Shows a text field's length instead of its words.
struct Len<'a>(&'a str);

impl fmt::Debug for Len<'_> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "<{} chars>", self.0.chars().count())
    }
}

// ---------------------------------------------------------------------------------------------------------------
// App -> relay
// ---------------------------------------------------------------------------------------------------------------

/// A message from the app with its `seq` (the app's own counter; the relay quotes it in an error about that message).
#[derive(Debug, Clone, Deserialize)]
pub struct ClientEnvelope {
    #[serde(default)]
    pub seq: Option<u64>,
    #[serde(flatten)]
    pub message: ClientMessage,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum ClientMessage {
    /// The token, as the first message, from apps that cannot set `Authorization` on a WebSocket.
    Auth(AuthMessage),
    // Boxed: the largest message by far (the preparation and the documents), sent a few times a session.
    ContextUpdate(Box<ContextUpdate>),
    TurnPartial(TurnMessage),
    TurnFinal(TurnMessage),
    HelpNow(HelpNow),
    Regenerate(Rewrite),
    Shorter(Rewrite),
    Formal(Rewrite),
    /// The whole answer again, with the reasons or an example (the card's Detailed).
    Detailed(Rewrite),
    /// The whole answer again as one short spoken paragraph (the card's Humanize, from older apps).
    Humanize(Rewrite),
    /// Go deeper: longer, from the prep's context, on a stronger model where the plan allows (since 1.9.0-t).
    Deeper(Rewrite),
    /// Simple English (since 1.9.0-t).
    Simpler(Rewrite),
    Translate(TranslateRequest),
    Cancel(CancelRequest),
    TokenRefresh(TokenRefresh),
    /// Practice sessions: ask the next question.
    PracticeNext(PracticeNext),
    /// A picture of one window and a question about it (src/vision).
    ScreenHelp(crate::vision::ScreenHelpRequest),
    /// A fresh, better answer on the plan's heavier model, streamed.
    GoDeeper(GoDeeper),
    /// I am speaking (from the microphone level, no words): while on, the card's text is never swapped.
    MeSpeaking(MeSpeaking),
    /// Practice: I finished my answer to `question_id` ("I'm done", or a pause after speaking); feedback follows.
    PracticeAnswered(PracticeAnswered),
    /// Practice: ask the same question again (no model call); the next feedback compares the attempts.
    PracticeRetry(PracticeRetry),
    /// Practice: my answer, said in Urdu, as simple first-person English (`practice_english`).
    PracticeInEnglish(PracticeAnswered),
    /// The desktop shows this session on my phone, or stops (V23-33): the relay lets my signed-in phone follow it
    /// read-only, and says when the phone joins or leaves (`companion`).
    CompanionOffer(CompanionOffer),
}

/// `companion_offer`: `on` (default true) lets my phone follow the session; `false` closes its view. With
/// `allow_companion_actions` (default true) the phone may press Help me now and the card's chips too; never more.
#[derive(Debug, Clone, Copy, Deserialize)]
pub struct CompanionOffer {
    #[serde(default = "yes")]
    pub on: bool,
    #[serde(default = "yes")]
    pub allow_companion_actions: bool,
}

fn yes() -> bool {
    true
}

#[derive(Debug, Clone, Default, Deserialize)]
pub struct PracticeAnswered {
    /// The question answered; the latest one when absent.
    #[serde(default)]
    pub question_id: Option<String>,
}

#[derive(Debug, Clone, Default, Deserialize)]
pub struct PracticeRetry {}

#[derive(Debug, Clone, Default, Deserialize)]
pub struct GoDeeper {
    /// The question's turn; the other side's latest line when absent.
    #[serde(default)]
    pub turn_id: Option<String>,
}

#[derive(Debug, Clone, Copy, Default, Deserialize)]
pub struct MeSpeaking {
    #[serde(default)]
    pub on: bool,
}

#[derive(Debug, Clone, Default, Deserialize)]
pub struct PracticeNext {}

impl ClientMessage {
    pub fn kind(&self) -> &'static str {
        match self {
            ClientMessage::Auth(_) => "auth",
            ClientMessage::ContextUpdate(_) => "context_update",
            ClientMessage::TurnPartial(_) => "turn_partial",
            ClientMessage::TurnFinal(_) => "turn_final",
            ClientMessage::HelpNow(_) => "help_now",
            ClientMessage::Regenerate(_) => "regenerate",
            ClientMessage::Shorter(_) => "shorter",
            ClientMessage::Formal(_) => "formal",
            ClientMessage::Detailed(_) => "detailed",
            ClientMessage::Humanize(_) => "humanize",
            ClientMessage::Deeper(_) => "deeper",
            ClientMessage::Simpler(_) => "simpler",
            ClientMessage::Translate(_) => "translate",
            ClientMessage::Cancel(_) => "cancel",
            ClientMessage::TokenRefresh(_) => "token_refresh",
            ClientMessage::PracticeNext(_) => "practice_next",
            ClientMessage::ScreenHelp(_) => "screen_help",
            ClientMessage::GoDeeper(_) => "go_deeper",
            ClientMessage::MeSpeaking(_) => "me_speaking",
            ClientMessage::PracticeAnswered(_) => "practice_answered",
            ClientMessage::PracticeRetry(_) => "practice_retry",
            ClientMessage::PracticeInEnglish(_) => "practice_in_english",
            ClientMessage::CompanionOffer(_) => "companion_offer",
        }
    }

    /// Checks sizes and ids. The error is a plain sentence for the app's `error.message`.
    pub fn validate(&self, limits: &Limits) -> Result<(), &'static str> {
        match self {
            ClientMessage::ContextUpdate(update) => update.validate(limits),
            ClientMessage::TurnPartial(turn) | ClientMessage::TurnFinal(turn) => {
                check_id(&turn.turn_id)?;
                if turn.text.chars().count() > limits.max_turn_chars {
                    return Err("A turn's text is too long.");
                }
                Ok(())
            }
            ClientMessage::HelpNow(help) => help.turn_id.as_deref().map_or(Ok(()), check_id),
            ClientMessage::Regenerate(rewrite)
            | ClientMessage::Shorter(rewrite)
            | ClientMessage::Formal(rewrite)
            | ClientMessage::Detailed(rewrite)
            | ClientMessage::Humanize(rewrite)
            | ClientMessage::Deeper(rewrite)
            | ClientMessage::Simpler(rewrite) => {
                rewrite.suggestion_id.as_deref().map_or(Ok(()), check_id)
            }
            ClientMessage::Translate(translate) => {
                if translate.language == LanguageHelp::Off {
                    return Err("Translate needs a language: urdu, roman_urdu or arabic.");
                }
                translate.suggestion_id.as_deref().map_or(Ok(()), check_id)
            }
            ClientMessage::Cancel(cancel) => cancel.suggestion_id.as_deref().map_or(Ok(()), check_id),
            ClientMessage::PracticeNext(_) => Ok(()),
            ClientMessage::ScreenHelp(request) => request.validate(limits),
            ClientMessage::GoDeeper(deeper) => deeper.turn_id.as_deref().map_or(Ok(()), check_id),
            ClientMessage::MeSpeaking(_) | ClientMessage::PracticeRetry(_) | ClientMessage::CompanionOffer(_) => Ok(()),
            ClientMessage::PracticeAnswered(answered) | ClientMessage::PracticeInEnglish(answered) => {
                answered.question_id.as_deref().map_or(Ok(()), check_id)
            }
            ClientMessage::TokenRefresh(TokenRefresh { token }) | ClientMessage::Auth(AuthMessage { token }) => {
                if token.is_empty() || token.len() > crate::auth::MAX_TOKEN_BYTES {
                    return Err("The token is missing or too long.");
                }
                Ok(())
            }
        }
    }
}

fn check_id(id: &str) -> Result<(), &'static str> {
    if id.is_empty() || id.chars().count() > MAX_ID_CHARS {
        return Err("An id is empty or longer than 64 characters.");
    }
    Ok(())
}

/// Everything about the call that is not the transcript. Every field is optional; a field that is present replaces
/// what the relay had (an empty string or list clears it).
#[derive(Debug, Clone, Default, Deserialize)]
pub struct ContextUpdate {
    #[serde(default)]
    pub brief: Option<Brief>,
    /// Since 1.9.0-t (pack 2.1): the preparation Get ready built (`{"pack", "questions", "opening", "intro"}`). Older
    /// apps sent the brief under this name: an object without `pack` is taken as the brief.
    #[serde(default)]
    pub prep: Option<PrepField>,
    #[serde(default)]
    pub settings: Option<SettingsUpdate>,
    #[serde(default)]
    pub documents: Option<Vec<Document>>,
    #[serde(default)]
    pub memory: Option<Text>,
    #[serde(default)]
    pub facts: Option<Vec<Fact>>,
    #[serde(default)]
    pub summary: Option<Text>,
}

impl ContextUpdate {
    /// The preparation, if one was sent; a brief sent under its old name `prep` moves to `brief`.
    pub fn take_prep(&mut self) -> Option<PrepPack> {
        match self.prep.take()? {
            PrepField::Pack(pack) => Some(pack),
            PrepField::Brief(brief) => {
                self.brief.get_or_insert(brief);
                None
            }
        }
    }

    fn validate(&self, limits: &Limits) -> Result<(), &'static str> {
        let too_long = |text: &str| text.chars().count() > limits.max_field_chars;
        let briefs = [self.brief.as_ref(), match &self.prep {
            Some(PrepField::Brief(brief)) => Some(brief),
            _ => None,
        }];
        if briefs.into_iter().flatten().any(|brief| brief.fields().iter().any(|field| too_long(field))) {
            return Err("A brief field is too long.");
        }
        if let Some(PrepField::Pack(prep)) = &self.prep {
            if too_long(&prep.pack) || too_long(&prep.opening) || too_long(&prep.intro) {
                return Err("The preparation is too long.");
            }
            if prep.questions.len() > MAX_PREPARED {
                return Err("Too many prepared questions.");
            }
            if prep.questions.iter().any(|q| q.q.chars().count() > MAX_PREPARED_QUESTION_CHARS || q.answer.chars().count() > MAX_PREPARED_ANSWER_CHARS) {
                return Err("A prepared answer is too long.");
            }
        }
        if let Some(documents) = &self.documents {
            if documents.len() > limits.max_documents {
                return Err("Too many documents.");
            }
            for document in documents {
                check_id(&document.id)?;
                if document.text.chars().count() > limits.max_document_chars || too_long(&document.title) {
                    return Err("A document is too long.");
                }
            }
        }
        if self.memory.as_ref().is_some_and(|m| too_long(&m.0)) || self.summary.as_ref().is_some_and(|s| too_long(&s.0)) {
            return Err("The memory or the summary is too long.");
        }
        if let Some(facts) = &self.facts {
            if facts.len() > limits.max_facts {
                return Err("Too many facts.");
            }
            if facts.iter().any(|fact| fact.text.chars().count() > MAX_FACT_CHARS) {
                return Err("A fact is too long.");
            }
        }
        Ok(())
    }
}

/// `context_update.prep`: the preparation, or (older apps) the brief under its old name.
#[derive(Debug, Clone, Deserialize)]
#[serde(untagged)]
pub enum PrepField {
    Pack(PrepPack),
    Brief(Brief),
}

/// What Get ready prepared (docs/API_ASSIST.md "Get ready"): `pack`, the text the model reads ({{prep}}, at most
/// 20,000 characters); the prepared questions with Me's answers (shown at once when Them asks one, asked in practice);
/// a client meeting's opening (shown when the session starts); an interview's introduction (help now before anyone
/// speaks). An empty `pack` clears it.
#[derive(Clone, Default, PartialEq, Eq, Deserialize)]
pub struct PrepPack {
    pub pack: String,
    #[serde(default)]
    pub questions: Vec<PreparedQuestion>,
    #[serde(default)]
    pub opening: String,
    #[serde(default)]
    pub intro: String,
}

impl PrepPack {
    pub fn is_empty(&self) -> bool {
        self.pack.trim().is_empty() && self.questions.is_empty() && self.opening.trim().is_empty() && self.intro.trim().is_empty()
    }
}

impl fmt::Debug for PrepPack {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("PrepPack")
            .field("pack", &Len(&self.pack))
            .field("questions", &self.questions.len())
            .field("opening", &Len(&self.opening))
            .field("intro", &Len(&self.intro))
            .finish()
    }
}

/// One prepared question and Me's answer to it (`type`: `intro`, `duty`, `out_of_scope`, `status`…, as Get ready
/// wrote it).
#[derive(Clone, Default, PartialEq, Eq, Deserialize)]
pub struct PreparedQuestion {
    pub q: String,
    #[serde(default)]
    pub answer: String,
    #[serde(default, rename = "type")]
    pub kind: String,
}

impl fmt::Debug for PreparedQuestion {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("PreparedQuestion").field("q", &Len(&self.q)).field("answer", &Len(&self.answer)).field("kind", &self.kind).finish()
    }
}

/// A free text field (memory, summary): shown by length only.
#[derive(Clone, Default, PartialEq, Eq, Deserialize)]
#[serde(transparent)]
pub struct Text(pub String);

impl fmt::Debug for Text {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        Len(&self.0).fmt(f)
    }
}

/// The brief, as on the server's `assist_preps`.
#[derive(Clone, Default, PartialEq, Eq, Deserialize)]
pub struct Brief {
    #[serde(default)]
    pub meeting_type: MeetingType,
    #[serde(default)]
    pub title: String,
    #[serde(default)]
    pub counterpart: String,
    #[serde(default)]
    pub company: String,
    #[serde(default)]
    pub goals: String,
    #[serde(default)]
    pub done: String,
    #[serde(default)]
    pub not_done: String,
    #[serde(default)]
    pub to_discuss: String,
    #[serde(default)]
    pub instructions: String,
    /// Me's name (from the account), for the opening update's hello (since 1.9.0-u).
    #[serde(default)]
    pub me_name: String,
    /// What the client expects: the scope and the dates Them asked for (since 1.9.0-u).
    #[serde(default)]
    pub client_expects: String,
}

impl Brief {
    fn fields(&self) -> [&str; 10] {
        [
            &self.me_name,
            &self.client_expects,
            &self.title,
            &self.counterpart,
            &self.company,
            &self.goals,
            &self.done,
            &self.not_done,
            &self.to_discuss,
            &self.instructions,
        ]
    }
}

impl fmt::Debug for Brief {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        let total: usize = self.fields().iter().map(|field| field.chars().count()).sum();
        f.debug_struct("Brief").field("meeting_type", &self.meeting_type).field("chars", &total).finish()
    }
}

/// Each field is read on its own: a value this relay does not know (an app newer than it) is left out, as if not sent,
/// so the rest of the `context_update` (the brief, the documents, the other settings) still applies.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Deserialize)]
pub struct SettingsUpdate {
    #[serde(default, deserialize_with = "lenient")]
    pub mode: Option<Mode>,
    #[serde(default, deserialize_with = "lenient")]
    pub hint_level: Option<HintLevel>,
    #[serde(default, deserialize_with = "lenient")]
    pub language_help: Option<LanguageHelp>,
    #[serde(default, deserialize_with = "lenient")]
    pub assist: Option<AssistState>,
    /// Taken and told back with `thinking`; live answers never think, whatever the level.
    #[serde(default, deserialize_with = "lenient")]
    pub thinking: Option<Thinking>,
    /// The model Go deeper uses (`light` | `standard` | `best`), within what the plan and the token allow.
    #[serde(default, deserialize_with = "lenient")]
    pub deeper: Option<crate::domain::DeeperTier>,
    /// The language Me answers in (since 1.9.0-t; English when never sent).
    #[serde(default, deserialize_with = "lenient")]
    pub answer_language: Option<AnswerLanguage>,
    /// `marked`: key words reach the app as `⟦key words⟧` (since 1.9.0-t; `plain`, the marks taken out, when never sent).
    #[serde(default, deserialize_with = "lenient")]
    pub key_words: Option<KeyWords>,
    /// Practice: Gentle, Real or Tough (since 1.9.0-t; Gentle when never sent).
    #[serde(default, deserialize_with = "lenient")]
    pub practice_level: Option<PracticeLevel>,
    /// The app's language (`en` | `ur`), for practice feedback's own words (since 1.9.0-t; English when never sent).
    #[serde(default, deserialize_with = "lenient")]
    pub ui_language: Option<UiLanguage>,
    /// What the app can show itself (since 1.10.1), e.g. `upgrade_hint`: replaces what was declared before; names
    /// this relay doesn't know are ignored.
    #[serde(default, deserialize_with = "lenient")]
    pub app_features: Option<AppFeatures>,
}

/// What the app can show itself, from `settings.app_features`: a list of names, those this relay doesn't know ignored.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct AppFeatures {
    /// `upgrade_hint`: the app shows the upgrade line itself, so a Go deeper the plan doesn't give can start nothing.
    pub upgrade_hint: bool,
}

impl AppFeatures {
    pub const UPGRADE_HINT: &'static str = "upgrade_hint";
}

impl<'de> Deserialize<'de> for AppFeatures {
    fn deserialize<D: serde::Deserializer<'de>>(deserializer: D) -> Result<Self, D::Error> {
        let names = Vec::<String>::deserialize(deserializer)?;
        Ok(Self { upgrade_hint: names.iter().any(|name| name == Self::UPGRADE_HINT) })
    }
}

/// A setting's value, or none when it is missing, null or one this relay does not know.
fn lenient<'de, D, T>(deserializer: D) -> Result<Option<T>, D::Error>
where
    D: serde::Deserializer<'de>,
    T: serde::de::DeserializeOwned,
{
    let value = serde_json::Value::deserialize(deserializer)?;
    Ok(serde_json::from_value(value).ok())
}

#[derive(Clone, PartialEq, Eq, Deserialize)]
pub struct Document {
    pub id: String,
    #[serde(default)]
    pub title: String,
    pub text: String,
    /// What the document is, so the model can tell a job description from a CV (since 1.9.0-u; `other` when absent or
    /// unknown).
    #[serde(default)]
    pub kind: DocumentKind,
}

#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum DocumentKind {
    JobDescription,
    Cv,
    ClientRequirements,
    WorkStatus,
    #[default]
    #[serde(other)]
    Other,
}

impl DocumentKind {
    pub fn as_str(self) -> &'static str {
        match self {
            DocumentKind::JobDescription => "job_description",
            DocumentKind::Cv => "cv",
            DocumentKind::ClientRequirements => "client_requirements",
            DocumentKind::WorkStatus => "work_status",
            DocumentKind::Other => "other",
        }
    }
}

impl fmt::Debug for Document {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Document").field("id", &self.id).field("text", &Len(&self.text)).finish()
    }
}

/// One line of the facts ledger: something said in this call that must stay true ("Budget: 5,000 USD").
#[derive(Clone, PartialEq, Eq, Deserialize)]
pub struct Fact {
    #[serde(default)]
    pub id: Option<String>,
    pub text: String,
}

impl fmt::Debug for Fact {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Fact").field("text", &Len(&self.text)).finish()
    }
}

/// A turn from the speech engine. Partials of one turn and its final share `turn_id`.
#[derive(Clone, Deserialize)]
pub struct TurnMessage {
    pub turn_id: String,
    pub channel: Channel,
    pub text: String,
    #[serde(default, alias = "lang")]
    pub language: Option<String>,
    /// Start of the turn, ms since the session started (audio clock).
    #[serde(default)]
    pub start_ms: Option<u64>,
    #[serde(default)]
    pub end_ms: Option<u64>,
    /// Partials: how long the speaker has been silent, as the speech engine reports it.
    #[serde(default)]
    pub silence_ms: Option<u64>,
}

impl fmt::Debug for TurnMessage {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("TurnMessage")
            .field("turn_id", &self.turn_id)
            .field("channel", &self.channel)
            .field("text", &Len(&self.text))
            .field("silence_ms", &self.silence_ms)
            .finish()
    }
}

#[derive(Debug, Clone, Default, Deserialize)]
pub struct HelpNow {
    #[serde(default)]
    pub turn_id: Option<String>,
}

/// `regenerate`, `shorter`, `formal`: about one suggestion (the latest one when absent).
#[derive(Debug, Clone, Default, Deserialize)]
pub struct Rewrite {
    #[serde(default)]
    pub suggestion_id: Option<String>,
}

#[derive(Debug, Clone, Deserialize)]
pub struct TranslateRequest {
    #[serde(default)]
    pub suggestion_id: Option<String>,
    pub language: LanguageHelp,
}

#[derive(Debug, Clone, Default, Deserialize)]
pub struct CancelRequest {
    #[serde(default)]
    pub suggestion_id: Option<String>,
}

#[derive(Clone, Deserialize)]
pub struct TokenRefresh {
    pub token: String,
}

impl fmt::Debug for TokenRefresh {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("TokenRefresh(<redacted>)")
    }
}

#[derive(Clone, Deserialize)]
pub struct AuthMessage {
    pub token: String,
}

impl fmt::Debug for AuthMessage {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("AuthMessage(<redacted>)")
    }
}

// ---------------------------------------------------------------------------------------------------------------
// Relay -> app
// ---------------------------------------------------------------------------------------------------------------

/// A message to the app with its `seq` (1, 2, 3… on each connection).
#[derive(Debug, Serialize)]
pub struct ServerEnvelope<'a> {
    pub seq: u64,
    #[serde(flatten)]
    pub message: &'a ServerMessage,
}

#[derive(Debug, Clone, Serialize)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum ServerMessage {
    // Boxed: the largest message by far, and sent once per connection.
    Ready(Box<Ready>),
    SuggestionStart(SuggestionStart),
    Token(TokenChunk),
    SuggestionEnd(SuggestionEnd),
    Skip(Skip),
    Error(ErrorMessage),
    ModeChanged(ModeChanged),
    /// The thinking level in use and each level's expected wait for the first words: after `ready`, after the app
    /// changes the level, and when the mode changes (another model).
    Thinking(ThinkingInfo),
    TokenRefreshed(TokenRefreshed),
    PracticeQuestion(PracticeQuestion),
    PracticeDone(PracticeDone),
    /// Go deeper ran on a lighter model than asked, or was refused: the plan doesn't have the heavier one
    /// (`tier_locked`), or this month's Go deeper is used up (`deeper_used_up`). A code; the app holds the words.
    UpgradeHint(UpgradeHint),
    /// Something about the plan's limits the card says in one line: `budget_light` (the budget stepped the deep jobs
    /// down to Light), `live_minutes_used` (the month's live minutes and their grace are over). A code only.
    Notice(Notice),
    /// A better answer is ready (the automatic upgrade, or a fallback's answer while I speak): shown when I tap it,
    /// never swapped in by itself.
    BetterReady(BetterReady),
    /// The other side asked something new while I was speaking: its answer follows, without taking the card.
    NewQuestion(NewQuestion),
    /// Screen help's spoken part while it is written, sentence by sentence.
    SayDelta(crate::vision::SayDelta),
    /// Screen help's answer: what to say, and the code with where it goes.
    ScreenAnswer(crate::vision::ScreenAnswer),
    /// Practice: gentle feedback on one answer, its numbers counted by the relay (never a score).
    PracticeFeedback(PracticeFeedback),
    /// Practice: my answer, said in Urdu, as simple first-person English.
    PracticeEnglish(PracticeEnglish),
    /// To the desktop (V23-33): whether my phone follows the session now, after `companion_offer` and when it joins
    /// or leaves.
    Companion(CompanionStatus),
    /// To the phone, first on its connection: the session it follows and what it may press (V23-33).
    CompanionReady(Box<CompanionReady>),
    /// To the phone: the desktop allowed or stopped its Help me now and chips.
    CompanionActions(CompanionActions),
    /// To the phone, before its connection closes (`4410`): the session ended, or the desktop stopped showing it.
    CompanionEnd(CompanionEnd),
}

/// `companion`: the desktop offers the session to my phone (`offered`) and the phone follows it (`connected`).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
pub struct CompanionStatus {
    pub offered: bool,
    pub connected: bool,
}

/// `companion_ready`: the session the phone follows, its mode, whether it is a practice, whether the phone may press
/// Help me now and the chips (`actions`) and which chips the card has (`rewrites`), whether key words come marked
/// `⟦like this⟧` (`key_words`), and when the phone's token expires (`token_refresh` before then).
#[derive(Debug, Clone, Serialize)]
pub struct CompanionReady {
    pub protocol: u32,
    pub session_id: String,
    pub mode: EffectiveMode,
    pub practice: bool,
    pub actions: bool,
    pub rewrites: Vec<&'static str>,
    pub key_words: KeyWords,
    pub expires_at: String,
}

/// `companion_actions`: whether the phone may press Help me now and the chips now.
#[derive(Debug, Clone, Copy, Serialize)]
pub struct CompanionActions {
    pub allowed: bool,
}

/// `companion_end`: `session_ended` or `stopped` (the desktop stopped showing the session on the phone).
#[derive(Debug, Clone, Copy, Serialize)]
pub struct CompanionEnd {
    pub reason: &'static str,
}

/// `practice_feedback`: one true good thing (at most 15 words) and one tip (at most 20), in the app's language; a
/// better answer (at most 70 words) and an English fix (or none), in English; and the counted numbers: words, words a
/// minute (none when the times are unknown), filler words. `attempt` is 2 or more after `practice_retry`.
#[derive(Clone, Serialize)]
pub struct PracticeFeedback {
    pub question_id: String,
    pub attempt: u32,
    pub good: String,
    pub tip: String,
    pub better_answer: String,
    pub english_fix: Option<String>,
    pub words: u32,
    pub wpm: Option<u32>,
    pub fillers: u32,
    /// For one of Me's prepared questions: Me's prepared answer, shown only now that Me has answered.
    pub prepared_answer: Option<String>,
}

impl fmt::Debug for PracticeFeedback {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("PracticeFeedback")
            .field("question_id", &self.question_id)
            .field("better_answer", &Len(&self.better_answer))
            .field("words", &self.words)
            .field("wpm", &self.wpm)
            .field("fillers", &self.fillers)
            .finish()
    }
}

/// `practice_english`: the answer to `question_id` as simple first-person English, from my words and the preparation.
#[derive(Clone, Serialize)]
pub struct PracticeEnglish {
    pub question_id: String,
    pub text: String,
}

impl fmt::Debug for PracticeEnglish {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("PracticeEnglish").field("question_id", &self.question_id).field("text", &Len(&self.text)).finish()
    }
}

/// A practice question from the relay, playing Them. It is also the `other` turn `turn_id` of the transcript, so a
/// suggestion for it follows as for any question.
#[derive(Clone, Serialize)]
pub struct PracticeQuestion {
    pub question_id: String,
    pub turn_id: String,
    /// 1-based.
    pub index: u32,
    pub total: u32,
    pub text: String,
    /// One of Me's prepared questions (asked with no model call), since 1.9.0-t.
    pub prepared: bool,
    /// A follow-up on Me's last answer (Real and Tough), since 1.9.0-t.
    pub follow_up: bool,
    /// The same question again (`practice_retry`): 2 or more.
    pub attempt: u32,
}

impl fmt::Debug for PracticeQuestion {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("PracticeQuestion").field("question_id", &self.question_id).field("text", &Len(&self.text)).finish()
    }
}

/// Every practice question was asked.
#[derive(Debug, Clone, Serialize)]
pub struct PracticeDone {
    pub asked: u32,
}

#[derive(Debug, Clone, Serialize)]
pub struct Ready {
    pub protocol: u32,
    pub session_id: String,
    pub mode: EffectiveMode,
    pub requested_mode: Mode,
    pub allowed_modes: Vec<Mode>,
    pub expires_at: String,
    pub resumed: bool,
    pub practice: bool,
    pub limits: ReadyLimits,
    pub thinking: ThinkingInfo,
    /// What this relay can do beyond protocol 1: `go_deeper`, `me_speaking`, `task_lines_v2`.
    pub features: Vec<&'static str>,
    /// The rewrites this relay takes (since 1.9.0-t): a card shows a button only when its rewrite is listed.
    pub rewrites: Vec<&'static str>,
    /// This relay marks key words `⟦like this⟧` for an app that asks (`settings.key_words: marked`; since 1.9.0-t).
    pub key_words: bool,
}

/// `upgrade_hint`: a code (`tier_locked`, `deeper_used_up`) and the tier that would have answered; for a feature the
/// plan doesn't have, the feature (`screen_help`, `project_folder`).
#[derive(Debug, Clone, Serialize)]
pub struct UpgradeHint {
    pub code: &'static str,
    pub tier: &'static str,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub feature: Option<&'static str>,
}

impl UpgradeHint {
    pub fn tier(code: &'static str, tier: &'static str) -> UpgradeHint {
        UpgradeHint { code, tier, feature: None }
    }
}

/// `notice`: a code the app shows as one line (`budget_light`, `live_minutes_used`).
#[derive(Debug, Clone, Serialize)]
pub struct Notice {
    pub code: &'static str,
}

/// `better_ready`: a finished better answer for the card's suggestion `for_suggestion`.
#[derive(Clone, Serialize)]
pub struct BetterReady {
    pub suggestion_id: String,
    pub for_suggestion: String,
    pub text: String,
}

impl fmt::Debug for BetterReady {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("BetterReady").field("suggestion_id", &self.suggestion_id).field("text", &Len(&self.text)).finish()
    }
}

/// `new_question`: the suggestion `suggestion_id` answers a new question (`turn_id`) and comes while I speak.
#[derive(Debug, Clone, Serialize)]
pub struct NewQuestion {
    pub suggestion_id: String,
    pub turn_id: Option<String>,
}

/// Every rewrite the relay takes, in the card's order.
pub const REWRITES: [&str; 8] = ["regenerate", "shorter", "detailed", "deeper", "formal", "simpler", "humanize", "translate"];

/// The thinking level in use and, for each level, the expected time from the end of the question to the first words
/// on the card for the mode's model: the median of the relay's latest answers at that level, or the settings' estimate
/// before there are enough of them.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct ThinkingInfo {
    pub level: Thinking,
    pub model: String,
    pub first_words_ms: FirstWords,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
pub struct FirstWords {
    pub less: u64,
    pub medium: u64,
    pub more: u64,
    /// True when every number is measured (none is the settings' estimate).
    pub measured: bool,
}

#[derive(Debug, Clone, Copy, Serialize)]
pub struct ReadyLimits {
    pub max_message_bytes: usize,
    pub max_turn_chars: usize,
    pub messages_per_second: u32,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum SuggestionKind {
    /// Started by the other person's question (speculatively, or at the end of the turn).
    Answer,
    HelpNow,
    Regenerate,
    Shorter,
    Formal,
    Detailed,
    Humanize,
    Deeper,
    Simpler,
    Translate,
    /// The balanced mode's better answer, replacing the draft.
    Upgrade,
    /// An answer about a picture of the screen (its words come in `screen_answer`, not `token`).
    ScreenHelp,
    /// Me's prepared answer to the question Them asked, shown at once with no model call (a draft: the answer fitted
    /// to Them's words may follow), or the prepared introduction on help now before anyone spoke (since 1.9.0-t).
    Prepared,
    /// A client meeting's prepared opening, shown when the session starts, with no model call (since 1.9.0-t).
    Opening,
    /// Not suggestions (never in `suggestion_start`): the relay's own model calls, in usage records only.
    PracticeQuestion,
    PracticeFeedback,
    PracticeEnglish,
    Facts,
    Summary,
}

impl SuggestionKind {
    pub fn as_str(self) -> &'static str {
        match self {
            SuggestionKind::Answer => "answer",
            SuggestionKind::HelpNow => "help_now",
            SuggestionKind::Regenerate => "regenerate",
            SuggestionKind::Shorter => "shorter",
            SuggestionKind::Formal => "formal",
            SuggestionKind::Detailed => "detailed",
            SuggestionKind::Humanize => "humanize",
            SuggestionKind::Deeper => "deeper",
            SuggestionKind::Simpler => "simpler",
            SuggestionKind::Translate => "translate",
            SuggestionKind::Upgrade => "upgrade",
            SuggestionKind::ScreenHelp => "screen_help",
            SuggestionKind::Prepared => "prepared",
            SuggestionKind::Opening => "opening",
            SuggestionKind::PracticeFeedback => "practice_feedback",
            SuggestionKind::PracticeEnglish => "practice_english",
            SuggestionKind::PracticeQuestion => "practice_question",
            SuggestionKind::Facts => "facts",
            SuggestionKind::Summary => "summary",
        }
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct SuggestionStart {
    pub suggestion_id: String,
    pub turn_id: Option<String>,
    pub kind: SuggestionKind,
    pub mode: Mode,
    pub model: String,
    /// Started before the end of the turn, on a partial.
    pub speculative: bool,
    /// A better answer may replace this one (balanced mode, hard question).
    pub draft: bool,
    /// The suggestion this one replaces on the card.
    pub replaces: Option<String>,
}

#[derive(Clone, Serialize)]
pub struct TokenChunk {
    pub suggestion_id: String,
    pub text: String,
}

impl fmt::Debug for TokenChunk {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("TokenChunk").field("suggestion_id", &self.suggestion_id).field("text", &Len(&self.text)).finish()
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum EndStatus {
    Done,
    /// The app cancelled it, or the speaker kept talking right after a speculative start.
    Cancelled,
    /// A newer suggestion took its place.
    Superseded,
}

/// Milliseconds, one decimal, from the end of the turn (when the relay got the message that started the suggestion).
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct Latency {
    pub end_of_turn_to_request_ms: f64,
    pub request_to_first_token_ms: Option<f64>,
    pub end_of_turn_to_first_token_ms: Option<f64>,
    /// The relay's own share: end of turn to first token shown, minus the model's share (its time to the first word,
    /// or to the last for an answer held until complete).
    pub relay_overhead_ms: Option<f64>,
    pub total_ms: f64,
}

#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct UsageReport {
    pub input_tokens: u32,
    pub cached_input_tokens: u32,
    pub cache_write_tokens: u32,
    pub output_tokens: u32,
    pub cost_usd: f64,
    /// The provider sent no usage (cancelled early): the counts are the relay's estimate.
    pub estimated: bool,
}

#[derive(Debug, Clone, Serialize)]
pub struct SuggestionEnd {
    pub suggestion_id: String,
    pub status: EndStatus,
    pub model: String,
    pub latency: Latency,
    pub usage: UsageReport,
    /// A suggestion that ended `done`: the answer as a whole (since 1.9.0-t).
    #[serde(flatten, skip_serializing_if = "Option::is_none")]
    pub answer: Option<Box<AnswerParts>>,
}

/// The whole answer of a finished suggestion, beside the streamed tokens: its words without the key-word marks (what
/// Copy copies; Go deeper's spoken part), its key words, and Go deeper's code.
#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct AnswerParts {
    pub text: String,
    pub key_words: Vec<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub code: Option<String>,
}

impl AnswerParts {
    /// From the model's words as the relay kept them (marks in); `code` splits off Go deeper's code.
    pub fn of(text: &str, code: bool) -> Self {
        let key_words = crate::marks::key_words(text);
        let (spoken, code) = if code { crate::marks::split_code(text) } else { (text.trim().to_owned(), None) };
        AnswerParts { text: crate::marks::unmarked(&spoken), key_words, code }
    }
}

impl fmt::Debug for AnswerParts {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("AnswerParts")
            .field("text", &Len(&self.text))
            .field("key_words", &self.key_words.len())
            .field("code", &self.code.as_deref().map(Len))
            .finish()
    }
}

/// No reply is needed: the model answered SKIP. Ends the suggestion; no tokens were sent.
#[derive(Debug, Clone, Serialize)]
pub struct Skip {
    pub suggestion_id: String,
    pub turn_id: Option<String>,
    pub latency: Latency,
    pub usage: UsageReport,
}

#[derive(Debug, Clone, Serialize)]
pub struct ErrorMessage {
    pub code: &'static str,
    pub message: String,
    /// Trying the same again later may work.
    pub retry: bool,
    pub suggestion_id: Option<String>,
    /// The `seq` of the app's message this error answers.
    pub in_reply_to: Option<u64>,
    /// The relay closes the connection after a fatal error.
    pub fatal: bool,
}

impl ErrorMessage {
    pub fn new(code: &'static str, message: impl Into<String>) -> Self {
        ErrorMessage { code, message: message.into(), retry: false, suggestion_id: None, in_reply_to: None, fatal: false }
    }

    pub fn retry(mut self) -> Self {
        self.retry = true;
        self
    }

    pub fn in_reply_to(mut self, seq: Option<u64>) -> Self {
        self.in_reply_to = seq;
        self
    }

    pub fn for_suggestion(mut self, suggestion_id: &str) -> Self {
        self.suggestion_id = Some(suggestion_id.to_owned());
        self
    }

    pub fn fatal(mut self) -> Self {
        self.fatal = true;
        self
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ModeReason {
    /// The app asked for the mode in `context_update.settings.mode`.
    Requested,
    /// The plan or the token does not allow the requested mode.
    Plan,
    /// The session's budget is running out: a cheaper mode, or captions only.
    Budget,
    /// A refreshed token brought more budget.
    BudgetRestored,
    /// The plan's assist time is used up.
    AssistTime,
}

impl ModeReason {
    pub fn as_str(self) -> &'static str {
        match self {
            ModeReason::Requested => "requested",
            ModeReason::Plan => "plan",
            ModeReason::Budget => "budget",
            ModeReason::BudgetRestored => "budget_restored",
            ModeReason::AssistTime => "assist_time",
        }
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct ModeChanged {
    pub from: EffectiveMode,
    pub to: EffectiveMode,
    pub reason: ModeReason,
}

#[derive(Debug, Clone, Serialize)]
pub struct TokenRefreshed {
    pub expires_at: String,
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::config::RelayConfig;

    #[test]
    fn client_messages_parse_by_type() {
        let partial: ClientEnvelope = serde_json::from_str(
            r#"{"type":"turn_partial","seq":7,"turn_id":"o-1","channel":"other","text":"what is your","language":"en","silence_ms":40,"extra":1}"#,
        )
        .unwrap();
        assert_eq!(partial.seq, Some(7));
        assert!(matches!(partial.message, ClientMessage::TurnPartial(ref t) if t.silence_ms == Some(40) && t.language.as_deref() == Some("en")));
        let auth: ClientEnvelope = serde_json::from_str(r#"{"type":"auth","seq":1,"token":"t"}"#).unwrap();
        assert!(matches!(auth.message, ClientMessage::Auth(_)));
        // Older apps sent the brief as `prep`; since pack 2.1 `prep` with a `pack` is the preparation.
        let ClientMessage::ContextUpdate(mut old_names) =
            serde_json::from_str(r#"{"type":"context_update","prep":{"meeting_type":"boss"}}"#).unwrap()
        else {
            panic!("a context update");
        };
        assert!(old_names.take_prep().is_none() && old_names.brief.as_ref().is_some_and(|b| b.meeting_type == MeetingType::Boss));
        let ClientMessage::ContextUpdate(mut new) = serde_json::from_str(
            r#"{"type":"context_update","brief":{"meeting_type":"interview"},"prep":{"pack":"Your preparation","questions":[{"q":"Tell me about yourself.","answer":"I'm Ayesha.","type":"intro"}],"intro":"I'm Ayesha."}}"#,
        )
        .unwrap() else {
            panic!("a context update");
        };
        let prep = new.take_prep().expect("the preparation");
        assert_eq!((prep.questions.len(), prep.questions[0].kind.as_str(), prep.intro.as_str()), (1, "intro", "I'm Ayesha."));
        assert_eq!(new.brief.map(|b| b.meeting_type), Some(MeetingType::Interview));
        let translate: ClientMessage = serde_json::from_str(r#"{"type":"translate","language":"roman_urdu"}"#).unwrap();
        assert!(matches!(translate, ClientMessage::Translate(ref t) if t.language == LanguageHelp::RomanUrdu));
        let update: ClientMessage = serde_json::from_str(
            r#"{"type":"context_update","settings":{"mode":"deep"},"memory":"m","facts":[{"text":"Budget 5k"}]}"#,
        )
        .unwrap();
        assert!(matches!(update, ClientMessage::ContextUpdate(ref u) if u.settings.and_then(|s| s.mode) == Some(Mode::Deep)));
        assert!(serde_json::from_str::<ClientMessage>(r#"{"type":"launch_rockets"}"#).is_err());
    }

    #[test]
    fn sizes_are_checked() {
        let limits = RelayConfig::built_in().limits;
        let long_turn = ClientMessage::TurnFinal(TurnMessage {
            turn_id: "o-1".into(),
            channel: Channel::Other,
            text: "x".repeat(limits.max_turn_chars + 1),
            language: None,
            start_ms: None,
            end_ms: None,
            silence_ms: None,
        });
        assert!(long_turn.validate(&limits).is_err());
        let off: ClientMessage = serde_json::from_str(r#"{"type":"translate","language":"off"}"#).unwrap();
        assert!(off.validate(&limits).is_err());
        let long_prep: ClientMessage =
            serde_json::from_value(serde_json::json!({"type": "context_update", "prep": {"pack": "x".repeat(limits.max_field_chars + 1)}})).unwrap();
        assert!(long_prep.validate(&limits).is_err(), "the pack is 20,000 characters or fewer");
        let many: Vec<_> = (0..=MAX_PREPARED).map(|i| serde_json::json!({"q": format!("Question {i}?"), "answer": "Yes."})).collect();
        let too_many: ClientMessage = serde_json::from_value(serde_json::json!({"type": "context_update", "prep": {"pack": "p", "questions": many}})).unwrap();
        assert!(too_many.validate(&limits).is_err());
    }

    #[test]
    fn debug_output_never_shows_content() {
        let message: ClientMessage = serde_json::from_str(
            r#"{"type":"context_update","brief":{"goals":"SECRET-GOAL"},"documents":[{"id":"d","text":"SECRET-DOC"}],
                "memory":"SECRET-MEMORY","facts":[{"text":"SECRET-FACT"}],"summary":"SECRET-SUMMARY"}"#,
        )
        .unwrap();
        let turn: ClientMessage =
            serde_json::from_str(r#"{"type":"turn_final","turn_id":"t","channel":"me","text":"SECRET-TURN"}"#).unwrap();
        let refresh: ClientMessage = serde_json::from_str(r#"{"type":"token_refresh","token":"SECRET-TOKEN"}"#).unwrap();
        let auth: ClientMessage = serde_json::from_str(r#"{"type":"auth","token":"SECRET-AUTH"}"#).unwrap();
        let token = TokenChunk { suggestion_id: "s".into(), text: "SECRET-OUTPUT".into() };
        let prep: ClientMessage = serde_json::from_str(
            r#"{"type":"context_update","prep":{"pack":"SECRET-PACK","questions":[{"q":"SECRET-Q","answer":"SECRET-A"}],"opening":"SECRET-O","intro":"SECRET-I"}}"#,
        )
        .unwrap();
        let shown = format!("{message:?} {turn:?} {refresh:?} {auth:?} {token:?} {prep:?}");
        assert!(!shown.contains("SECRET"), "{shown}");
    }

    #[test]
    fn server_messages_serialize_with_their_type() {
        let skip = ServerMessage::Skip(Skip {
            suggestion_id: "s-1".into(),
            turn_id: Some("o-1".into()),
            latency: Latency::default(),
            usage: UsageReport::default(),
        });
        let json = serde_json::to_value(ServerEnvelope { seq: 3, message: &skip }).unwrap();
        assert_eq!(json["type"], "skip");
        assert_eq!(json["seq"], 3);
        assert_eq!(json["suggestion_id"], "s-1");
        let error = ServerMessage::Error(ErrorMessage::new("provider_timeout", "x").retry().in_reply_to(Some(9)));
        let json = serde_json::to_value(ServerEnvelope { seq: 4, message: &error }).unwrap();
        assert_eq!((json["retry"].as_bool(), json["in_reply_to"].as_u64()), (Some(true), Some(9)));
        let changed = ServerMessage::ModeChanged(ModeChanged {
            from: EffectiveMode::Assist(Mode::Fast),
            to: EffectiveMode::CaptionsOnly,
            reason: ModeReason::Budget,
        });
        let json = serde_json::to_value(&changed).unwrap();
        assert_eq!((json["from"].as_str(), json["to"].as_str()), (Some("fast"), Some("captions_only")));
    }
}
