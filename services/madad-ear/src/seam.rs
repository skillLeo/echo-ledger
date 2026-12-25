//! A turn the hand-over cuts stays one turn. An engine's stream lasts a quarter of an hour at most, so in a long call the
//! next stream takes over while someone may be speaking: the old one ends the turn where its sound ended (its last final:
//! the cut half) and the new one hears the rest. The caption windows show both as they come. Everything that keeps
//! finished turns hears one: the cut half waits here, and the new stream's first final on the channel is joined to it.
//! While it waits, the new stream's words come with the half's in front. A half that nothing follows is kept on its own
//! once no new words came for [`QUIET`], or when the new stream ends. It is always marked as cut ([`Part`]): a stream that
//! sent nothing for a while may only be slow, so nobody knows whether that was all of it.
//!
//! The old stream's finals that come after its sound moved are its words up to the switch: the last of them is the cut
//! half (one before it had ended before the switch, and is kept as it is).
//!
//! When the sound moves because the call goes on in another language, both sides stay apart ([`Seam::moved_apart`]): the
//! old stream ends its sentence as a turn of its own, and what the new one hears waits until the change is known
//! everywhere ([`Seam::settle`]), so no line stands before the one that was said first or in the wrong language.
//!
//! A final carries what the engine sent about each of its words and its own translation ([`Part`]): a turn joined from
//! two halves keeps both, in the order said.

use crate::heard::Part;
use crate::turns::{AsCaption, Caption};

/// How long a cut half waits for the rest of its turn after the last new words (and how long after a switch the next
/// run's words wait for the old run's last final), in ms.
pub const QUIET: u64 = 1_500;

/// The longest the next run's words wait at a seam that stays apart, should nobody release it, in ms.
pub const APART: u64 = 6_000;

/// A final turn's words on the recording's timeline (ms).
#[derive(Clone, Debug, PartialEq)]
pub struct Words {
    pub text: String,
    pub start_ms: u64,
    pub end_ms: u64,
    /// The lines it was heard as, word by word, in the order said (none when nobody asked for them).
    pub parts: Vec<Part>,
}

impl Words {
    /// These words and `rest`, the turn's words after them, as one turn.
    pub fn then(&self, rest: &Words) -> Words {
        let parts = self.parts.iter().chain(&rest.parts).cloned().collect();
        Words { text: join(&self.text, &rest.text), start_ms: self.start_ms.min(rest.start_ms), end_ms: self.end_ms.max(rest.end_ms), parts }
    }
}

/// Two parts of one turn's text, one space between them.
pub fn join(first: &str, rest: &str) -> String {
    match (first.trim(), rest.trim()) {
        ("", rest) => rest.to_string(),
        (first, "") => first.to_string(),
        (first, rest) => format!("{first} {rest}"),
    }
}

/// A provider's words as the seam sees them: an in-progress line, or a final turn.
#[derive(Clone, Debug, PartialEq)]
pub enum Said {
    Partial(String),
    Final(Words),
}

impl Said {
    /// The words of a caption (none for anything else).
    pub fn of(caption: &impl AsCaption) -> Option<Self> {
        Some(match caption.as_caption()? {
            Caption::Partial { text } => Self::Partial(text),
            Caption::Final { text, start_ms, end_ms } => Self::Final(Words { text, start_ms, end_ms, parts: vec![] }),
        })
    }

    /// The same with what the engine sent about its words (a final's; an in-progress line is only its text here).
    pub fn with(mut self, part: Option<&Part>) -> Self {
        if let (Self::Final(words), Some(part)) = (&mut self, part) {
            words.parts = vec![part.clone()];
        }
        self
    }

    pub fn text(&self) -> &str {
        match self {
            Self::Partial(text) => text,
            Self::Final(words) => &words.text,
        }
    }
}

/// Which run of a seam words came from.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Side {
    /// The run whose audio moved on.
    Old,
    /// The run that hears the channel now.
    New,
}

/// What happens to a caption at a seam. The windows always show it as it came.
#[derive(Clone, Debug, PartialEq)]
pub enum Treat {
    /// Kept as it came.
    Whole,
    /// Not kept yet: a cut half that waits for the rest of its turn, or words that wait for the old run's last final.
    ShownOnly,
    /// An in-progress line kept as `heard`: the cut half's words in front of it.
    Partial { heard: String },
    /// A final kept as `kept`: it and the other half of its turn as one turn. `shown_before` is that half's text, shown
    /// when it came.
    Joined { kept: Words, shown_before: String },
}

impl Treat {
    /// What is kept of `caption` (pure): itself, the in-progress line with the cut half in front, the joined turn, or
    /// nothing yet.
    pub fn kept(&self, caption: &impl AsCaption) -> Option<Said> {
        match self {
            Self::Whole => Said::of(caption),
            Self::ShownOnly => None,
            Self::Partial { heard } => Some(Said::Partial(heard.clone())),
            Self::Joined { kept, .. } => Some(Said::Final(kept.clone())),
        }
    }
}

/// One channel's seam between the run whose audio moved on and the run that took over (pure).
#[derive(Clone, Debug)]
pub struct Seam {
    old: u64,
    new: u64,
    /// When the audio moved.
    moved_at: u64,
    /// The old run's last final: the cut half, waiting for the rest of its turn.
    held: Option<Words>,
    /// The new run's first final, come before the old run's last one (which goes in front of it).
    early: Option<Words>,
    old_ended: bool,
    new_ended: bool,
    /// The new run's first final went (joined, or on its own), or the half went on its own: from here everything is
    /// kept as it comes.
    settled: bool,
    /// When the words that keep `held` or `early` waiting last came.
    last: u64,
    /// Another language from here on: nothing is joined, and the new run's finals wait here to be released.
    apart: Option<Vec<Words>>,
}

impl Seam {
    /// The seam of a channel whose audio moved from run `old` to run `new` at `at`.
    pub fn moved(old: u64, new: u64, at: u64) -> Self {
        Self { old, new, moved_at: at, held: None, early: None, old_ended: false, new_ended: false, settled: false, last: at, apart: None }
    }

    /// The same where the new run hears another language: both sides stay apart.
    pub fn moved_apart(old: u64, new: u64, at: u64) -> Self {
        Self { apart: Some(vec![]), ..Self::moved(old, new, at) }
    }

    pub fn is_apart(&self) -> bool {
        self.apart.is_some()
    }

    /// Which side of the seam run `serial` is (none: another run).
    pub fn side(&self, serial: u64) -> Option<Side> {
        match serial {
            s if s == self.old => Some(Side::Old),
            s if s == self.new => Some(Side::New),
            _ => None,
        }
    }

    /// The old run's last final may still come: it hasn't ended, and the switch was less than [`QUIET`] ago.
    fn waits_for_old(&self, now: u64) -> bool {
        !self.old_ended && now < self.moved_at + QUIET
    }

    /// Words from `side` at `now`: finals kept on their own first (each was shown when it came), and what happens to
    /// these.
    pub fn said(&mut self, side: Side, said: &Said, now: u64) -> (Vec<Words>, Treat) {
        if self.settled {
            return (vec![], Treat::Whole);
        }
        if let Some(waiting) = &mut self.apart {
            return match (side, said) {
                (Side::Old, _) => (vec![], Treat::Whole),
                _ if now >= self.moved_at + APART => (self.settle(), Treat::Whole),
                (Side::New, Said::Partial(_)) => (vec![], Treat::ShownOnly),
                (Side::New, Said::Final(words)) => {
                    waiting.push(words.clone());
                    (vec![], Treat::ShownOnly)
                }
            };
        }
        match (side, said) {
            // The windows no longer show the old run's in-progress words; nothing else waits on them.
            (Side::Old, Said::Partial(_)) => (vec![], Treat::Whole),
            (Side::Old, Said::Final(words)) => {
                if self.new_ended {
                    return (vec![], Treat::Whole);
                }
                if let Some(rest) = self.early.take() {
                    self.settled = true;
                    let kept = words.then(&rest);
                    return (vec![], Treat::Joined { kept, shown_before: rest.text });
                }
                // A final of the old run before this one had ended before the switch: a turn of its own.
                let before = self.held.replace(words.clone()).into_iter().collect();
                self.last = now;
                (before, Treat::ShownOnly)
            }
            (Side::New, Said::Partial(text)) => {
                if let Some(held) = &self.held {
                    self.last = now;
                    return (vec![], Treat::Partial { heard: join(&held.text, text) });
                }
                // Call Assistant's open turn waits for the old run's last words rather than lose them.
                if self.early.is_some() || self.waits_for_old(now) {
                    return (vec![], Treat::ShownOnly);
                }
                (vec![], Treat::Whole)
            }
            (Side::New, Said::Final(words)) => {
                if let Some(held) = self.held.take() {
                    self.settled = true;
                    return (vec![], Treat::Joined { kept: held.then(words), shown_before: held.text });
                }
                if let Some(early) = self.early.take() {
                    self.settled = true;
                    return (vec![early], Treat::Whole);
                }
                if self.waits_for_old(now) {
                    self.early = Some(words.clone());
                    self.last = now;
                    return (vec![], Treat::ShownOnly);
                }
                self.settled = true;
                (vec![], Treat::Whole)
            }
        }
    }

    /// `side`'s socket ended: what waited for it, kept on its own.
    pub fn ended(&mut self, side: Side) -> Vec<Words> {
        if self.is_apart() {
            match side {
                Side::Old => self.old_ended = true,
                Side::New => self.new_ended = true,
            }
            // Both are over (a stop in the middle of the change): nobody has to wait for the other any more.
            return if self.old_ended && self.new_ended { self.settle() } else { vec![] };
        }
        match side {
            Side::Old => {
                self.old_ended = true;
                // The new run's first final waited for a last final that never came.
                match self.early.take() {
                    Some(early) => {
                        self.settled = true;
                        vec![early]
                    }
                    None => vec![],
                }
            }
            Side::New => {
                self.new_ended = true;
                self.settle()
            }
        }
    }

    /// When what waits is kept on its own if no new words come (none: nothing waits).
    pub fn due(&self) -> Option<u64> {
        if let Some(waiting) = &self.apart {
            return (!waiting.is_empty()).then_some(self.moved_at + APART);
        }
        (self.held.is_some() || self.early.is_some()).then_some(self.last + QUIET)
    }

    /// At `now`: what waited past [`Self::due`], kept on its own.
    pub fn tick(&mut self, now: u64) -> Vec<Words> {
        match self.due() {
            Some(due) if now >= due => self.settle(),
            _ => vec![],
        }
    }

    /// Everything that waits, kept on its own (in the order said); from here everything is kept as it comes. The half may
    /// have a rest: it is cut.
    pub fn settle(&mut self) -> Vec<Words> {
        self.settled = true;
        let mut half = self.held.take();
        if let Some(part) = half.as_mut().and_then(|half| half.parts.last_mut()) {
            part.cut_off();
        }
        let apart = self.apart.as_mut().map(std::mem::take).unwrap_or_default();
        half.into_iter().chain(self.early.take()).chain(apart).collect()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn words(text: &str, start_ms: u64, end_ms: u64) -> Words {
        Words { text: text.into(), start_ms, end_ms, parts: vec![] }
    }

    fn fin(text: &str, start_ms: u64, end_ms: u64) -> Said {
        Said::Final(words(text, start_ms, end_ms))
    }

    fn part(text: &str) -> Said {
        Said::Partial(text.into())
    }

    fn ms(n: u64) -> u64 {
        n
    }

    #[test]
    fn a_cut_half_and_the_next_run_s_first_final_are_kept_as_one_turn_its_partials_carrying_the_half() {
        let t0 = 0;
        let mut seam = Seam::moved(0, 1, t0);
        // The old run's last final: shown, not kept yet.
        assert_eq!(seam.said(Side::Old, &fin("So what is", 61_000, 61_900), t0 + ms(300)), (vec![], Treat::ShownOnly));
        // The next run's in-progress words carry it in front.
        assert_eq!(seam.said(Side::New, &part("your notice"), t0 + ms(600)), (vec![], Treat::Partial { heard: "So what is your notice".into() }));
        assert_eq!(seam.said(Side::New, &part("your notice period"), t0 + ms(900)), (vec![], Treat::Partial { heard: "So what is your notice period".into() }));
        // Its first final: one turn from the half's start to its end.
        let (before, treat) = seam.said(Side::New, &fin("your notice period?", 62_100, 63_200), t0 + ms(1_400));
        assert!(before.is_empty());
        assert_eq!(treat, Treat::Joined { kept: words("So what is your notice period?", 61_000, 63_200), shown_before: "So what is".into() });
        // Then everything as it comes.
        assert_eq!(seam.said(Side::New, &part("And"), t0 + ms(2_000)).1, Treat::Whole);
        assert_eq!(seam.said(Side::New, &fin("And salary?", 64_000, 64_800), t0 + ms(2_500)).1, Treat::Whole);
        assert!(seam.due().is_none() && seam.ended(Side::New).is_empty(), "nothing waits");
    }

    #[test]
    fn a_cut_half_nothing_follows_is_kept_once_after_a_quiet_moment_or_when_the_next_run_ends() {
        let t0 = 0;
        let mut seam = Seam::moved(0, 1, t0);
        seam.said(Side::Old, &fin("Thanks, that's all", 61_000, 62_000), t0 + ms(200));
        assert!(seam.ended(Side::Old).is_empty(), "the old run's end keeps it waiting");
        assert_eq!(seam.due(), Some(t0 + ms(200) + QUIET));
        assert!(seam.tick(t0 + ms(1_000)).is_empty(), "not yet");
        assert_eq!(seam.tick(t0 + ms(200) + QUIET), [words("Thanks, that's all", 61_000, 62_000)]);
        assert!(seam.tick(t0 + ms(5_000)).is_empty() && seam.ended(Side::New).is_empty(), "once");
        // The next run's words after that are a turn of their own.
        assert_eq!(seam.said(Side::New, &fin("Bye", 64_000, 64_300), t0 + ms(3_000)).1, Treat::Whole);

        // New words keep it waiting; the next run's end (a stop) keeps it.
        let mut seam = Seam::moved(0, 1, t0);
        seam.said(Side::Old, &fin("I think", 61_000, 61_500), t0 + ms(200));
        seam.said(Side::New, &part("we"), t0 + ms(1_500));
        assert!(seam.tick(t0 + ms(200) + QUIET).is_empty(), "words came since");
        assert_eq!(seam.ended(Side::New), [words("I think", 61_000, 61_500)]);
        assert!(seam.ended(Side::New).is_empty() && seam.tick(t0 + ms(9_000)).is_empty(), "once");
        // An old run's final after the next run ended is kept as it comes.
        assert_eq!(seam.said(Side::Old, &fin("late", 61_600, 61_800), t0 + ms(3_100)).1, Treat::Whole);
    }

    #[test]
    fn only_the_old_run_s_last_final_waits_and_a_next_run_s_final_before_it_goes_behind_it() {
        let t0 = 0;
        // A turn that had ended before the switch, then the cut one: the first is kept as it is.
        let mut seam = Seam::moved(0, 1, t0);
        assert_eq!(seam.said(Side::Old, &fin("Hello.", 60_000, 60_400), t0 + ms(100)), (vec![], Treat::ShownOnly));
        assert_eq!(seam.said(Side::Old, &fin("How are", 60_900, 61_300), t0 + ms(400)), (vec![words("Hello.", 60_000, 60_400)], Treat::ShownOnly));
        assert_eq!(seam.said(Side::New, &fin("you?", 61_400, 61_700), t0 + ms(900)).1, Treat::Joined { kept: words("How are you?", 60_900, 61_700), shown_before: "How are".into() });

        // The next run's first final came before the old run's last: that one goes in front of it.
        let mut seam = Seam::moved(0, 1, t0);
        assert_eq!(seam.said(Side::New, &part("you"), t0 + ms(200)).1, Treat::ShownOnly, "Call Assistant's open turn waits for the old run's last words");
        assert_eq!(seam.said(Side::New, &fin("you?", 61_400, 61_700), t0 + ms(500)).1, Treat::ShownOnly);
        assert_eq!(seam.said(Side::New, &part("Fine"), t0 + ms(600)).1, Treat::ShownOnly);
        assert_eq!(seam.said(Side::Old, &fin("How are", 60_900, 61_300), t0 + ms(700)).1, Treat::Joined { kept: words("How are you?", 60_900, 61_700), shown_before: "you?".into() });
        assert_eq!(seam.said(Side::New, &part("Fine"), t0 + ms(800)).1, Treat::Whole);

        // ...unless the old run ends without one: it is kept on its own.
        let mut seam = Seam::moved(0, 1, t0);
        seam.said(Side::New, &fin("you?", 61_400, 61_700), t0 + ms(500));
        assert_eq!(seam.ended(Side::Old), [words("you?", 61_400, 61_700)]);

        // The old run had nothing open: once it ended, or a quiet moment after the switch, the next run's words go as
        // they come.
        let mut seam = Seam::moved(0, 1, t0);
        seam.ended(Side::Old);
        assert_eq!(seam.said(Side::New, &part("Next"), t0 + ms(100)).1, Treat::Whole);
        assert_eq!(seam.said(Side::New, &fin("Next question.", 62_000, 62_900), t0 + ms(900)).1, Treat::Whole);
        let mut seam = Seam::moved(0, 1, t0);
        assert_eq!(seam.said(Side::New, &part("Next"), t0 + QUIET).1, Treat::Whole);
        // Another run's words are no side of it.
        assert_eq!((seam.side(0), seam.side(1), seam.side(2)), (Some(Side::Old), Some(Side::New), None));
    }

    #[test]
    fn two_halves_join_with_one_space_and_what_is_kept_of_a_caption_follows_its_treatment() {
        assert_eq!(join("So what is ", " your notice?"), "So what is your notice?");
        assert_eq!((join("", "rest"), join("first", "  ")), ("rest".to_string(), "first".to_string()));
        let final_caption = Caption::Final { text: "your notice?".into(), start_ms: 62_100, end_ms: 63_200 };
        let partial_caption = Caption::Partial { text: "your".into() };
        assert_eq!(Treat::Whole.kept(&final_caption), Some(fin("your notice?", 62_100, 63_200)));
        assert_eq!(Treat::ShownOnly.kept(&final_caption), None);
        assert_eq!(Treat::Partial { heard: "So what is your".into() }.kept(&partial_caption), Some(part("So what is your")));
        let kept = words("So what is your notice?", 61_000, 63_200);
        assert_eq!(Treat::Joined { kept: kept.clone(), shown_before: "So what is".into() }.kept(&final_caption), Some(Said::Final(kept)));
    }

    #[test]
    fn at_a_change_of_language_nothing_is_joined_and_the_new_words_wait_for_their_release_in_the_order_said() {
        let t0 = 0;
        let mut seam = Seam::moved_apart(0, 1, t0);
        // The new run is faster than the old one's last sentence: shown, and it waits.
        assert_eq!(seam.said(Side::New, &part("مرحبا"), t0 + ms(200)), (vec![], Treat::ShownOnly));
        assert_eq!(seam.said(Side::New, &fin("مرحبا.", 62_000, 62_400), t0 + ms(500)), (vec![], Treat::ShownOnly));
        // The old run ends its sentence: a turn of its own at once, whole, and so is a second one.
        assert_eq!(seam.said(Side::Old, &fin("We can start.", 60_000, 61_200), t0 + ms(600)), (vec![], Treat::Whole));
        assert_eq!(seam.said(Side::Old, &fin("On Monday.", 61_300, 61_900), t0 + ms(700)), (vec![], Treat::Whole));
        assert!(seam.ended(Side::Old).is_empty(), "the change is not known everywhere yet");
        assert_eq!(seam.said(Side::New, &fin("كيف حالك؟", 62_600, 63_100), t0 + ms(900)).1, Treat::ShownOnly);
        assert_eq!(seam.settle(), [words("مرحبا.", 62_000, 62_400), words("كيف حالك؟", 62_600, 63_100)], "both, in the order said");
        assert_eq!(seam.said(Side::New, &part("نعم"), t0 + ms(1_500)), (vec![], Treat::Whole));
        assert!(seam.settle().is_empty() && seam.due().is_none(), "each once");

        // Nobody releases it: the words go by themselves, with the timer or with the next word.
        let mut seam = Seam::moved_apart(0, 1, t0);
        assert_eq!(seam.due(), None, "nothing waits");
        seam.said(Side::New, &fin("مرحبا.", 62_000, 62_400), t0 + ms(500));
        assert_eq!(seam.due(), Some(t0 + APART));
        assert!(seam.tick(t0 + APART - ms(1)).is_empty());
        assert_eq!(seam.said(Side::New, &part("كيف"), t0 + APART), (vec![words("مرحبا.", 62_000, 62_400)], Treat::Whole));

        // A stop in the middle of the change: both runs end, the new one first, and nothing is lost or out of order.
        let mut seam = Seam::moved_apart(0, 1, t0);
        seam.said(Side::New, &fin("مرحبا.", 62_000, 62_400), t0 + ms(500));
        assert!(seam.ended(Side::New).is_empty(), "the old run's last sentence may still come");
        assert_eq!(seam.said(Side::Old, &fin("We can start.", 60_000, 61_200), t0 + ms(600)).1, Treat::Whole);
        assert_eq!(seam.ended(Side::Old), [words("مرحبا.", 62_000, 62_400)]);
    }
}
