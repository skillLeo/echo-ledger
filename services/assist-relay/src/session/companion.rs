//! The phone's view of a running session ("Show on my phone", V23-33): a calm second screen with larger text.
//!
//! The desktop offers the session with `companion_offer`. The person's signed-in phone then joins with a companion
//! token (`role: "companion"`) for the same session, user and workspace, which the registry checks before the phone
//! reaches the session. The phone gets what the card gets, from the same `emit` and at the same moment, plus the
//! session's end. It never sends audio, context or screen pictures. It may press Help me now and the card's chips only
//! while the desktop allows it (`allow_companion_actions`, on by default) and is connected itself. One phone at a time:
//! a newer one takes the view over, so a phone that lost its network can come straight back. The phone starts no model
//! call of its own and writes no usage: it has no clock, and its token's budget is never read.

use tokio::sync::mpsc;
use tokio::time::Instant;

use super::{Connection, Engine, Inbound, Outbound, close, deadline_for};
use crate::auth::AuthError;
use crate::protocol::{
    ClientMessage, CompanionActions, CompanionEnd, CompanionOffer, CompanionReady, CompanionStatus, EndStatus, ErrorMessage, PROTOCOL_VERSION,
    ServerMessage, SuggestionEnd, SuggestionStart, TokenChunk, TokenRefreshed,
};
use crate::telemetry::SessionEvent;
use crate::time::{iso8601, unix_now};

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

/// The card's latest answer: its start, its words so far, and its end once it has one.
struct Card {
    start: SuggestionStart,
    text: String,
    end: Option<SuggestionEnd>,
}

impl Companion {
    pub(super) fn deadline(&self) -> Option<Instant> {
        self.phone.as_ref().map(|phone| phone.deadline)
    }

    pub(super) fn replying(&self) -> bool {
        self.replying
    }

    /// Keeps the card's latest answer, from what the desktop is sent.
    fn track(&mut self, message: &ServerMessage) {
        match message {
            ServerMessage::SuggestionStart(start) => {
                self.card = Some(Card { start: start.clone(), text: String::new(), end: None });
            }
            ServerMessage::Token(chunk) => {
                if let Some(card) = self.card.as_mut().filter(|card| card.start.suggestion_id == chunk.suggestion_id) {
                    card.text.push_str(&chunk.text);
                }
            }
            ServerMessage::SuggestionEnd(end) => {
                if self.card.as_ref().is_some_and(|card| card.start.suggestion_id == end.suggestion_id) {
                    if end.status == EndStatus::Done {
                        if let Some(card) = self.card.as_mut() {
                            card.end = Some(end.clone());
                        }
                    } else {
                        // Cancelled or replaced: what follows takes the card.
                        self.card = None;
                    }
                }
            }
            _ => {}
        }
    }
}

/// What the phone gets of a message to the desktop: the card's events (answers, chips' results, hints, practice's
/// questions and feedback), and a failed suggestion's error. Never `ready`, the desktop's replies or its token.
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
        | ServerMessage::ScreenAnswer(_)
        | ServerMessage::PracticeQuestion(_)
        | ServerMessage::PracticeDone(_)
        | ServerMessage::PracticeFeedback(_)
        | ServerMessage::PracticeEnglish(_) => Some(message.clone()),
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
                self.to_phone(ServerMessage::CompanionActions(CompanionActions { allowed: actions }));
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
        self.to_phone(ServerMessage::CompanionReady(Box::new(ready)));
        // The card as it is now: the latest answer, its words so far and its end.
        if let Some(card) = &self.companion.card {
            let mut now = vec![ServerMessage::SuggestionStart(card.start.clone())];
            if !card.text.is_empty() {
                now.push(ServerMessage::Token(TokenChunk { suggestion_id: card.start.suggestion_id.clone(), text: card.text.clone() }));
            }
            if let Some(end) = &card.end {
                now.push(ServerMessage::SuggestionEnd(end.clone()));
            }
            for message in now {
                self.to_phone(message);
            }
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
            self.to_phone(refuse("companion_read_only", "The phone shows the session; the desktop runs it."));
        } else if !self.companion.offer.is_some_and(|offer| offer.actions) {
            self.to_phone(refuse("companion_actions_off", "Help me now and the buttons are off on the phone. Turn them on in the desktop's settings."));
        } else if self.conn.is_none() {
            // Assist time runs only while the desktop is connected; it may be back in a moment.
            let error = ErrorMessage::new("companion_desktop_away", "The desktop is reconnecting. Try again in a moment.").retry().in_reply_to(seq);
            self.to_phone(ServerMessage::Error(error));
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
        self.to_phone(answer);
    }

    /// The phone's token ran out without a refresh: its view closes (`4401`); it joins again with a new token.
    pub(super) fn on_companion_token_expired(&mut self) {
        let expired = ErrorMessage::new(AuthError::Expired.code(), "The phone's token has expired. Connect again with a new token.").retry().fatal();
        self.to_phone(ServerMessage::Error(expired));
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
        self.to_phone(ServerMessage::CompanionEnd(CompanionEnd { reason }));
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
            self.to_phone(copy);
        }
    }

    /// A message to the phone; a phone that fell too far behind, or whose socket closed, is let go.
    pub(super) fn to_phone(&mut self, message: ServerMessage) {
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

        companion.track(&ServerMessage::SuggestionStart(start("s2")));
        companion.track(&ServerMessage::SuggestionEnd(end("s2", EndStatus::Superseded)));
        assert!(companion.card.is_none());
    }
}
