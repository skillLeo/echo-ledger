//! The words of a call that is read only, as far as the app needs them itself: to tell which line is the echo of one the other
//! side said (`stt::echo`). It holds the last half minute, for that alone; the lines the person reads are the window's, from
//! `stt::heard`. Nothing of it is written down, copied or sent, and it is empty once the call is over.

use crate::audio::types::Channel;
use crate::stt::captions::{CaptionBuffer, CaptionEvent, FinalTurn, Heard};
use crate::stt::echo::{PartialShow, heard_span};
use crate::stt::heard::Became;
use crate::stt::seam::{Said, Words as Turn};

/// How loud each side was between two moments (Unix time in ms).
pub type Levels<'a> = &'a dyn Fn(u64, u64) -> [Option<f32>; 2];

#[derive(Default)]
pub struct Words {
    /// The start the words are of; none between two calls.
    run: Option<u64>,
    said: CaptionBuffer,
}

impl Words {
    /// The words of start `run` come from here on. Nothing of a call before it is left; after a pause its own stay.
    pub fn begin(&mut self, run: u64) {
        if self.run != Some(run) {
            *self = Self { run: Some(run), said: CaptionBuffer::default() };
        }
    }

    /// All of them go. The start they were of.
    pub fn forget(&mut self) -> Option<u64> {
        std::mem::take(self).run
    }

    /// A caption of start `run`, and what is kept of it (`stt::seam`). One of a start that is over is nobody's.
    pub fn caption(&mut self, run: u64, channel: Channel, caption: &CaptionEvent, kept: Option<&Said>, now_ms: u64, levels: Levels) -> Became {
        if self.run != Some(run) {
            return Became::default();
        }
        match caption {
            CaptionEvent::Partial { text, .. } => Became { heard: Heard::Kept, partial: Some(self.said.gate.partial(channel, text)) },
            CaptionEvent::Final { text, .. } => {
                let heard = match kept {
                    Some(Said::Final(turn)) => self.keep(channel, turn, now_ms, levels),
                    _ => Heard::Kept,
                };
                let partial = if matches!(heard, Heard::Echo { .. }) {
                    self.said.gate.echo(channel, text)
                } else {
                    self.said.gate.kept(channel);
                    PartialShow::Nothing
                };
                Became { heard, partial: Some(partial) }
            }
            _ => Became::default(),
        }
    }

    /// The half of a turn that a change of the stream cut and nothing followed.
    pub fn half(&mut self, run: u64, channel: Channel, turn: &Turn, now_ms: u64, levels: Levels) -> Heard {
        if self.run == Some(run) { self.keep(channel, turn, now_ms, levels) } else { Heard::Kept }
    }

    fn keep(&mut self, channel: Channel, turn: &Turn, now_ms: u64, levels: Levels) -> Heard {
        self.said.forget_before(now_ms.saturating_sub(CaptionBuffer::ECHO_MS));
        let turn = FinalTurn { wall_ms: now_ms, channel, text: turn.text.clone(), start_ms: turn.start_ms, end_ms: turn.end_ms };
        self.said.push_heard("", turn, |line| {
            let (from, to) = heard_span(line);
            levels(from, to)
        })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const NOW: u64 = 1_000_000;
    /// The computer's sound was the louder one.
    const THEIRS: fn(u64, u64) -> [Option<f32>; 2] = |_, _| [Some(0.02), Some(0.09)];

    fn turn(text: &str, start_ms: u64, end_ms: u64) -> Turn {
        Turn { text: text.into(), start_ms, end_ms, parts: vec![] }
    }

    fn said(words: &mut Words, run: u64, channel: Channel, text: &str, at_ms: u64) -> Became {
        let caption = CaptionEvent::Final { speaker: String::new(), channel: channel.index() as u8 + 1, text: text.into(), start_ms: at_ms, end_ms: at_ms + 2_000 };
        words.caption(run, channel, &caption, Said::of(&caption).as_ref(), NOW + at_ms, &THEIRS)
    }

    fn so_far(words: &mut Words, channel: Channel, text: &str) -> Option<PartialShow> {
        let caption = CaptionEvent::Partial { speaker: String::new(), channel: channel.index() as u8 + 1, text: text.into() };
        words.caption(1, channel, &caption, Said::of(&caption).as_ref(), NOW, &THEIRS).partial
    }

    #[test]
    fn what_the_microphone_hears_again_from_the_speaker_is_an_echo() {
        let mut words = Words::default();
        words.begin(1);
        assert_eq!(said(&mut words, 1, Channel::System, "We can start on Monday morning", 0).heard, Heard::Kept);
        assert!(matches!(said(&mut words, 1, Channel::Mic, "We can start on Monday morning", 200).heard, Heard::Echo { .. }));
        assert_eq!(said(&mut words, 1, Channel::Mic, "Monday is too early for me, sorry", 3_000).heard, Heard::Kept, "their own words stay");
        // The other way round: the echo came first, and goes.
        assert_eq!(said(&mut words, 1, Channel::Mic, "Then let us say Wednesday at ten", 9_000).heard, Heard::Kept);
        assert!(matches!(said(&mut words, 1, Channel::System, "Then let us say Wednesday at ten", 9_100).heard, Heard::Replaced { .. }));
        assert!(matches!(words.half(1, Channel::Mic, &turn("Then let us say Wednesday at ten", 9_100, 11_100), NOW + 9_300, &THEIRS), Heard::Echo { .. }), "a cut half too");
    }

    #[test]
    fn the_words_so_far_are_held_back_as_an_echo_too() {
        let mut words = Words::default();
        words.begin(1);
        assert_eq!(so_far(&mut words, Channel::System, "We can start on Monday"), Some(PartialShow::Show("We can start on Monday".into())));
        assert_eq!(so_far(&mut words, Channel::Mic, "We can start on Monday"), Some(PartialShow::Nothing));
        assert_eq!(so_far(&mut words, Channel::Mic, "No, that is too early for us"), Some(PartialShow::Show("No, that is too early for us".into())));
    }

    #[test]
    fn it_holds_the_last_half_minute_and_nothing_once_the_call_is_over() {
        let mut words = Words::default();
        words.begin(7);
        for second in 0..600 {
            said(&mut words, 7, Channel::System, &format!("Sentence number {second} of a long call"), second * 1_000);
        }
        assert!(words.said.segments().len() <= 31, "{}", words.said.segments().len());
        words.begin(7);
        assert!(!words.said.segments().is_empty(), "the same call goes on after a pause");
        assert_eq!(words.forget(), Some(7));
        assert!(words.said.segments().is_empty());
        assert_eq!(words.forget(), None);
        // Words that come after the end, or of the call before, are kept by nobody.
        said(&mut words, 7, Channel::System, "One more thing before we go", 700_000);
        words.begin(8);
        said(&mut words, 7, Channel::System, "One more thing before we go", 700_000);
        assert_eq!(words.half(7, Channel::System, &turn("One more thing", 0, 900), NOW, &THEIRS), Heard::Kept);
        assert!(words.said.segments().is_empty());
    }
}
