//! The phone's view of a running session ("Show on my phone", V23-33): a calm second screen with larger text.
//!
//! The desktop offers the session with `companion_offer`. The person's signed-in phone then joins with a companion
//! token (`role: "companion"`) for the same session, user and workspace, which the registry checks before the phone
//! reaches the session. The phone gets what the card gets, from the same `emit` and at the same moment, plus the
//! session's end; screen help's `edits` stay on the desktop (their text comes from the person's own project files, and
//! only the desktop can apply them). It never sends audio, context or screen pictures. It may press Help me now and the
//! card's chips only while the desktop allows it (`allow_companion_actions`, on by default) and is connected itself.
//! One phone at a time: a newer one takes the view over, so a phone that lost its network can come straight back. The
//! phone starts no model call of its own and writes no usage: it has no clock, and its token's budget is never read.

use tokio::sync::mpsc;
use tokio::time::Instant;

use super::{Connection, Engine, Inbound, Outbound, close, deadline_for};
use crate::auth::AuthError;
use crate::protocol::{
    BetterReady, ClientMessage, CompanionActions, CompanionEnd, CompanionOffer, CompanionReady, CompanionStatus, EndStatus, ErrorMessage,
    PROTOCOL_VERSION, ServerMessage, SuggestionEnd, SuggestionStart, TokenChunk, TokenRefreshed,
};
use crate::telemetry::SessionEvent;
use crate::time::{iso8601, unix_now};
use crate::vision::{SayDelta, ScreenAnswer};

/// The session's phone view: the phone's connection, the desktop's offer, and the card as it is now (sent to a phone
/// that joins mid-answer, so it never starts blank).
#[derive(Default)]
pub(super) struct Companion {
    phone: Option<Phone>,
    offer: Option<Offer>,
    card: Option<Card>,
    /// A message from the phone is being handled: errors about it go to the phone, not the desktop.
    replying: bool,
}

struct Phone {
    out: mpsc::Sender<Outbound>,
    inbound: mpsc::Receiver<Inbound>,
    /// The phone's token stops being valid (with the clock leeway): it refreshes before, or its view closes.
    deadline: Instant,
}

#[derive(Clone, Copy)]
struct Offer {
    actions: bool,
}

/// The card as it is: its latest answer's start, its words so far, screen help's Say sentences and answer, its end once
/// it has one, and a better answer offered for it. An answer that ended `superseded` stays the card until what replaces
/// it is known: the fallback's start that names it in `replaces` (after words were shown and the model broke), or the
/// fallback's `better_ready` for it (the same while I speak); nothing at all for a Go deeper refused with no fallback,
/// whose card went back to the answer it was to replace.
struct Card {
    start: SuggestionStart,
    text: String,
    say: String,
    screen: Option<ScreenAnswer>,
    end: Option<SuggestionEnd>,
    better: Option<BetterReady>,
    /// The answer this one takes the place of (`replaces`: Go deeper, a rewrite, a fallback): the card goes back to it
    /// when this one doesn't finish.
    under: Option<Box<Card>>,
}

impl Card {
    fn new(start: &SuggestionStart, under: Option<Card>) -> Self {
        let under = under.map(|mut under| {
            under.under = None;
            Box::new(under)
        });
        Card { start: start.clone(), text: String::new(), say: String::new(), screen: None, end: None, better: None, under }
    }

    fn id(&self) -> &str {
        &self.start.suggestion_id
    }

    fn superseded(&self) -> bool {
        self.end.as_ref().is_some_and(|end| end.status == EndStatus::Superseded)
    }

    /// The answer the card went back to: this one is superseded and nothing has taken its place or been offered for it
    /// (a Go deeper refused with no fallback), so the desktop shows the answer it was to replace.
    fn back_to(&self) -> Option<&Card> {
        self.under.as_deref().filter(|_| self.superseded() && self.better.is_none())
    }

    /// The messages that draw it on a phone that joins now, in the order the card got them.
    fn replay(&self) -> Vec<ServerMessage> {
        if let Some(under) = self.back_to() {
            return under.replay();
        }
        let id = &self.start.suggestion_id;
        let mut now = vec![ServerMessage::SuggestionStart(self.start.clone())];
        if !self.text.is_empty() {
            now.push(ServerMessage::Token(TokenChunk { suggestion_id: id.clone(), text: self.text.clone() }));
        }
        if !self.say.is_empty() {
            now.push(ServerMessage::SayDelta(SayDelta { suggestion_id: id.clone(), text: self.say.clone(), reset: false }));
        }
        if let Some(screen) = &self.screen {
            now.push(ServerMessage::ScreenAnswer(screen.clone()));
        }
        if let Some(end) = &self.end {
            now.push(ServerMessage::SuggestionEnd(end.clone()));
        }
        if let Some(better) = &self.better {
            now.push(ServerMessage::BetterReady(better.clone()));
        }
        now
    }
}

impl Companion {
    pub(super) fn deadline(&self) -> Option<Instant> {
        self.phone.as_ref().map(|phone| phone.deadline)
    }

    pub(super) fn replying(&self) -> bool {
        self.replying
    }

    /// The card's answer with this id, if it is the one on the card.
    fn card_for(&mut self, id: &str) -> Option<&mut Card> {
        self.card.as_mut().filter(|card| card.id() == id)
    }

    /// The card's answer did not finish (cancelled, a SKIP or an error): the answer it took the place of comes back, or
    /// the card is empty.
    fn drop_card(&mut self) {
        self.card = self.card.take().and_then(|card| card.under).map(|under| *under);
    }

    /// What names answer `id` (a start's `replaces`, a `better_ready`'s `for_suggestion`) when the card went back to
    /// that answer (`Card::back_to`): the card is that answer again, so it is resolved against it, as on the desktop.
    fn fold_back_to(&mut self, id: &str) {
        if self.card.as_ref().and_then(Card::back_to).is_some_and(|under| under.id() == id) {
            self.drop_card();
        }
    }

    /// Keeps the card as it is, from what the desktop is sent.
    fn track(&mut self, message: &ServerMessage) {
        match message {
            ServerMessage::SuggestionStart(start) => {
                if let Some(replaces) = start.replaces.as_deref() {
                    self.fold_back_to(replaces);
                }
                let replaced = self.card.take().filter(|card| start.replaces.as_deref() == Some(card.id()));
                // A fallback taking a broken answer's place goes back, if it doesn't finish, to what the broken one
                // replaced: the broken words are no answer to return to.
                let under = replaced.and_then(|card| if card.superseded() { card.under.map(|under| *under) } else { Some(card) });
                self.card = Some(Card::new(start, under));
            }
            ServerMessage::Token(chunk) => {
                if let Some(card) = self.card_for(&chunk.suggestion_id) {
                    card.text.push_str(&chunk.text);
                }
            }
            ServerMessage::SayDelta(delta) => {
                if let Some(card) = self.card_for(&delta.suggestion_id) {
                    if delta.reset {
                        card.say.clear();
                    }
                    if !card.say.is_empty() && !delta.text.is_empty() {
                        card.say.push(' ');
                    }
                    card.say.push_str(&delta.text);
                }
            }
            ServerMessage::ScreenAnswer(answer) => {
                if let Some(card) = self.card_for(&answer.suggestion_id) {
                    card.screen = Some(without_edits(answer));
                }
            }
            ServerMessage::BetterReady(better) => {
                self.fold_back_to(&better.for_suggestion);
                if let Some(card) = self.card_for(&better.for_suggestion) {
                    card.better = Some(better.clone());
                }
            }
            ServerMessage::SuggestionEnd(end) if self.card.as_ref().is_some_and(|card| card.id() == end.suggestion_id) => {
                if end.status == EndStatus::Cancelled {
                    self.drop_card();
                } else if let Some(card) = self.card.as_mut() {
                    // Done, or superseded: kept until what replaces it is known.
                    card.end = Some(end.clone());
                }
            }
            ServerMessage::Skip(skip) if self.card.as_ref().is_some_and(|card| card.id() == skip.suggestion_id) => self.drop_card(),
            ServerMessage::Error(error) if self.card.as_ref().is_some_and(|card| error.suggestion_id.as_deref() == Some(card.id())) => {
                self.drop_card();
            }
            _ => {}
        }
    }
}

/// Screen help's answer as the phone gets it: without `edits`. Their find and replace text comes from the person's own
/// project files, and only the desktop can apply them.
fn without_edits(answer: &ScreenAnswer) -> ScreenAnswer {
    ScreenAnswer { edits: None, ..answer.clone() }
}

/// What the phone gets of a message to the desktop: the card's events (answers, chips' results, hints, practice's
/// questions and feedback; screen help's answer without its edits), and a failed suggestion's error. Never `ready`,
/// the desktop's replies or its token.
fn for_phone(message: &ServerMessage) -> Option<ServerMessage> {
    match message {
        ServerMessage::SuggestionStart(_)
        | ServerMessage::Token(_)
        | ServerMessage::SuggestionEnd(_)
        | ServerMessage::Skip(_)
        | ServerMessage::ModeChanged(_)
        | ServerMessage::UpgradeHint(_)
        | ServerMessage::Notice(_)
        | ServerMessage::BetterReady(_)
        | ServerMessage::NewQuestion(_)
        | ServerMessage::SayDelta(_)
        | ServerMessage::PracticeQuestion(_)
        | ServerMessage::PracticeDone(_)
        | ServerMessage::PracticeFeedback(_)
        | ServerMessage::PracticeEnglish(_) => Some(message.clone()),
        ServerMessage::ScreenAnswer(answer) => Some(ServerMessage::ScreenAnswer(without_edits(answer))),
        ServerMessage::Error(error) if error.suggestion_id.is_some() && !error.fatal => {
            Some(ServerMessage::Error(ErrorMessage { in_reply_to: None, ..error.clone() }))
        }
        _ => None,
    }
}

/// Help me now and the card's chips: all the phone may press.
fn is_press(message: &ClientMessage) -> bool {
    matches!(
        message,
        ClientMessage::HelpNow(_)
            | ClientMessage::Regenerate(_)
            | ClientMessage::Shorter(_)
            | ClientMessage::Formal(_)
            | ClientMessage::Detailed(_)
            | ClientMessage::Humanize(_)
            | ClientMessage::Deeper(_)
            | ClientMessage::Simpler(_)
            | ClientMessage::Translate(_)
            | ClientMessage::GoDeeper(_)
    )
}

/// Async: the phone's next message, or never without a phone.
pub(super) async fn next_inbound(companion: &mut Companion) -> Option<Inbound> {
    match companion.phone.as_mut() {
        Some(phone) => phone.inbound.recv().await,
        None => std::future::pending().await,
    }
}

impl Engine {
    /// The desktop's `companion_offer`: the phone may follow the session (and press, when allowed), or its view closes.
    pub(super) fn on_companion_offer(&mut self, offer: CompanionOffer) {
        if offer.on {
            let actions = offer.allow_companion_actions;
            let changed = self.companion.offer.is_some_and(|was| was.actions != actions);
            self.companion.offer = Some(Offer { actions });
            if changed {
                self.tell_phone(ServerMessage::CompanionActions(CompanionActions { allowed: actions }));
            }
        } else {
            self.companion.offer = None;
            self.end_companion("stopped");
        }
        self.companion_status();
    }

    pub(super) fn companion_offered(&self) -> bool {
        self.companion.offer.is_some()
    }

    /// Tells the desktop whether the session is offered to the phone and whether the phone follows it.
    pub(super) fn companion_status(&mut self) {
        let status = CompanionStatus { offered: self.companion.offer.is_some(), connected: self.companion.phone.is_some() };
        self.emit(ServerMessage::Companion(status));
    }

    /// A phone with a companion token for this session (checked in the registry): it follows the session when the
    /// desktop offers it, taking over from an earlier phone; otherwise it is turned away (`companion_not_offered`).
    pub(super) fn attach_companion(&mut self, connection: Connection) {
        let Some(offer) = self.companion.offer else {
            let refused = ErrorMessage::new("companion_not_offered", "This session is not shown on the phone. Choose Show on my phone on the desktop.").retry().fatal();
            let _ = connection.out.try_send(Outbound::Message(ServerMessage::Error(refused)));
            let _ = connection.out.try_send(Outbound::Close { code: close::NOT_LIVE, reason: "not shown on the phone" });
            self.companion_event("refused");
            return;
        };
        let replaced = self.companion.phone.take();
        if let Some(old) = &replaced {
            let _ = old.out.try_send(Outbound::Close { code: close::REPLACED, reason: "replaced by a newer connection" });
        }
        let deadline = deadline_for(connection.claims.exp);
        let ready = CompanionReady {
            protocol: PROTOCOL_VERSION,
            session_id: self.session_id.clone(),
            mode: self.effective,
            practice: self.claims.practice,
            actions: offer.actions,
            rewrites: self.rewrites(),
            key_words: self.key_words,
            expires_at: iso8601(connection.claims.exp),
        };
        self.companion.phone = Some(Phone { out: connection.out, inbound: connection.inbound, deadline });
        self.tell_phone(ServerMessage::CompanionReady(Box::new(ready)));
        // The card as it is now: the latest answer, its words (or screen help's Say sentences and answer) so far, its
        // end and a better answer offered for it.
        for message in self.companion.card.as_ref().map(Card::replay).unwrap_or_default() {
            self.tell_phone(message);
        }
        self.companion_event(if replaced.is_some() { "replaced" } else { "joined" });
        if replaced.is_none() {
            self.companion_status();
        }
    }

    /// A message from the phone: its own token refresh; Help me now and the chips while the desktop allows them and
    /// is connected; nothing else (`companion_read_only`).
    pub(super) fn on_companion_message(&mut self, inbound: Inbound) {
        let seq = inbound.seq;
        let refuse = |code: &'static str, message: &'static str| ServerMessage::Error(ErrorMessage::new(code, message).in_reply_to(seq));
        let token = match &inbound.message {
            ClientMessage::TokenRefresh(refresh) => Some(refresh.token.clone()),
            _ => None,
        };
        if let Some(token) = token {
            self.companion_token_refresh(&token, seq);
        } else if !is_press(&inbound.message) {
            self.tell_phone(refuse("companion_read_only", "The phone shows the session; the desktop runs it."));
        } else if !self.companion.offer.is_some_and(|offer| offer.actions) {
            self.tell_phone(refuse("companion_actions_off", "Help me now and the buttons are off on the phone. Turn them on in the desktop's settings."));
        } else if self.conn.is_none() {
            // Assist time runs only while the desktop is connected; it may be back in a moment.
            let error = ErrorMessage::new("companion_desktop_away", "The desktop is reconnecting. Try again in a moment.").retry().in_reply_to(seq);
            self.tell_phone(ServerMessage::Error(error));
        } else {
            self.companion.replying = true;
            self.on_message(inbound);
            self.companion.replying = false;
        }
    }

    /// The phone's new token: the same session, a companion token of the same person. Its view goes on to the new
    /// `exp`; the session's own token, clock and budget are untouched.
    fn companion_token_refresh(&mut self, token: &str, seq: Option<u64>) {
        let verified = self.deps.verifier.verify_for_session(token, &self.session_id, unix_now());
        let answer = match verified {
            Ok(claims) if claims.is_companion() && claims.sub == self.user && claims.ws == self.claims.ws => {
                if let Some(phone) = self.companion.phone.as_mut() {
                    phone.deadline = deadline_for(claims.exp);
                }
                ServerMessage::TokenRefreshed(TokenRefreshed { expires_at: iso8601(claims.exp) })
            }
            Ok(_) => ServerMessage::Error(ErrorMessage::new("token_refresh_rejected", "The new token is not this phone's for this session.").in_reply_to(seq)),
            Err(error) => {
                self.deps.telemetry.event(&SessionEvent::AuthRejected { reason: error.reason() });
                ServerMessage::Error(ErrorMessage::new("token_refresh_rejected", error.to_string()).in_reply_to(seq))
            }
        };
        self.tell_phone(answer);
    }

    /// The phone's token ran out without a refresh: its view closes (`4401`); it joins again with a new token.
    pub(super) fn on_companion_token_expired(&mut self) {
        let expired = ErrorMessage::new(AuthError::Expired.code(), "The phone's token has expired. Connect again with a new token.").retry().fatal();
        self.tell_phone(ServerMessage::Error(expired));
        if let Some(phone) = self.companion.phone.take() {
            let _ = phone.out.try_send(Outbound::Close { code: close::TOKEN_EXPIRED, reason: "token expired" });
        }
        self.companion_left("token_expired");
    }

    /// The phone went away (its socket closed, or it fell too far behind).
    pub(super) fn companion_left(&mut self, why: &'static str) {
        self.companion.phone = None;
        self.companion_event(why);
        self.companion_status();
    }

    /// Closes the phone's view: `companion_end` with the reason, then `4410`.
    pub(super) fn end_companion(&mut self, reason: &'static str) {
        if self.companion.phone.is_none() {
            return;
        }
        self.tell_phone(ServerMessage::CompanionEnd(CompanionEnd { reason }));
        if let Some(phone) = self.companion.phone.take() {
            let _ = phone.out.try_send(Outbound::Close { code: close::ENDED, reason });
        }
        self.companion_event(reason);
    }

    /// The relay is restarting: the phone reconnects as the desktop does (`1012`).
    pub(super) fn shutdown_companion(&mut self) {
        if let Some(phone) = self.companion.phone.take() {
            let _ = phone.out.try_send(Outbound::Close { code: close::SERVICE_RESTART, reason: "relay restarting" });
        }
    }

    /// What the desktop is sent, to the phone too when it is one of the card's events (called by `emit`, so the first
    /// words reach both at the same moment).
    pub(super) fn forward_to_companion(&mut self, message: &ServerMessage) {
        self.companion.track(message);
        if self.companion.phone.is_some()
            && let Some(copy) = for_phone(message)
        {
            self.tell_phone(copy);
        }
    }

    /// A message to the phone; a phone that fell too far behind, or whose socket closed, is let go.
    pub(super) fn tell_phone(&mut self, message: ServerMessage) {
        let Some(phone) = &self.companion.phone else {
            return;
        };
        match phone.out.try_send(Outbound::Message(message)) {
            Ok(()) => {}
            Err(mpsc::error::TrySendError::Full(_)) => self.companion_left("too_slow"),
            Err(mpsc::error::TrySendError::Closed(_)) => self.companion_left("closed"),
        }
    }

    fn companion_event(&self, what: &'static str) {
        self.deps.telemetry.event(&SessionEvent::Companion { session: self.session_id.clone(), what });
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::domain::{EffectiveMode, Mode};
    use crate::protocol::{Latency, ModeChanged, ModeReason, SuggestionKind, UsageReport};

    fn start(id: &str) -> SuggestionStart {
        SuggestionStart {
            suggestion_id: id.into(),
            turn_id: Some("t1".into()),
            kind: SuggestionKind::Answer,
            mode: Mode::Fast,
            model: "m".into(),
            speculative: false,
            draft: false,
            replaces: None,
        }
    }

    fn end(id: &str, status: EndStatus) -> SuggestionEnd {
        SuggestionEnd { suggestion_id: id.into(), status, model: "m".into(), latency: Latency::default(), usage: UsageReport::default(), answer: None }
    }

    #[test]
    fn the_phone_gets_the_cards_events_and_never_the_desktops_own() {
        let token = ServerMessage::Token(TokenChunk { suggestion_id: "s1".into(), text: "Hello".into() });
        assert!(for_phone(&token).is_some());
        assert!(for_phone(&ServerMessage::SuggestionStart(start("s1"))).is_some());
        let mode = ServerMessage::ModeChanged(ModeChanged { from: EffectiveMode::Assist(Mode::Balanced), to: EffectiveMode::Assist(Mode::Fast), reason: ModeReason::Budget });
        assert!(for_phone(&mode).is_some());
        // The desktop's own: its token, its replies, a fatal error, the phone status itself.
        assert!(for_phone(&ServerMessage::TokenRefreshed(TokenRefreshed { expires_at: "x".into() })).is_none());
        assert!(for_phone(&ServerMessage::Error(ErrorMessage::new("bad_message", "x").in_reply_to(Some(4)))).is_none());
        assert!(for_phone(&ServerMessage::Error(ErrorMessage { suggestion_id: Some("s1".into()), ..ErrorMessage::new("x", "y").fatal() })).is_none());
        assert!(for_phone(&ServerMessage::Companion(CompanionStatus { offered: true, connected: true })).is_none());
        // A failed suggestion's error reaches the phone, without the desktop's `in_reply_to`.
        let failed = ErrorMessage { suggestion_id: Some("s1".into()), ..ErrorMessage::new("provider_error", "y").in_reply_to(Some(7)) };
        let Some(ServerMessage::Error(copy)) = for_phone(&ServerMessage::Error(failed)) else { panic!("forwarded") };
        assert_eq!((copy.suggestion_id.as_deref(), copy.in_reply_to), (Some("s1"), None));
    }

    #[test]
    fn the_card_keeps_the_latest_answer_and_lets_go_of_a_replaced_one() {
        let mut companion = Companion::default();
        companion.track(&ServerMessage::SuggestionStart(start("s1")));
        companion.track(&ServerMessage::Token(TokenChunk { suggestion_id: "s1".into(), text: "Tell them ".into() }));
        companion.track(&ServerMessage::Token(TokenChunk { suggestion_id: "other".into(), text: "ignored".into() }));
        companion.track(&ServerMessage::Token(TokenChunk { suggestion_id: "s1".into(), text: "about Lahore.".into() }));
        companion.track(&ServerMessage::SuggestionEnd(end("s1", EndStatus::Done)));
        let card = companion.card.as_ref().expect("a card");
        assert_eq!((card.text.as_str(), card.end.is_some()), ("Tell them about Lahore.", true));

        // Superseded: it stays until what replaces it is known. Cancelled: gone.
        companion.track(&ServerMessage::SuggestionStart(start("s2")));
        companion.track(&ServerMessage::SuggestionEnd(end("s2", EndStatus::Superseded)));
        assert_eq!(shown(&companion), Some(("s2".to_owned(), String::new())));
        companion.track(&ServerMessage::SuggestionStart(start("s3")));
        companion.track(&ServerMessage::SuggestionEnd(end("s3", EndStatus::Cancelled)));
        assert!(companion.card.is_none());
    }

    /// The answer a phone joining now is shown: its id and its words.
    fn shown(companion: &Companion) -> Option<(String, String)> {
        let replay = companion.card.as_ref()?.replay();
        let ServerMessage::SuggestionStart(start) = &replay[0] else { panic!("a start first") };
        let text = replay.iter().filter_map(|m| if let ServerMessage::Token(t) = m { Some(t.text.as_str()) } else { None }).collect();
        Some((start.suggestion_id.clone(), text))
    }

    #[test]
    fn a_broken_answer_stays_the_card_until_its_fallback_takes_its_place_or_is_offered_for_it() {
        let token = |id: &str, text: &str| ServerMessage::Token(TokenChunk { suggestion_id: id.into(), text: text.into() });
        let replacing = |id: &str, replaces: &str| ServerMessage::SuggestionStart(SuggestionStart { replaces: Some(replaces.into()), ..start(id) });
        let mut companion = Companion::default();
        companion.track(&ServerMessage::SuggestionStart(start("a")));
        companion.track(&token("a", "Answer."));
        companion.track(&ServerMessage::SuggestionEnd(end("a", EndStatus::Done)));

        // A rewrite breaks after its first words; its fallback takes its place, and goes back to the answer if it
        // doesn't finish (not to the broken words).
        companion.track(&replacing("r", "a"));
        companion.track(&token("r", "Brok"));
        companion.track(&ServerMessage::SuggestionEnd(end("r", EndStatus::Superseded)));
        assert_eq!(shown(&companion), Some(("a".to_owned(), "Answer.".to_owned())), "nothing in its place yet: the answer it replaced");
        companion.track(&replacing("f", "r"));
        companion.track(&token("f", "Fallback."));
        assert_eq!(shown(&companion), Some(("f".to_owned(), "Fallback.".to_owned())));
        companion.track(&ServerMessage::SuggestionEnd(end("f", EndStatus::Cancelled)));
        assert_eq!(shown(&companion), Some(("a".to_owned(), "Answer.".to_owned())));

        // While I speak: the broken answer stays, with its fallback offered as better_ready.
        companion.track(&ServerMessage::SuggestionStart(start("b")));
        companion.track(&token("b", "Half"));
        companion.track(&ServerMessage::SuggestionEnd(end("b", EndStatus::Superseded)));
        assert_eq!(shown(&companion), Some(("b".to_owned(), "Half".to_owned())));
        companion.track(&ServerMessage::BetterReady(BetterReady { suggestion_id: "g".into(), for_suggestion: "b".into(), text: "Whole.".into() }));
        let replay = companion.card.as_ref().unwrap().replay();
        assert_eq!(kinds(&replay), ["suggestion_start", "token", "suggestion_end", "better_ready"]);

        // A broken rewrite while I speak, with its fallback offered: it stays too, not the answer under it.
        companion.track(&ServerMessage::SuggestionStart(start("c")));
        companion.track(&ServerMessage::SuggestionEnd(end("c", EndStatus::Done)));
        companion.track(&replacing("s", "c"));
        companion.track(&token("s", "Short"));
        companion.track(&ServerMessage::SuggestionEnd(end("s", EndStatus::Superseded)));
        companion.track(&ServerMessage::BetterReady(BetterReady { suggestion_id: "h".into(), for_suggestion: "s".into(), text: "Shorter.".into() }));
        assert_eq!(shown(&companion), Some(("s".to_owned(), "Short".to_owned())));
    }

    #[test]
    fn after_a_refused_go_deeper_the_card_is_the_answer_again_for_what_comes_next() {
        let token = |id: &str, text: &str| ServerMessage::Token(TokenChunk { suggestion_id: id.into(), text: text.into() });
        let replacing = |id: &str, replaces: &str| ServerMessage::SuggestionStart(SuggestionStart { replaces: Some(replaces.into()), ..start(id) });
        let refused_go_deeper = |companion: &mut Companion, id: &str, of: &str| {
            companion.track(&replacing(id, of));
            companion.track(&ServerMessage::SuggestionEnd(end(id, EndStatus::Superseded)));
            assert_eq!(shown(companion), Some((of.to_owned(), "Answer.".to_owned())), "the card went back to the answer");
        };
        let mut companion = Companion::default();
        companion.track(&ServerMessage::SuggestionStart(start("a")));
        companion.track(&token("a", "Answer."));
        companion.track(&ServerMessage::SuggestionEnd(end("a", EndStatus::Done)));

        // Go deeper refused with no fallback, then Shorter of the answer (the desktop's card), cancelled: the answer.
        refused_go_deeper(&mut companion, "g", "a");
        companion.track(&replacing("r", "a"));
        companion.track(&token("r", "Sho"));
        assert_eq!(shown(&companion), Some(("r".to_owned(), "Sho".to_owned())));
        companion.track(&ServerMessage::SuggestionEnd(end("r", EndStatus::Cancelled)));
        assert_eq!(shown(&companion), Some(("a".to_owned(), "Answer.".to_owned())), "not an empty card");

        // Refused again, then a better answer offered for the answer: the answer, with it.
        refused_go_deeper(&mut companion, "g2", "a");
        companion.track(&ServerMessage::BetterReady(BetterReady { suggestion_id: "p".into(), for_suggestion: "a".into(), text: "Better.".into() }));
        let card = companion.card.as_ref().expect("a card");
        assert_eq!((card.id(), card.better.as_ref().map(|b| b.suggestion_id.as_str())), ("a", Some("p")));
        assert_eq!(kinds(&card.replay()), ["suggestion_start", "token", "suggestion_end", "better_ready"]);

        // Something naming the refused one itself still resolves against it (its fallback while I speak).
        refused_go_deeper(&mut companion, "g3", "a");
        companion.track(&ServerMessage::BetterReady(BetterReady { suggestion_id: "f".into(), for_suggestion: "g3".into(), text: "Deeper.".into() }));
        assert_eq!(companion.card.as_ref().map(Card::id), Some("g3"));
    }

    fn screen(id: &str) -> ScreenAnswer {
        ScreenAnswer {
            suggestion_id: id.into(),
            intent: crate::vision::Intent::Change,
            say: "I'd add a ⟦phone⟧ rule.".into(),
            where_: Some("In the store method.".into()),
            plan: Vec::new(),
            code: Vec::new(),
            open_next: None,
            scroll_down: false,
            estimate: None,
            truncated: false,
            edits: Some(vec![crate::vision::Edit { path: "app/User.php".into(), find: "secret line".into(), replace: "x".into() }]),
            looks_left: Some(9),
        }
    }

    fn kinds(messages: &[ServerMessage]) -> Vec<String> {
        messages.iter().map(|message| serde_json::to_value(message).unwrap()["type"].as_str().unwrap().to_owned()).collect()
    }

    #[test]
    fn the_phone_never_gets_screen_help_s_edits() {
        let Some(ServerMessage::ScreenAnswer(copy)) = for_phone(&ServerMessage::ScreenAnswer(screen("s1"))) else { panic!("forwarded") };
        assert_eq!(copy.edits, None);
        assert_eq!((copy.say.as_str(), copy.looks_left), ("I'd add a ⟦phone⟧ rule.", Some(9)), "the rest as the desktop has it");
        assert!(!serde_json::to_string(&copy).unwrap().contains("secret line"));
    }

    #[test]
    fn the_card_keeps_screen_help_s_say_and_answer_and_a_better_one_and_goes_back_under_a_failed_rewrite() {
        // Screen help: the Say sentences as the card shows them (a reset clears them), then the answer without edits.
        let mut companion = Companion::default();
        companion.track(&ServerMessage::SuggestionStart(start("s1")));
        for (text, reset) in [("One.", false), ("Let me take a closer look.", true), ("Two.", true), ("Three.", false)] {
            companion.track(&ServerMessage::SayDelta(SayDelta { suggestion_id: "s1".into(), text: text.into(), reset }));
        }
        companion.track(&ServerMessage::ScreenAnswer(screen("s1")));
        companion.track(&ServerMessage::SuggestionEnd(end("s1", EndStatus::Done)));
        let replay = companion.card.as_ref().unwrap().replay();
        assert_eq!(kinds(&replay), ["suggestion_start", "say_delta", "screen_answer", "suggestion_end"]);
        let ServerMessage::SayDelta(say) = &replay[1] else { panic!() };
        assert_eq!((say.text.as_str(), say.reset), ("Two. Three.", false));
        let ServerMessage::ScreenAnswer(answer) = &replay[2] else { panic!() };
        assert_eq!(answer.edits, None);

        // A better answer offered for the card's answer comes with it; one for another answer doesn't.
        companion.track(&ServerMessage::SuggestionStart(start("s2")));
        companion.track(&ServerMessage::Token(TokenChunk { suggestion_id: "s2".into(), text: "Draft.".into() }));
        companion.track(&ServerMessage::SuggestionEnd(end("s2", EndStatus::Done)));
        companion.track(&ServerMessage::BetterReady(BetterReady { suggestion_id: "b1".into(), for_suggestion: "s1".into(), text: "No.".into() }));
        companion.track(&ServerMessage::BetterReady(BetterReady { suggestion_id: "s3".into(), for_suggestion: "s2".into(), text: "Better.".into() }));
        let replay = companion.card.as_ref().unwrap().replay();
        assert_eq!(kinds(&replay), ["suggestion_start", "token", "suggestion_end", "better_ready"]);
        let ServerMessage::BetterReady(better) = &replay[3] else { panic!() };
        assert_eq!(better.text, "Better.");

        // A rewrite that replaces it and doesn't finish (cancelled, or a Go deeper refused with no fallback): the card
        // goes back to the answer it replaced.
        for (id, status) in [("d1", EndStatus::Cancelled), ("d2", EndStatus::Superseded)] {
            companion.track(&ServerMessage::SuggestionStart(SuggestionStart { replaces: Some("s2".into()), ..start(id) }));
            companion.track(&ServerMessage::Token(TokenChunk { suggestion_id: id.into(), text: "Deeper".into() }));
            assert_eq!(shown(&companion), Some((id.to_owned(), "Deeper".to_owned())));
            companion.track(&ServerMessage::SuggestionEnd(end(id, status)));
            assert_eq!(shown(&companion), Some(("s2".to_owned(), "Draft.".to_owned())));
        }
        let replay = companion.card.as_ref().unwrap().replay();
        assert_eq!(kinds(&replay).last().map(String::as_str), Some("better_ready"), "with its better answer");

        // A SKIP or an error for the card's answer clears it; one for another answer leaves it.
        let skip = |id: &str| ServerMessage::Skip(crate::protocol::Skip { suggestion_id: id.into(), turn_id: None, latency: Latency::default(), usage: UsageReport::default() });
        companion.track(&ServerMessage::SuggestionStart(start("s4")));
        companion.track(&skip("other"));
        assert!(companion.card.is_some());
        companion.track(&skip("s4"));
        assert!(companion.card.is_none());
        let failed = |id: &str| ServerMessage::Error(ErrorMessage { suggestion_id: Some(id.into()), ..ErrorMessage::new("provider_error", "y") });
        companion.track(&ServerMessage::SuggestionStart(start("s5")));
        companion.track(&failed("other"));
        assert!(companion.card.is_some());
        companion.track(&failed("s5"));
        assert!(companion.card.is_none());
    }
}
