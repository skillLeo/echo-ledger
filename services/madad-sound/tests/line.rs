//! One side of a call as an app records it, cut into messages: the places on the recording clock, the gaps, and what waits.

mod common;

use common::voice;
use madad_sound::frame::MAX_PACKET;
use madad_sound::line::{KEEP_PACKETS, Line, Piece};
use madad_sound::{Format, Ring, Side, frame};

/// A piece of 10 ms, `start` and `silence` in samples.
fn piece(start: u64, silence: u64, broken: bool) -> Piece<'static> {
    Piece { start, silence, broken, samples: &[7; 160] }
}

fn places(line: &mut Line) -> Vec<(u64, u64)> {
    std::iter::from_fn(|| line.take(true)).map(|message| (message.start_ms, message.end_ms)).collect()
}

#[test]
fn a_line_keeps_five_seconds_and_a_piece_that_got_lost_stays_a_gap() {
    let mut line = Line::new(Side::Me, Format::Plain);
    // 700 packets of 20 ms, nobody takes them.
    for n in 0..1_400 {
        line.push(piece(n * 160, 0, false));
    }
    assert_eq!((line.trim(), line.waiting_ms()), (9_000, 5_000));
    assert_eq!(line.oldest_ms(), Some(9_000));
    let whole = line.take(false).unwrap();
    assert_eq!((whole.start_ms, whole.end_ms, whole.bytes.as_ref().len()), (9_000, 9_100, 10 + 5 * (2 + MAX_PACKET)));
    while line.take(false).is_some() {}
    assert!(!line.has_message(true) && KEEP_PACKETS == 250);
    // One piece never came (the way was full): the one after it starts a new message, at its own place.
    let mut line = Line::new(Side::Me, Format::Opus);
    for n in [0, 1, 2, 3, 5, 6, 7, 8] {
        line.push(piece(n * 160, 0, false));
    }
    assert_eq!(line.missed_ms(), 10);
    assert_eq!(places(&mut line), [(0, 40), (50, 90)]);
    // 5 ms of silence are the recorder's own step of the clock, unless the device said that something is missing.
    for (silence, broken, expected) in [(80, false, vec![(0, 40)]), (80, true, vec![(0, 20), (25, 45)]), (160, false, vec![(0, 20), (30, 50)])] {
        let mut line = Line::new(Side::Me, Format::Plain);
        line.push(piece(0, 0, false));
        line.push(piece(160, 0, false));
        line.push(piece(320 + silence, silence, broken));
        line.push(piece(480 + silence, 0, false));
        assert_eq!(places(&mut line), expected, "{silence} {broken}");
        assert_eq!(line.missed_ms(), 0, "the recorder wrote that silence itself");
    }
}

/// Pieces of any length, as devices give them: every sample is at its place in the ring, and nothing is there twice.
#[test]
fn what_an_app_records_is_what_the_relay_cuts_out() {
    let said = voice(31, 6_000);
    let mut line = Line::new(Side::Them, Format::Plain);
    let mut ring = Ring::new();
    let (mut at, mut lengths) = (0, [160, 7, 441, 1, 960, 319, 320, 321, 1_500].into_iter().cycle());
    while at < said.len() {
        let to = (at + lengths.next().unwrap()).min(said.len());
        line.push(Piece { start: at as u64, silence: 0, broken: false, samples: &said[at..to] });
        while let Some(message) = line.take(to == said.len()) {
            ring.push(frame::read(message.bytes.as_ref()).unwrap()).unwrap();
        }
        at = to;
    }
    let clip = ring.cut(Side::Them, 1_000, 5_500, 300, 300).unwrap();
    assert!(clip.samples() == &said[700 * 16..5_800 * 16]);
}

/// A clock step inside a packet is silence at its place; a gap begins at the next whole millisecond.
#[test]
fn a_step_of_the_clock_is_silence_and_a_gap_begins_at_a_whole_millisecond() {
    let mut line = Line::new(Side::Me, Format::Plain);
    line.push(Piece { start: 0, silence: 0, broken: false, samples: &[5; 200] });
    line.push(Piece { start: 280, silence: 80, broken: false, samples: &[6; 40] });
    let bytes = line.take(true).unwrap().bytes;
    let there: Vec<i16> = bytes.as_ref()[12..].as_chunks().0.iter().map(|two| i16::from_le_bytes(*two)).collect();
    assert_eq!((there.len(), &there[..200], &there[200..280], &there[280..]), (320, &[5; 200][..], &[0; 80][..], &[6; 40][..]));
    // 9 samples behind the 1,000th millisecond.
    line.push(Piece { start: 16_009, silence: 0, broken: false, samples: &[8; 640] });
    assert_eq!(places(&mut line), [(1_001, 1_021)]);
}

#[test]
fn what_nobody_may_have_is_gone_and_the_next_piece_has_its_own_place() {
    let mut line = Line::new(Side::Me, Format::Opus);
    (0..21).for_each(|n| line.push(piece(n * 160, 0, false)));
    line.forget();
    assert_eq!((line.waiting_ms(), line.oldest_ms(), line.has_message(true)), (0, None, false));
    // The 10 ms that waited for the rest of their packet went too.
    (21..31).for_each(|n| line.push(piece(n * 160, 0, false)));
    assert_eq!((places(&mut line), line.missed_ms()), (vec![(210, 310)], 0));
}
