//! Cross-channel echoes (pure; unit-tested). On a call through the computer's speakers the microphone hears the other
//! person too, so the same sentence can come back twice: once as "Client" (system audio, where it was said) and once
//! as "Me" (the microphone re-hearing the speakers). The other way round happens as well, when the other person's
//! speaker plays your voice back into their call.
//!
//! Two lines are one sentence heard twice only when all of these hold, else both are kept:
//! - they are on different channels and heard at the same moment ([`same_moment`]: with engine times their spans
//!   overlap, as the server's own check has it; without, they arrived within [`ECHO_ARRIVAL_MS`]), and with engine
//!   times the line dropped starts within [`ECHO_START_MS`] of the line kept and before the line kept ends. When each channel's level over both
//!   lines is known, it may instead be the end of the line kept ([`at_the_end`]): the microphone can catch only the end
//!   of a long sentence, which started well before it. A phrase from the middle of a line is never dropped: your own
//!   read-back of it looks the same;
//! - each channel's level over each line points to the same side ([`kept_side`]): when each line was louder on its own
//!   side, two people spoke;
//! - the line kept covers the line dropped ([`coverage`]): an unbroken run of its words, with at most a fifth of the
//!   dropped line's words besides. A line that also holds your own reply, or that matches only scattered words, is kept.

use crate::audio::types::Channel;
use crate::stt::captions::FinalTurn;

/// With engine times, the line dropped must start at most this far from when its words were said in the line kept.
pub const ECHO_START_MS: u64 = 1_500;
/// Lines without engine times must have arrived this close: each channel's engine ends a turn on its own pause, so
/// one sentence's two commits can be further apart than its two starts.
pub const ECHO_ARRIVAL_MS: u64 = 2_500;
/// Slack on the spans' overlap, the server's (`TranscriptNormalizer::dedupeBleed`).
pub const SPAN_SLACK_MS: u64 = 500;
/// How much of the dropped line the kept one must cover (0-1): at most a fifth of its words besides.
pub const MIN_COVER: f32 = 0.8;
/// Lines with fewer words ("yes", "thank you") are said by both people too often to be judged: they are always kept.
pub const MIN_ECHO_WORDS: usize = 3;
/// Nor are lines shorter than this many characters.
pub const MIN_ECHO_CHARS: usize = 8;
/// The microphone is taken for where the sentence was said only when it was this many times louder than system audio
/// over the same moment: an echo of the speakers in the microphone is the usual case, and a sensitive microphone can
/// make it about as loud as the sound itself.
pub const MIC_LOUDER_BY: f32 = 2.0;
/// Words compared at most per line (the comparison grows with the product of the lengths). A line to drop with more
/// is never judged: it is kept.
pub const MAX_WORDS: usize = 80;

/// Alignment scores: a word heard on both, one heard differently (it adds nothing), one missed on either side.
const SAME: i32 = 2;
const DIFFERENT: i32 = 0;
const MISSED: i32 = -2;

/// Lowercase letters and digits, one space between words: what two transcriptions of one sentence share.
pub fn normalise(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    for word in text.split(|c: char| !c.is_alphanumeric()).filter(|w| !w.is_empty()) {
        if !out.is_empty() {
            out.push(' ');
        }
        out.extend(word.chars().flat_map(char::to_lowercase));
    }
    out
}

/// One word written the same, or (four letters or more) one letter apart: an engine's spelling on the quieter side.
fn same_word(a: &str, b: &str) -> bool {
    if a == b {
        return true;
    }
    let (a, b): (Vec<char>, Vec<char>) = (a.chars().collect(), b.chars().collect());
    a.len().min(b.len()) >= 4 && a.len().abs_diff(b.len()) <= 1 && edit_distance(&a, &b) <= 1
}

/// Levenshtein distance over characters.
fn edit_distance(a: &[char], b: &[char]) -> usize {
    let mut row: Vec<usize> = (0..=b.len()).collect();
    for (i, ca) in a.iter().enumerate() {
        let mut diagonal = row[0];
        row[0] = i + 1;
        for (j, cb) in b.iter().enumerate() {
            let above = row[j + 1];
            row[j + 1] = (above + 1).min(row[j] + 1).min(diagonal + usize::from(ca != cb));
            diagonal = above;
        }
    }
    row[b.len()]
}

/// The best score of an unbroken run of words shared by `a` and `b` (local alignment), and where in `b` each run with
/// that score starts and ends (first and last word): every word heard on both adds, a word heard differently or missed
/// on one side takes away, and a run that falls to nothing starts again. Scattered words never add up: each gap between
/// them costs as much as a word gives.
fn best_run(a: &[&str], b: &[&str]) -> (i32, Vec<(usize, usize)>) {
    let mut best = (0, Vec::new());
    let mut row = vec![0_i32; b.len() + 1];
    // Where in `b` the run ending at each cell started.
    let mut from = vec![0_usize; b.len() + 1];
    for wa in a {
        let (mut diagonal, mut diagonal_from) = (0, 0);
        for (j, wb) in b.iter().enumerate() {
            let (above, above_from) = (row[j + 1], from[j + 1]);
            let step = if same_word(wa, wb) { SAME } else { DIFFERENT };
            let mut cell = (0, j);
            for candidate in [(diagonal + step, if diagonal == 0 { j } else { diagonal_from }), (above + MISSED, above_from), (row[j] + MISSED, from[j])] {
                if candidate.0 > cell.0 {
                    cell = candidate;
                }
            }
            (row[j + 1], from[j + 1]) = cell;
            if cell.0 > best.0 {
                best = (cell.0, vec![(cell.1, j)]);
            } else if cell.0 == best.0 && cell.0 > 0 && !best.1.iter().any(|&(start, _)| start == cell.1) {
                best.1.push((cell.1, j));
            }
            (diagonal, diagonal_from) = (above, above_from);
        }
    }
    best
}

/// Words of a line as [`normalise`] gives them.
fn words(text: &str) -> Vec<String> {
    normalise(text).split(' ').filter(|w| !w.is_empty()).map(str::to_string).collect()
}

/// How much of `dropped` the line `kept` covers (0-1): the best unbroken run of shared words over what all of
/// `dropped`'s words would give. 1 when `dropped` is `kept` or a part of it; less for each word of `dropped` not in that
/// run, heard differently or missed. 0 for a line too short to judge ([`MIN_ECHO_WORDS`], [`MIN_ECHO_CHARS`]) or too
/// long ([`MAX_WORDS`]: its words past the cap could be your own reply).
pub fn coverage(dropped: &str, kept: &str) -> f32 {
    matched(dropped, kept).0
}

/// [`coverage`], the words of `kept` (counted from 0: first, last) where each best run it shares with `dropped` lies,
/// and how many words `kept` has.
pub fn matched(dropped: &str, kept: &str) -> (f32, Vec<(usize, usize)>, usize) {
    let (d, mut k) = (words(dropped), words(kept));
    let total = k.len();
    if d.len() < MIN_ECHO_WORDS || d.len() > MAX_WORDS || d.join(" ").chars().count() < MIN_ECHO_CHARS {
        return (0.0, Vec::new(), total);
    }
    k.truncate(MAX_WORDS);
    let (d, k): (Vec<&str>, Vec<&str>) = (d.iter().map(String::as_str).collect(), k.iter().map(String::as_str).collect());
    let (score, runs) = best_run(&d, &k);
    (score as f32 / (SAME as f32 * d.len() as f32), runs, total)
}

/// When (ms, the recording's time) the word `at` of `total` was said in `turn`, its words spread evenly over its span:
/// the engine gives a line's times, not its words'.
pub fn said_at(turn: &FinalTurn, at: usize, total: usize) -> u64 {
    if total == 0 {
        return turn.start_ms;
    }
    turn.start_ms + (turn.end_ms.saturating_sub(turn.start_ms) as u128 * at as u128 / total as u128) as u64
}

/// Whether a line has engine times (a length); ElevenLabs' commits carry none and are placed where they arrived.
pub fn timed(turn: &FinalTurn) -> bool {
    turn.end_ms > turn.start_ms
}

/// Whether two lines were heard at the same moment: with engine times on both, their spans overlap (with the server's
/// [`SPAN_SLACK_MS`]); otherwise they arrived at most [`ECHO_ARRIVAL_MS`] apart. Where their words meet is
/// [`echo_of`]'s to judge.
pub fn same_moment(a: &FinalTurn, b: &FinalTurn) -> bool {
    if timed(a) && timed(b) {
        return a.start_ms <= b.end_ms + SPAN_SLACK_MS && b.start_ms <= a.end_ms + SPAN_SLACK_MS;
    }
    a.wall_ms.abs_diff(b.wall_ms) <= ECHO_ARRIVAL_MS
}

/// The channel a sound was made on, from each channel's level over it (index [`Channel::index`]; RMS 0-1, none when
/// not known): the microphone when it was [`MIC_LOUDER_BY`] times louder than system audio, else system audio.
pub fn said_on(levels: [Option<f32>; 2]) -> Channel {
    match levels {
        [Some(mic), Some(system)] if mic > 0.0 && mic >= system * MIC_LOUDER_BY => Channel::Mic,
        [Some(mic), None] if mic > 0.0 => Channel::Mic,
        _ => Channel::System,
    }
}

/// The side to keep of two lines heard on both channels, from the levels over each (pure): the side both point to.
/// None when they point to their own sides (each was louder where it was heard: two people spoke) or to each other's.
pub fn kept_side(first: [Option<f32>; 2], second: [Option<f32>; 2]) -> Option<Channel> {
    let side = said_on(first);
    (side == said_on(second)).then_some(side)
}

/// The span (wall-clock ms) whose levels say where a line was said: its length (3 s when the engine gave none, at most
/// 15 s) and a moment for the engine's delay, up to when it arrived.
pub fn heard_span(turn: &FinalTurn) -> (u64, u64) {
    let length = turn.end_ms.saturating_sub(turn.start_ms);
    let length = if length == 0 { 3_000 } else { length.min(15_000) };
    (turn.wall_ms.saturating_sub(length + 1_500), turn.wall_ms)
}

/// Which of two lines on different channels goes as the echo of the other (pure): none unless they were heard at the
/// same moment, the levels over each (`levels`) point to one side, the line kept covers the line dropped, and (with
/// engine times) the line dropped starts before the line kept ends and within [`ECHO_START_MS`] of its start. Only when every level over both
/// lines is known may it instead be the end of the line kept ([`at_the_end`]): without levels, or from the middle of
/// a line, your own read-back of a phrase looks the same, and is kept.
pub fn echo_of<'a>(a: &'a FinalTurn, b: &'a FinalTurn, levels: impl Fn(&FinalTurn) -> [Option<f32>; 2]) -> Option<(&'a FinalTurn, f32)> {
    if a.channel == b.channel || !same_moment(a, b) {
        return None;
    }
    let (over_a, over_b) = (levels(a), levels(b));
    let side = kept_side(over_a, over_b)?;
    let (kept, dropped) = if a.channel == side { (a, b) } else { (b, a) };
    let (cover, runs, total) = matched(&dropped.text, &kept.text);
    let known = over_a.iter().chain(over_b.iter()).all(Option::is_some);
    let together = if !(timed(a) && timed(b)) {
        true
    } else if dropped.start_ms >= kept.end_ms {
        // An echo starts before the line it echoes ends; a confirmation ("five thousand dollars") starts after.
        false
    } else if known {
        runs.iter().any(|&(at, last)| at == 0 && dropped.start_ms.abs_diff(kept.start_ms) <= ECHO_START_MS || at_the_end(dropped, kept, at, last, total))
    } else {
        dropped.start_ms.abs_diff(kept.start_ms) <= ECHO_START_MS
    };
    (cover >= MIN_COVER && together).then_some((dropped, cover))
}

/// Whether `dropped` is the end of `kept`, heard with it: the run they share (words `at` to `last` of `kept`'s `total`)
/// takes `kept`'s last word (or the one before), `dropped` starts within [`ECHO_START_MS`] of when the run was said
/// ([`said_at`]) and ends within that of `kept`'s end. A phrase from the middle of a line is never dropped this way:
/// your own read-back of it, said just after, looks the same in time and can be as quiet as the speakers.
pub fn at_the_end(dropped: &FinalTurn, kept: &FinalTurn, at: usize, last: usize, total: usize) -> bool {
    last + 2 >= total
        && dropped.start_ms.abs_diff(said_at(kept, at, total)) <= ECHO_START_MS
        && dropped.end_ms.abs_diff(kept.end_ms) <= ECHO_START_MS
}

/// The in-progress lines shown now, per channel (index [`Channel::index`]): the microphone's is held back while it is
/// the echo of system audio's, and an echo only ever clears a line of its own words, never your own.
#[derive(Clone, Debug, Default)]
pub struct PartialGate {
    /// The newest in-progress words heard per channel.
    heard: [String; 2],
    /// What the caption windows show per channel.
    shown: [String; 2],
}

/// What the windows are sent for an in-progress line or an echo held back.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum PartialShow {
    /// The words, as heard.
    Show(String),
    /// The channel's line is cleared (what it showed was this echo's beginning).
    Clear,
    /// Nothing changes.
    Nothing,
}

impl PartialGate {
    /// An in-progress line of `channel`: the microphone's that system audio's current line covers is held back.
    pub fn partial(&mut self, channel: Channel, text: &str) -> PartialShow {
        let i = channel.index();
        self.heard[i] = text.to_string();
        let echo = channel == Channel::Mic && coverage(text, &self.heard[Channel::System.index()]) >= MIN_COVER;
        if !echo {
            self.shown[i] = text.to_string();
            return PartialShow::Show(text.to_string());
        }
        self.hold_back(channel, text)
    }

    /// A final line of `channel` was kept: it replaces the channel's in-progress line.
    pub fn kept(&mut self, channel: Channel) {
        self.heard[channel.index()].clear();
        self.shown[channel.index()].clear();
    }

    /// A final line of `channel` went as an echo: its in-progress line is cleared only when it showed this echo's words.
    pub fn echo(&mut self, channel: Channel, text: &str) -> PartialShow {
        self.heard[channel.index()].clear();
        self.hold_back(channel, text)
    }

    /// What is shown of `channel` goes only when it is the start of `text` (the echo's own words, shown before they
    /// matched); your own words shown there stay.
    fn hold_back(&mut self, channel: Channel, text: &str) -> PartialShow {
        let shown = &mut self.shown[channel.index()];
        let (start, words) = (normalise(shown), normalise(text));
        if shown.trim().is_empty() || !words.starts_with(&start) {
            return PartialShow::Nothing;
        }
        shown.clear();
        PartialShow::Clear
    }

    pub fn clear(&mut self) {
        *self = Self::default();
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn turn(channel: Channel, text: &str, start_ms: u64, end_ms: u64, wall_ms: u64) -> FinalTurn {
        FinalTurn { wall_ms, channel, text: text.into(), start_ms, end_ms }
    }

    const LOUD_SYSTEM: [Option<f32>; 2] = [Some(0.02), Some(0.09)];
    const LOUD_MIC: [Option<f32>; 2] = [Some(0.15), Some(0.01)];
    const NO_LEVELS: [Option<f32>; 2] = [None, None];

    #[test]
    fn one_sentence_written_two_ways_is_covered() {
        assert_eq!(normalise("  Okay, I'll send the INVOICE tomorrow!  "), "okay i ll send the invoice tomorrow");
        assert_eq!(coverage("okay I'll send the invoice tomorrow", "Okay, I'll send the invoice tomorrow."), 1.0);
        // An engine hears a word differently on the quieter side, or misses one.
        assert!(coverage("I will send you the invoice tomorrow morning", "I'll send you the invoice tomorrow morning.") >= MIN_COVER);
        assert!(coverage("can you send the report before Friday", "Can you send me the report before Friday?") >= MIN_COVER);
        assert!(coverage("can you send me the reports before Friday", "Can you send me the report before Friday?") >= MIN_COVER);
        // The microphone caught only part of the sentence.
        assert_eq!(coverage("send me the report before Friday", "Can you send me the report before Friday please?"), 1.0);
        // Urdu, right to left: the same.
        assert_eq!(coverage("میں کل آپ کو رپورٹ بھیج دوں گا", "میں کل آپ کو رپورٹ بھیج دوں گا۔"), 1.0);
    }

    #[test]
    fn a_line_with_more_than_a_fifth_of_other_words_is_not_covered() {
        // The echo and your own reply in one line.
        let both = "can you send me the report before Friday yes sure I'll do it";
        assert!(coverage(both, "Can you send me the report before Friday?") < MIN_COVER, "{}", coverage(both, "Can you send me the report before Friday?"));
        // The other way round, the kept line may be longer: the dropped one is all in it.
        assert_eq!(coverage("Can you send me the report before Friday?", both), 1.0);
        // One extra word in ten is still the echo.
        assert!(coverage("so can you send me the report before Friday", "Can you send me the report before Friday?") >= MIN_COVER);
    }

    #[test]
    fn a_long_echo_with_your_reply_after_it_is_never_covered() {
        // 85 words of the other person's sentence, then your answer: the words past the cap still count.
        let echo: Vec<String> = (0..85).map(|i| format!("word{i}")).collect();
        let said = echo.join(" ");
        let line = format!("{said} yes sure I will do it");
        assert_eq!(coverage(&line, &said), 0.0, "over {MAX_WORDS} words: not judged, kept");
        assert_eq!(coverage(&said, &said), 0.0, "a line over the cap is never dropped");
        let short: Vec<String> = (0..MAX_WORDS).map(|i| format!("word{i}")).collect();
        assert_eq!(coverage(&short.join(" "), &said), 1.0, "at the cap: judged as before");
    }

    #[test]
    fn scattered_words_never_add_up() {
        let long = "well I think we will need to do a lot more work on that";
        assert!(coverage("yes I will do that", long) < 0.5, "{}", coverage("yes I will do that", long));
        assert!(coverage("I need more work", long) < MIN_COVER);
        assert!(coverage("Sure, I'll have it ready by Thursday.", "Can you send me the report before Friday?") < 0.3);
        // Too short to judge: both people say it.
        assert_eq!(coverage("Yes.", "yes"), 0.0);
        assert_eq!(coverage("thank you", "Thank you."), 0.0);
        assert_eq!(coverage("a b c d", "a b c d"), 0.0, "fewer than 8 letters");
    }

    #[test]
    fn heard_at_the_same_moment_means_overlapping_spans() {
        let said = turn(Channel::System, "x", 10_000, 12_500, 50_000);
        assert!(same_moment(&said, &turn(Channel::Mic, "x", 10_080, 12_600, 50_300)));
        assert!(same_moment(&said, &turn(Channel::Mic, "x", 11_600, 13_000, 50_300)), "where the words meet is echo_of's");
        assert!(same_moment(&said, &turn(Channel::Mic, "x", 13_000, 15_500, 50_200)), "within the slack");
        assert!(!same_moment(&said, &turn(Channel::Mic, "x", 13_100, 15_500, 50_200)), "said back after it: arrival does not count");
        // Without engine times on either, when they arrived.
        let untimed = turn(Channel::System, "x", 30_000, 30_000, 50_000);
        assert!(same_moment(&untimed, &turn(Channel::Mic, "x", 30_500, 30_500, 52_500)), "arrived 2.5 s apart");
        assert!(!same_moment(&untimed, &turn(Channel::Mic, "x", 30_100, 30_100, 52_600)));
        assert!(same_moment(&untimed, &turn(Channel::Mic, "x", 10_000, 12_000, 49_000)), "one untimed: arrival");
    }

    #[test]
    fn the_side_kept_is_the_one_both_lines_were_louder_on() {
        assert_eq!(said_on([Some(0.02), Some(0.08)]), Channel::System);
        assert_eq!(said_on([Some(0.09), Some(0.08)]), Channel::System, "about as loud: the usual echo");
        assert_eq!(said_on([Some(0.12), Some(0.01)]), Channel::Mic);
        assert_eq!(said_on([Some(0.12), None]), Channel::Mic);
        assert_eq!(said_on([None, None]), Channel::System);
        assert_eq!(said_on([Some(0.0), Some(0.0)]), Channel::System);
        assert_eq!(kept_side(LOUD_SYSTEM, LOUD_SYSTEM), Some(Channel::System));
        assert_eq!(kept_side(LOUD_MIC, LOUD_MIC), Some(Channel::Mic));
        // Each louder on its own side, or on each other's: keep both.
        assert_eq!(kept_side(LOUD_MIC, LOUD_SYSTEM), None);
        assert_eq!(kept_side(LOUD_SYSTEM, LOUD_MIC), None);
    }

    #[test]
    fn the_echo_is_the_line_the_other_covers_on_the_quieter_side() {
        let said = turn(Channel::System, "Can you send me the report before Friday?", 10_000, 12_500, 50_000);
        let echo = turn(Channel::Mic, "can you send me the report before friday", 10_050, 12_600, 50_300);
        assert_eq!(echo_of(&echo, &said, |_| LOUD_SYSTEM).map(|(t, _)| t), Some(&echo));
        assert_eq!(echo_of(&said, &echo, |_| LOUD_SYSTEM).map(|(t, _)| t), Some(&echo), "either order");
        // The microphone louder over both: your sentence, played back by the other side.
        assert_eq!(echo_of(&echo, &said, |_| LOUD_MIC).map(|(t, _)| t), Some(&said));
        // Each louder on its own side: two people said it.
        assert_eq!(echo_of(&echo, &said, |t| if t.channel == Channel::Mic { LOUD_MIC } else { LOUD_SYSTEM }), None);
        // Same channel: someone saying it again.
        assert_eq!(echo_of(&turn(Channel::System, &said.text, 10_000, 12_500, 50_100), &said, |_| LOUD_SYSTEM), None);
    }

    #[test]
    fn the_echo_starts_where_its_words_were_said_in_the_line_kept() {
        let said = "Can you send me the report before Friday?";
        let kept = turn(Channel::System, said, 10_000, 12_500, 50_000);
        for levels in [LOUD_SYSTEM, NO_LEVELS] {
            assert!(echo_of(&turn(Channel::Mic, said, 11_500, 12_600, 50_300), &kept, |_| levels).is_some(), "1.5 s later: its start was missed");
            assert!(echo_of(&turn(Channel::Mic, said, 11_600, 13_000, 50_300), &kept, |_| levels).is_none(), "more than 1.5 s later");
        }
    }

    #[test]
    fn the_end_of_a_long_line_heard_by_the_microphone_is_its_echo() {
        // 29 words over 12 s; the microphone caught its last 9 only, which started 8.3 s into it.
        let long = "so what I wanted to go over today is the plan for the next quarter and then we can talk about the budget for the new office in March";
        let kept = turn(Channel::System, long, 10_000, 22_000, 60_000);
        let tail = turn(Channel::Mic, "about the budget for the new office in March", 18_300, 22_100, 60_200);
        assert_eq!(echo_of(&tail, &kept, |_| LOUD_SYSTEM).map(|(t, _)| t), Some(&tail));
        assert_eq!(echo_of(&kept, &tail, |_| LOUD_SYSTEM).map(|(t, _)| t), Some(&tail), "either order");
        // Your sentence played back, its end heard on system audio: the same.
        let mine = turn(Channel::Mic, long, 10_000, 22_000, 60_000);
        let back = turn(Channel::System, "about the budget for the new office in March", 18_400, 22_200, 60_300);
        assert_eq!(echo_of(&back, &mine, |_| LOUD_MIC).map(|(t, _)| t), Some(&back));
        // The same words said again after the line ended are kept, and so are its first words said 4 s on.
        assert!(echo_of(&turn(Channel::Mic, "about the budget for the new office in March", 22_400, 25_000, 63_000), &kept, |_| LOUD_SYSTEM).is_none());
        assert!(echo_of(&turn(Channel::Mic, "so what I wanted to go over today", 14_000, 16_000, 60_100), &kept, |_| LOUD_SYSTEM).is_none());
        // Without every level known, only the old rule: the tail is kept rather than risk your own words.
        assert!(echo_of(&tail, &kept, |_| NO_LEVELS).is_none());
        assert!(echo_of(&tail, &kept, |t| if t.channel == Channel::Mic { [Some(0.02), None] } else { LOUD_SYSTEM }).is_none());
    }

    #[test]
    fn your_read_back_of_a_phrase_in_their_line_is_kept_even_when_the_speakers_are_as_loud() {
        // "forty two Baker Street" is words 6-9 of 15 over 8 s (about 13.2 s in); you say it back 1.2 s after.
        let long = turn(Channel::System, "okay so the delivery address is forty two Baker Street and please ring the bell", 10_000, 18_000, 60_000);
        let back = turn(Channel::Mic, "forty two Baker Street", 14_400, 16_200, 60_100);
        assert!(echo_of(&back, &long, |_| NO_LEVELS).is_none(), "no levels");
        assert!(echo_of(&back, &long, |t| if t.channel == Channel::Mic { LOUD_MIC } else { LOUD_SYSTEM }).is_none(), "louder in the microphone");
        // You talk over them on a laptop microphone: both lines count as system audio's, and it is still kept.
        assert!(echo_of(&back, &long, |_| LOUD_SYSTEM).is_none(), "a phrase from the middle");
        assert!(echo_of(&back, &long, |_| [Some(0.09), Some(0.08)]).is_none());
        // Urdu, the same.
        let long = turn(Channel::System, "ٹھیک ہے تو ڈلیوری کا پتہ بیالیس بیکر اسٹریٹ ہے اور براہ کرم گھنٹی بجائیں", 10_000, 18_000, 60_000);
        let back = turn(Channel::Mic, "بیالیس بیکر اسٹریٹ", 14_400, 16_200, 60_100);
        assert!(coverage(&back.text, &long.text) >= MIN_COVER);
        assert!(echo_of(&back, &long, |_| NO_LEVELS).is_none(), "no levels");
        assert!(echo_of(&back, &long, |t| if t.channel == Channel::Mic { LOUD_MIC } else { LOUD_SYSTEM }).is_none(), "louder in the microphone");
        assert!(echo_of(&back, &long, |_| LOUD_SYSTEM).is_none(), "a phrase from the middle");
    }

    #[test]
    fn your_confirmation_after_their_line_is_kept() {
        // "The total is five thousand dollars", and you say its end back as it finishes.
        let said = turn(Channel::System, "the total is five thousand dollars", 10_000, 12_400, 60_000);
        let back = turn(Channel::Mic, "five thousand dollars", 12_600, 13_600, 60_100);
        // A short line said back whole, 1.2 s after its start but after its end.
        let short = turn(Channel::System, "five thousand dollars", 10_000, 11_000, 61_000);
        let whole = turn(Channel::Mic, "five thousand dollars", 11_200, 12_000, 61_100);
        for levels in [LOUD_SYSTEM, NO_LEVELS] {
            assert!(echo_of(&back, &said, |_| levels).is_none(), "{levels:?}");
            assert!(echo_of(&whole, &short, |_| levels).is_none(), "{levels:?}");
        }
        // Heard while it was still said: the echo.
        assert!(echo_of(&turn(Channel::Mic, "five thousand dollars", 10_900, 11_200, 61_100), &short, |_| LOUD_SYSTEM).is_some());
    }

    #[test]
    fn only_the_end_of_a_line_goes_by_where_its_words_were_said() {
        let long = turn(Channel::System, "so what I wanted to go over today is the plan for the next quarter and then we can talk about the budget for the new office in March", 10_000, 22_000, 60_000);
        let tail = |start, end| turn(Channel::Mic, "about the budget for the new office in March", start, end, 60_200);
        assert!(at_the_end(&tail(18_300, 22_100), &long, 20, 28, 29));
        assert!(at_the_end(&tail(18_300, 22_100), &long, 20, 27, 29), "all but its last word");
        assert!(!at_the_end(&tail(18_300, 22_100), &long, 20, 26, 29), "two words short of the end");
        assert!(!at_the_end(&tail(18_300, 20_400), &long, 20, 28, 29), "ends 1.6 s before it");
        assert!(echo_of(&tail(18_300, 20_400), &long, |_| LOUD_SYSTEM).is_none());
    }

    #[test]
    fn on_a_tie_the_run_said_closest_counts() {
        // The phrase twice in their line: the echo of its second time is dropped, judged by that one.
        let long = turn(Channel::System, "send the blue report today and then send the blue report today again", 10_000, 22_000, 60_000);
        assert_eq!(matched("send the blue report today", &long.text).1, vec![(0, 4), (7, 11)]);
        assert!(echo_of(&turn(Channel::Mic, "send the blue report today", 17_200, 20_800, 60_100), &long, |_| LOUD_SYSTEM).is_some());
    }

    #[test]
    fn a_line_s_words_are_placed_evenly_over_its_span() {
        assert_eq!(matched("budget for the new office", "talk about the budget for the new office"), (1.0, vec![(3, 7)], 8));
        assert!(matched("x", "a b c").1.is_empty(), "too short");
        let line = turn(Channel::System, "x", 10_000, 22_000, 0);
        assert_eq!(said_at(&line, 0, 30), 10_000);
        assert_eq!(said_at(&line, 21, 30), 18_400);
        assert_eq!(said_at(&line, 0, 0), 10_000);
    }

    #[test]
    fn a_turn_s_levels_are_read_over_when_it_was_said() {
        assert_eq!(heard_span(&turn(Channel::Mic, "x", 1_000, 3_000, 20_000)), (16_500, 20_000));
        assert_eq!(heard_span(&turn(Channel::Mic, "x", 1_000, 1_000, 20_000)), (15_500, 20_000), "no length: 3 s");
        assert_eq!(heard_span(&turn(Channel::Mic, "x", 0, 60_000, 90_000)), (73_500, 90_000), "at most 15 s");
        assert_eq!(heard_span(&turn(Channel::Mic, "x", 0, 2_000, 1_000)), (0, 1_000));
    }

    #[test]
    fn the_microphone_s_echo_in_progress_is_held_back_and_never_clears_your_own_words() {
        let mut gate = PartialGate::default();
        assert_eq!(gate.partial(Channel::System, "can you send me the"), PartialShow::Show("can you send me the".into()));
        // The microphone's first words are too few to judge: shown.
        assert_eq!(gate.partial(Channel::Mic, "can you"), PartialShow::Show("can you".into()));
        // Once they match system audio's line: held back, and the echo's own start is cleared.
        assert_eq!(gate.partial(Channel::Mic, "can you send me"), PartialShow::Clear);
        assert_eq!(gate.partial(Channel::Mic, "can you send me the"), PartialShow::Nothing);
        // Its final goes as an echo: nothing more to clear.
        assert_eq!(gate.echo(Channel::Mic, "can you send me the report"), PartialShow::Nothing);

        // Your own words in progress: an echo's final never clears them.
        assert_eq!(gate.partial(Channel::Mic, "sure I will"), PartialShow::Show("sure I will".into()));
        assert_eq!(gate.echo(Channel::Mic, "can you send me the report"), PartialShow::Nothing);
        // Nor does an echo in progress (system audio's next line).
        gate.partial(Channel::System, "the numbers for March are");
        assert_eq!(gate.partial(Channel::Mic, "the numbers for March"), PartialShow::Nothing, "held back, yours stays shown");
        // An echo's final whose start was shown clears it.
        gate.kept(Channel::Mic);
        gate.partial(Channel::System, "");
        assert_eq!(gate.partial(Channel::Mic, "please send"), PartialShow::Show("please send".into()));
        assert_eq!(gate.echo(Channel::Mic, "Please send the report."), PartialShow::Clear);
        // System audio's own lines are never held back.
        gate.partial(Channel::Mic, "the numbers for March are in");
        assert_eq!(gate.partial(Channel::System, "the numbers for March are in"), PartialShow::Show("the numbers for March are in".into()));
    }
}
