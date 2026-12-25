//! How a line sounded, from numbers alone: too quiet, clipped, or with a hole in it.

mod common;

use common::{Numbers, one_side};
use madad_sound::{Format, Heard, Measured, SAMPLES_PER_MS, Side};

fn at(ms: usize) -> usize {
    ms * SAMPLES_PER_MS
}

/// The invented voice at half its loudness: some of its vowels are clipped as they are.
fn voice(seed: u64, ms: usize) -> Vec<i16> {
    louder(&common::voice(seed, ms), 0.5)
}

/// `ms` of a voice that comes and goes softly, as at a real pause.
fn word(seed: u64, ms: usize) -> Vec<i16> {
    let mut said = voice(seed, ms);
    let (len, soft) = (said.len(), at(30));
    for n in 0..soft {
        for place in [n, len - 1 - n] {
            said[place] = (i32::from(said[place]) * n as i32 / soft as i32) as i16;
        }
    }
    said
}

fn louder(said: &[i16], by: f32) -> Vec<i16> {
    said.iter().map(|&s| (f32::from(s) * by) as i16).collect() // `as` stops at the ends of the scale
}

/// The next place from `ms` on where the voice is loud on both sides.
fn loud_place(said: &[i16], ms: usize) -> usize {
    (at(ms)..).find(|&n| said[n - 1].unsigned_abs() > 2_000 && said[n].unsigned_abs() > 2_000).unwrap()
}

fn silence(ms: usize) -> Vec<i16> {
    vec![0; at(ms)]
}

fn measured(sound: &[i16]) -> Measured {
    let mut measured = Measured::new();
    measured.push(0, sound.iter().copied());
    measured
}

fn of(sound: &[i16], from_ms: u64, to_ms: u64) -> (Option<Heard>, bool) {
    let measured = measured(sound);
    (measured.heard(from_ms, to_ms), measured.has_gap(from_ms, to_ms))
}

const GOOD: (Option<Heard>, bool) = (Some(Heard::Normal), false);

#[test]
fn a_line_is_quiet_or_clipped_by_the_rule_of_a_clip() {
    let said = voice(1, 4_000);
    for (by, heard) in [(1.0, Heard::Normal), (0.3, Heard::Normal), (0.04, Heard::TooQuiet), (24.0, Heard::Clipped)] {
        let sound = louder(&said, by);
        assert_eq!(measured(&sound).heard(1_000, 3_000), Some(heard), "{by} times as loud");
        let ring = one_side(Side::Them, Format::Plain, &sound);
        assert_eq!(ring.cut(Side::Them, 1_000, 3_000, 0, 0).unwrap().heard(), heard, "the relay says the same");
    }
}

#[test]
fn a_long_pause_between_two_words_is_nothing_bad() {
    let mut numbers = Numbers::new(2);
    let faint: Vec<i16> = (0..at(6_000)).map(|_| numbers.between(0, 9) as i16 - 4).collect();
    for pause in [silence(6_000), faint] {
        let sound = [word(3, 700), pause, word(4, 700)].concat();
        assert_eq!(of(&sound, 0, 7_400), GOOD);
    }
}

#[test]
fn a_hole_in_a_word_is_a_gap_and_the_line_after_it_is_good() {
    let said = voice(5, 6_000);
    let cut = loud_place(&said, 1_500);
    for ms in [10, 20, 100, 1_000] {
        let sound = [&said[..cut], &silence(ms), &said[cut..]].concat();
        assert_eq!(of(&sound, 1_000, 3_000), (Some(Heard::Normal), true), "{ms} ms are missing");
        assert_eq!(of(&sound, 3_500, 5_000), GOOD);
    }
    // The recorder sets the clock of a device right by 5 ms at a time.
    assert_eq!(of(&[&said[..cut], &silence(5), &said[cut..]].concat(), 1_000, 3_000), GOOD);
    assert_eq!(of(&said, 1_000, 3_000), GOOD);
}

#[test]
fn one_hard_edge_is_enough() {
    let said = voice(6, 3_000);
    let cut = loud_place(&said, 1_500);
    let breaks_off = [&said[..cut], &silence(800), &word(7, 700)].concat();
    let starts_late = [&word(7, 700), &silence(800), &said[cut..]].concat();
    assert_eq!(of(&breaks_off, 1_000, 3_000), (Some(Heard::Normal), true));
    assert_eq!(of(&starts_late, 200, 2_500), (Some(Heard::Normal), true));
}

#[test]
fn a_word_cut_off_right_beside_the_line_belongs_to_it() {
    let said = voice(8, 3_000);
    let cut = loud_place(&said, 2_000);
    let sound = [&said[..cut], &silence(3_000)].concat();
    let ends = (cut / SAMPLES_PER_MS) as u64;
    assert_eq!(of(&sound, 800, ends - 150), (Some(Heard::Normal), true), "its last word was longer");
    assert_eq!(of(&sound, 800, ends - 500), GOOD, "too far away");
}

#[test]
fn a_side_that_was_muted_all_the_time_is_a_gap() {
    let sound = [word(9, 1_000), silence(4_000)].concat();
    assert!(measured(&sound).has_gap(2_000, 4_000));
    assert_eq!(of(&sound, 200, 4_000), GOOD, "a word and then nothing");
}

#[test]
fn only_the_line_counts_and_not_the_loud_word_beside_it() {
    let (said, quiet) = (voice(10, 1_050), louder(&voice(11, 1_900), 0.02));
    let sound = [louder(&said, 12.0), quiet, louder(&said, 12.0)].concat();
    assert_eq!(measured(&sound).heard(1_050, 2_950), Some(Heard::TooQuiet));
    // Shorter than one entry, it has what it touches.
    assert_eq!(measured(&sound).heard(1_510, 1_580), Some(Heard::TooQuiet));
    assert_eq!(measured(&sound).heard(1_010, 1_090), Some(Heard::Clipped));
}

#[test]
fn a_line_longer_than_what_is_kept_is_not_known() {
    let minute = voice(12, 60_000);
    let play = |by: f32| {
        let mut measured = Measured::new();
        let sound = louder(&minute, by);
        for n in 0..5 {
            measured.push((n * minute.len()) as u64, sound.iter().copied());
        }
        measured
    };
    let good = play(1.0);
    assert_eq!(good.heard(121_000, 299_000), Some(Heard::Normal), "three minutes are kept");
    assert_eq!((good.heard(60_000, 299_000), good.has_gap(60_000, 299_000)), (None, false));
    assert_eq!(good.heard(1_000, 3_000), None, "nothing is left of it");
    assert_eq!(play(0.02).heard(60_000, 299_000), None, "what is forgotten may have been loud");
    assert_eq!(play(12.0).heard(60_000, 299_000), Some(Heard::Clipped), "the rest cannot make up for it");
}

#[test]
fn what_nobody_measured_is_not_known() {
    let good = measured(&voice(13, 2_000));
    for (from, to) in [(5_000, 6_000), (1_000, 1_000), (1_500, 1_000), (1_000, 9_000), (0, u64::MAX), (u64::MAX - 1, u64::MAX)] {
        assert_eq!((good.heard(from, to), good.has_gap(from, to)), (None, false), "{from} to {to}");
    }
    assert_eq!((Measured::new().heard(0, 1_000), Measured::new().has_gap(0, 1_000)), (None, false));
}

/// No time passes on the recording clock while the recording is paused: what comes after it follows at once.
#[test]
fn a_pause_of_the_recording_in_the_line_is_nothing_bad() {
    let (before, after) = (voice(14, 2_000), voice(15, 2_000));
    let (cut, on) = (loud_place(&before, 1_000), loud_place(&after, 500));
    let mut measured = Measured::new();
    measured.push(0, before[..cut].iter().copied());
    measured.push(cut as u64, after[on..].iter().copied());
    assert_eq!((measured.heard(200, 2_000), measured.has_gap(200, 2_000)), GOOD);
}

#[test]
fn a_side_that_goes_on_at_another_place_has_no_hole_there() {
    let said = voice(16, 2_000);
    let (cut, on) = (loud_place(&said, 800), loud_place(&said, 1_200));
    let mut measured = Measured::new();
    measured.push(0, said[..cut].iter().copied().chain(silence(9)));
    let later = at(3_000) as u64;
    measured.push(later, silence(9).into_iter().chain(said[on..].iter().copied()));
    assert!(!measured.has_gap(0, 3_500));
    assert_eq!(measured.heard(200, 3_500), None, "nobody knows what was between");
    // Back in time: what stood after that place is said anew.
    measured.push(at(1_000) as u64, louder(&said, 0.02));
    assert_eq!(measured.heard(1_000, 2_900), Some(Heard::TooQuiet));
    assert_eq!(measured.heard(3_050, 3_500), None);
}

#[test]
fn it_does_not_matter_how_the_sound_is_cut_into_pieces() {
    let said = voice(17, 3_000);
    let cut = loud_place(&said, 1_500);
    let sound = [&said[..cut], &silence(10), &louder(&said[cut..], 12.0)].concat();
    let whole = measured(&sound);
    for size in [1, 7, 159, 320, 1_601] {
        let mut pieces = Measured::new();
        for (n, piece) in sound.chunks(size).enumerate() {
            pieces.push((n * size) as u64, piece.iter().copied());
        }
        for (from, to) in [(0, 1_000), (1_000, 1_490), (1_400, 1_700), (2_000, 3_000)] {
            assert_eq!((pieces.heard(from, to), pieces.has_gap(from, to)), (whole.heard(from, to), whole.has_gap(from, to)), "pieces of {size}, {from} to {to}");
        }
    }
}
