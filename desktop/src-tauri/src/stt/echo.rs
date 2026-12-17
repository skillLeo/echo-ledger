//! Cross-channel echoes (pure; unit-tested). On a call through the computer's speakers the microphone hears the other
//! person too, so the same sentence can come back twice: once as "Client" (system audio, where it was said) and once
//! as "Me" (the microphone re-hearing the speakers). The other way round happens as well, when the other person's
//! speaker plays your voice back into their call. A turn that closely matches a turn of the other channel within
//! [`ECHO_WINDOW_MS`] is one sentence heard twice: only the side it was said on is kept, in the live captions and in
//! the transcript the recording keeps. Turns with different words are never touched, however much they overlap.

use crate::audio::types::Channel;
use crate::stt::captions::FinalTurn;

/// Two turns this close (recording timeline, or arrival) can be one sentence heard on both channels.
pub const ECHO_WINDOW_MS: u64 = 4_000;
/// How alike two turns' words must be (0-1) to be one sentence.
pub const ECHO_SIMILARITY: f32 = 0.8;
/// Shorter lines ("yes", "okay") are said by both people too often to be judged: they are always kept.
pub const MIN_ECHO_CHARS: usize = 8;
/// A part of the other line counts as its echo (the microphone caught only some of the sentence) from this many words.
pub const MIN_FRAGMENT_WORDS: usize = 4;
/// The microphone is taken for where the sentence was said only when it was this many times louder than system audio
/// over the same moment: an echo of the speakers in the microphone is the usual case, and a sensitive microphone can
/// make it about as loud as the sound itself.
pub const MIC_LOUDER_BY: f32 = 2.0;
/// Words compared at most per line (the comparison grows with the square of the length).
const MAX_CHARS: usize = 400;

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

/// How alike two lines are (0-1), after [`normalise`]: the closer of their spelling (edit distance over the longer
/// line) and, when the shorter has at least [`MIN_FRAGMENT_WORDS`] words, how much of it appears in order in the
/// longer one (an echo the microphone caught only part of). Lines shorter than [`MIN_ECHO_CHARS`] score 0.
pub fn similarity(a: &str, b: &str) -> f32 {
    let (a, b) = (normalise(a), normalise(b));
    let (a, b): (Vec<char>, Vec<char>) = (a.chars().take(MAX_CHARS).collect(), b.chars().take(MAX_CHARS).collect());
    if a.len().min(b.len()) < MIN_ECHO_CHARS {
        return 0.0;
    }
    let spelling = 1.0 - edit_distance(&a, &b) as f32 / a.len().max(b.len()) as f32;
    let (a, b) = (String::from_iter(&a), String::from_iter(&b));
    let (wa, wb): (Vec<&str>, Vec<&str>) = (a.split(' ').collect(), b.split(' ').collect());
    let (short, long) = if wa.len() <= wb.len() { (&wa, &wb) } else { (&wb, &wa) };
    let part = if short.len() >= MIN_FRAGMENT_WORDS { common_words(short, long) as f32 / short.len() as f32 } else { 0.0 };
    spelling.max(part)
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

/// Words of `a` found in `b` in the same order (longest common subsequence of words).
fn common_words(a: &[&str], b: &[&str]) -> usize {
    let mut row = vec![0_usize; b.len() + 1];
    for wa in a {
        let mut diagonal = 0;
        for (j, wb) in b.iter().enumerate() {
            let above = row[j + 1];
            row[j + 1] = if wa == wb { diagonal + 1 } else { above.max(row[j]) };
            diagonal = above;
        }
    }
    row[b.len()]
}

/// Whether two turns are close enough in time to be one sentence heard twice: their spans on the recording timeline
/// are at most [`ECHO_WINDOW_MS`] apart, or they arrived that close.
pub fn close_in_time(a: &FinalTurn, b: &FinalTurn) -> bool {
    let (a_end, b_end) = (a.end_ms.max(a.start_ms), b.end_ms.max(b.start_ms));
    let timeline = a.start_ms <= b_end + ECHO_WINDOW_MS && b.start_ms <= a_end + ECHO_WINDOW_MS;
    timeline || a.wall_ms.abs_diff(b.wall_ms) <= ECHO_WINDOW_MS
}

/// How alike `turn` and `other` are when they could be one sentence heard on both channels: other channels, close in
/// time and at least [`ECHO_SIMILARITY`] alike. None otherwise.
pub fn echo_score(turn: &FinalTurn, other: &FinalTurn) -> Option<f32> {
    if turn.channel == other.channel || !close_in_time(turn, other) {
        return None;
    }
    let score = similarity(&turn.text, &other.text);
    (score >= ECHO_SIMILARITY).then_some(score)
}

/// The channel a sentence heard on both was said on, from each channel's level over that moment (index
/// [`Channel::index`]; RMS 0-1, none when not known): the microphone when it was [`MIC_LOUDER_BY`] times louder than
/// system audio, else system audio.
pub fn said_on(levels: [Option<f32>; 2]) -> Channel {
    match levels {
        [Some(mic), Some(system)] if mic > 0.0 && mic >= system * MIC_LOUDER_BY => Channel::Mic,
        [Some(mic), None] if mic > 0.0 => Channel::Mic,
        _ => Channel::System,
    }
}

/// The span (wall-clock ms) whose levels say where a turn was said: its length (3 s when the engine gave none, at most
/// 15 s) and a moment for the engine's delay, up to when it arrived.
pub fn heard_span(turn: &FinalTurn) -> (u64, u64) {
    let length = turn.end_ms.saturating_sub(turn.start_ms);
    let length = if length == 0 { 3_000 } else { length.min(15_000) };
    (turn.wall_ms.saturating_sub(length + 1_500), turn.wall_ms)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn turn(channel: Channel, text: &str, start_ms: u64, end_ms: u64, wall_ms: u64) -> FinalTurn {
        FinalTurn { wall_ms, channel, text: text.into(), start_ms, end_ms }
    }

    #[test]
    fn one_sentence_written_two_ways_is_alike() {
        assert_eq!(normalise("  Okay, I'll send the INVOICE tomorrow!  "), "okay i ll send the invoice tomorrow");
        assert!(similarity("Okay, I'll send the invoice tomorrow.", "okay I'll send the invoice tomorrow") > 0.99);
        // An engine hears a word or two differently on the quieter side.
        assert!(similarity("I will send you the invoice tomorrow morning.", "I'll send you the invoice tomorrow morning") >= ECHO_SIMILARITY);
        // The microphone caught only part of the sentence.
        assert!(similarity("Can you send me the report before Friday please?", "send me the report before Friday") >= ECHO_SIMILARITY);
        // Urdu, right to left: the same.
        assert!(similarity("میں کل آپ کو رپورٹ بھیج دوں گا", "میں کل آپ کو رپورٹ بھیج دوں گا۔") > 0.99);
    }

    #[test]
    fn different_words_are_never_alike() {
        assert!(similarity("Can you send me the report before Friday?", "Sure, I'll have it ready by Thursday.") < ECHO_SIMILARITY);
        assert!(similarity("What time works for you tomorrow?", "Tomorrow at ten works for me.") < ECHO_SIMILARITY);
        // Too short to judge: both people say it.
        assert_eq!(similarity("Yes.", "yes"), 0.0);
        assert_eq!(similarity("Okay", "Okay."), 0.0);
        // Three words of a longer line are not taken for its echo.
        assert!(similarity("the report please", "Can you send me the report please, before Friday?") < ECHO_SIMILARITY);
    }

    #[test]
    fn an_echo_is_on_the_other_channel_within_4_s() {
        let client = turn(Channel::System, "Can you send me the report before Friday?", 10_000, 12_500, 50_000);
        let echo = turn(Channel::Mic, "can you send me the report before friday", 10_050, 12_600, 50_300);
        assert!(echo_score(&echo, &client).is_some());
        // The same words on the same channel are someone saying it again.
        assert_eq!(echo_score(&turn(Channel::System, &client.text, 13_000, 15_000, 53_000), &client), None);
        // Said again a minute later by the other person: not an echo.
        assert_eq!(echo_score(&turn(Channel::Mic, &client.text, 70_000, 72_000, 110_000), &client), None);
        // 4 s apart on the timeline is still one; 4.1 s is not (and it arrived later too).
        assert!(echo_score(&turn(Channel::Mic, &client.text, 16_500, 18_000, 55_000), &client).is_some());
        assert_eq!(echo_score(&turn(Channel::Mic, &client.text, 16_600, 18_000, 54_600), &client), None);
        // Engines without word times: placed where they arrived, which is what counts.
        let untimed = turn(Channel::Mic, &client.text, 30_000, 30_000, 50_900);
        assert!(echo_score(&untimed, &client).is_some());
    }

    #[test]
    fn the_louder_side_is_where_it_was_said() {
        // Speakers into the microphone: system audio is louder (or the microphone not clearly louder).
        assert_eq!(said_on([Some(0.02), Some(0.08)]), Channel::System);
        assert_eq!(said_on([Some(0.09), Some(0.08)]), Channel::System, "about as loud: the usual echo");
        // You spoke and the other person's speaker played it back into their call: the microphone is far louder.
        assert_eq!(said_on([Some(0.12), Some(0.01)]), Channel::Mic);
        assert_eq!(said_on([Some(0.12), None]), Channel::Mic);
        // Nothing known: system audio, the usual case.
        assert_eq!(said_on([None, None]), Channel::System);
        assert_eq!(said_on([Some(0.0), Some(0.0)]), Channel::System);
    }

    #[test]
    fn a_turn_s_levels_are_read_over_when_it_was_said() {
        assert_eq!(heard_span(&turn(Channel::Mic, "x", 1_000, 3_000, 20_000)), (16_500, 20_000));
        assert_eq!(heard_span(&turn(Channel::Mic, "x", 1_000, 1_000, 20_000)), (15_500, 20_000), "no length: 3 s");
        assert_eq!(heard_span(&turn(Channel::Mic, "x", 0, 60_000, 90_000)), (73_500, 90_000), "at most 15 s");
        assert_eq!(heard_span(&turn(Channel::Mic, "x", 0, 2_000, 1_000)), (0, 1_000));
    }
}
