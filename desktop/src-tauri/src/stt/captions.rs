//! Caption events for the overlay and a rolling buffer of final turns ("copy last 2 minutes", live transcript upload).

use std::collections::{HashMap, HashSet, VecDeque};
use std::ops::{Deref, DerefMut};
use std::sync::Mutex;

use madad_core::number_parts::joined;
use madad_ear::AsCaption;
use madad_ear::turns::{Caption, Turns};
use serde::Serialize;
use tauri::ipc::Channel as IpcChannel;

use crate::net::models::SegmentDto;

/// A `Status` with `retry` has the window offer Retry: captions are reconnecting or unavailable (PILL-05).
/// `Probe` is the latency probe's note (development only: `stt::latency`). The caption just sent carried word `id`
/// and the window says when it has painted it. Timings only.
/// `Retract` takes back a final line already shown: it was the echo of a sentence the other channel heard where it was
/// said (`stt::echo`). The window removes its newest line of `channel` with exactly `text`.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase", rename_all_fields = "camelCase", tag = "kind")]
pub enum CaptionEvent {
    Partial { speaker: String, channel: u8, text: String },
    Final { speaker: String, channel: u8, text: String, start_ms: u64, end_ms: u64 },
    Status { live: bool, recording: bool, provider: Option<String>, message: Option<String>, retry: bool, plan: Option<PlanOffer> },
    Clear,
    Probe { id: u64 },
    Retract { channel: u8, text: String },
}

impl AsCaption for CaptionEvent {
    fn as_caption(&self) -> Option<Caption> {
        match self {
            Self::Partial { text, .. } => Some(Caption::Partial { text: text.clone() }),
            Self::Final { text, start_ms, end_ms, .. } => Some(Caption::Final { text: text.clone(), start_ms: *start_ms, end_ms: *end_ms }),
            _ => None,
        }
    }
}

/// The plan that has what was refused for the plan (`403 feature_not_in_plan`, its `lowest_plan`): its key, for the
/// upgrade sheet, and its name as people read it. A status's `plan` while live captions stay refused for the plan
/// (API 2.0.0-ch), so the caption window offers See plans.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct PlanOffer {
    pub plan: String,
    pub name: String,
}

impl PlanOffer {
    /// The offer a refusal for the plan carries (pure): none for any other error, or with no plan on offer.
    pub fn of(e: &crate::error::AppError) -> Option<Self> {
        match e {
            crate::error::AppError::Coded { code, detail } if code == "feature_not_in_plan" => {
                let plan = detail["lowest_plan"].as_str().filter(|p| crate::plan::is_plan_key(p))?;
                Some(Self { plan: plan.to_string(), name: crate::plan::plan_name(plan) })
            }
            _ => None,
        }
    }
}

/// Fan-out to every subscribed webview (overlay, dictation box, main window).
#[derive(Default)]
pub struct CaptionHub {
    inner: Mutex<HubInner>,
}

#[derive(Default)]
struct HubInner {
    subscribers: Vec<(String, IpcChannel<CaptionEvent>)>,
    /// What each caption window shows now. Windows are built on demand (C9), so a window that subscribes late gets
    /// this first and loses nothing sent while it was being built.
    shown: HashMap<String, ShownCaptions>,
    /// The channels of a window whose engine writes an Arabic number in parts ([`CaptionHub::numbers_in_parts`]).
    in_parts: HashMap<String, HashSet<u8>>,
}

impl HubInner {
    /// `event` as `window` shows it: a number in one piece where its engine writes it in parts. A line is taken back as
    /// it was shown.
    fn as_shown(&self, window: &str, event: &CaptionEvent) -> CaptionEvent {
        let mut event = event.clone();
        let in_parts = |channel: u8| self.in_parts.get(window).is_some_and(|channels| channels.contains(&channel));
        match &mut event {
            CaptionEvent::Partial { channel, text, .. } if in_parts(*channel) => {
                if let Some(one) = joined(text, false) {
                    *text = one;
                }
            }
            CaptionEvent::Final { channel, text, .. } if in_parts(*channel) => {
                if let Some(one) = joined(text, true) {
                    *text = one;
                }
            }
            // By now another engine may be heard there.
            CaptionEvent::Retract { channel, text } => {
                let newest = |text: &str| self.shown.get(window).and_then(|shown| shown.newest(*channel, text));
                if let Some(one) = joined(text, true)
                    && newest(&one) > newest(text)
                {
                    *text = one;
                }
            }
            _ => {}
        }
        event
    }
}

impl CaptionHub {
    pub fn subscribe(&self, label: &str, channel: IpcChannel<CaptionEvent>) {
        let mut inner = self.inner.lock().unwrap();
        for event in inner.shown.get(label).map(ShownCaptions::replay).unwrap_or_default() {
            let _ = channel.send(event);
        }
        inner.subscribers.retain(|(l, _)| l != label); // one channel per window (replaced on remount)
        inner.subscribers.push((label.to_string(), channel));
    }

    /// The window is gone; its captions are still kept for the next one.
    pub fn unsubscribe(&self, label: &str) {
        self.inner.lock().unwrap().subscribers.retain(|(l, _)| l != label);
    }

    /// Whether the engine that `channel` of `targets` is heard by writes an Arabic number in parts (`join_numbers` of its
    /// grant): these windows then show it in one piece (`madad_core::number_parts`). What is kept stays as it was heard.
    pub fn numbers_in_parts(&self, targets: &[&str], channel: u8, yes: bool) {
        let mut inner = self.inner.lock().unwrap();
        for target in targets {
            if yes {
                inner.in_parts.entry((*target).to_string()).or_default().insert(channel);
            } else if let Some(channels) = inner.in_parts.get_mut(*target) {
                channels.remove(&channel);
            }
        }
    }

    pub fn send(&self, targets: &[&str], event: CaptionEvent) {
        let mut inner = self.inner.lock().unwrap();
        for target in targets {
            let event = inner.as_shown(target, &event);
            inner.shown.entry((*target).to_string()).or_default().push(&event);
            inner.subscribers.retain(|(label, ch)| label != target || ch.send(event.clone()).is_ok());
        }
    }
}

/// Final lines kept per window for a late subscriber (the overlay keeps as many).
pub const REPLAY_LINES: usize = 200;

/// The caption state of one window: the last status, the newest final lines and each channel's partial line.
#[derive(Debug, Default)]
pub struct ShownCaptions {
    status: Option<CaptionEvent>,
    lines: VecDeque<CaptionEvent>,
}

impl ShownCaptions {
    /// The place of the newest finished line of `channel` with exactly `text`.
    fn newest(&self, channel: u8, text: &str) -> Option<usize> {
        self.lines.iter().rposition(|e| matches!(e, CaptionEvent::Final { channel: c, text: t, .. } if *c == channel && t == text))
    }

    pub fn push(&mut self, event: &CaptionEvent) {
        match event {
            CaptionEvent::Clear => *self = Self::default(),
            CaptionEvent::Probe { .. } => {}
            CaptionEvent::Status { .. } => self.status = Some(event.clone()),
            CaptionEvent::Retract { channel, text } => {
                if let Some(at) = self.newest(*channel, text) {
                    self.lines.remove(at);
                }
            }
            // An empty partial (an echo held back, a turn with no words yet) clears the channel's partial line.
            CaptionEvent::Partial { channel, text, .. } if text.trim().is_empty() => {
                self.lines.retain(|e| !matches!(e, CaptionEvent::Partial { channel: c, .. } if c == channel));
            }
            CaptionEvent::Partial { channel, .. } | CaptionEvent::Final { channel, .. } => {
                // A channel has one partial line, and its final turn replaces it.
                self.lines.retain(|e| !matches!(e, CaptionEvent::Partial { channel: c, .. } if c == channel));
                self.lines.push_back(event.clone());
                while self.lines.iter().filter(|e| matches!(e, CaptionEvent::Final { .. })).count() > REPLAY_LINES {
                    let Some(oldest) = self.lines.iter().position(|e| matches!(e, CaptionEvent::Final { .. })) else { break };
                    self.lines.remove(oldest);
                }
            }
        }
    }

    /// The events that rebuild this state in a fresh window: the status first, then the lines in order.
    pub fn replay(&self) -> Vec<CaptionEvent> {
        self.status.iter().chain(self.lines.iter()).cloned().collect()
    }
}

pub use madad_ear::turns::{FinalTurn, Heard, turn_times};

/// Rolling buffer of final turns (pure; unit-tested), each with the recording it was heard in: a voice note's last
/// turns may still arrive while the call that took over from it has its own captions.
#[derive(Default)]
pub struct CaptionBuffer {
    turns: Turns,
}

/// What the ears of a call do with a turn, the phone's too (`madad_ear::turns`): [`Turns::push_for`], [`Turns::push_heard`]
/// and the in-progress lines shown ([`Turns::gate`]).
impl Deref for CaptionBuffer {
    type Target = Turns;

    fn deref(&self) -> &Turns {
        &self.turns
    }
}

impl DerefMut for CaptionBuffer {
    fn deref_mut(&mut self) -> &mut Turns {
        &mut self.turns
    }
}

impl CaptionBuffer {
    /// A turn of no recording in particular.
    pub fn push(&mut self, turn: FinalTurn) {
        self.turns.push_for("", turn);
    }

    /// Plain-text transcript of the turns of the recording `recording` finalized in the last `window_ms`, oldest first ("Me: …" /
    /// "Client: …"). Of that one alone: it may be pasted to somebody, and another call's turns can still stand beside it.
    pub fn text_since(&self, recording: &str, now_ms: u64, window_ms: u64) -> String {
        let cutoff = now_ms.saturating_sub(window_ms);
        self.turns
            .iter()
            .filter(|(r, t)| *r == recording && t.wall_ms >= cutoff)
            .map(|(_, t)| t)
            .map(|t| format!("{}: {}", t.channel.speaker(), t.text))
            .collect::<Vec<_>>()
            .join("\n")
    }

    /// Segments for the `live` transcript upload, sorted by start time: every recording's.
    pub fn segments(&self) -> Vec<SegmentDto> {
        Self::segments_from(self.turns.iter().map(|(_, t)| t))
    }

    /// The segments of the recording `recording` alone, sorted by start time.
    pub fn segments_of(&self, recording: &str) -> Vec<SegmentDto> {
        Self::segments_from(self.turns.iter().filter(|(r, _)| *r == recording).map(|(_, t)| t))
    }

    /// The recording `recording`'s turns go (it was kept); another's stay.
    pub fn forget(&mut self, recording: &str) {
        self.turns.retain(|r| r != recording);
    }

    /// A new recording starts: only the turns of `recordings` stay (voice notes calls took over, still being kept, read
    /// theirs once they are), every other recording's go; with none, the buffer empties. The new recording's untimed
    /// turns are placed from its own start.
    pub fn keep_only(&mut self, recordings: &[String]) {
        self.turns.retain(|r| recordings.iter().any(|kept| kept == r));
        self.turns.begin();
    }

    fn segments_from<'a>(turns: impl Iterator<Item = &'a FinalTurn>) -> Vec<SegmentDto> {
        let mut out: Vec<SegmentDto> = turns
            .map(|t| SegmentDto {
                channel: (t.channel.index() + 1) as u8,
                speaker: t.channel.speaker().to_string(),
                start_ms: t.start_ms,
                end_ms: t.end_ms.max(t.start_ms),
                text: t.text.clone(),
                words: vec![],
                uncertain: false,
                check: None,
            })
            .collect();
        out.sort_by_key(|s| (s.start_ms, s.channel));
        out
    }

    pub fn clear(&mut self) {
        self.turns.retain(|_| false);
        self.turns.begin();
    }

    pub fn len(&self) -> usize {
        self.turns.iter().count()
    }

    pub fn is_empty(&self) -> bool {
        self.turns.iter().next().is_none()
    }
}
