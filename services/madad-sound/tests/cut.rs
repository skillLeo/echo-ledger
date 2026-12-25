//! Clips: the right sound from the right place, or the reason why not.

mod common;

use common::{Numbers, alike, moved_by, one_side, send, voice};
use madad_sound::frame::{read, write};
use madad_sound::{Clip, Encoder, Format, Heard, KEEP_MS, NoClip, NotKept, Packet, Ring, SAMPLES_PER_MS, Side};

const OPUS: Format = Format::Opus;

fn at(ms: u64) -> usize {
    ms as usize * SAMPLES_PER_MS
}

fn why(clip: Result<Clip, NoClip>) -> NoClip {
    match clip {
        Ok(clip) => panic!("a clip from {} to {} ms", clip.from_ms(), clip.to_ms()),
        Err(why) => why,
    }
}

/// 50 lines anywhere in 60 seconds, with the margins of the second ear, of the longer clip, and without any. The clip and
/// both of its ends lie where they were asked for, to the sample.
#[test]
fn fifty_of_fifty_clips_start_and_end_in_their_place() {
    let said = voice(1, 60_000);
    let ring = one_side(Side::Them, OPUS, &said);
    let mut numbers = Numbers::new(2);
    let mut worst: f64 = 1.0;
    for n in 0..50 {
        let (before, after) = [(300, 300), (1_500, 1_500), (0, 0)][n % 3];
        let from = numbers.between(1_500, 54_000);
        let to = from + numbers.between(300, 4_000);
        let clip = ring.cut(Side::Them, from, to, before, after).unwrap();
        assert_eq!((clip.from_ms(), clip.to_ms()), (from - before, to + after));
        let whole = &said[at(from - before)..at(to + after)];
        assert_eq!(clip.samples().len(), whole.len());
        assert_eq!(moved_by(clip.samples(), &said, at(from - before)), 0, "line {n} from {from} to {to}");
        let edge = at(60);
        for (part, right) in [
            (clip.samples(), whole),
            (&clip.samples()[..edge], &whole[..edge]),
            (&clip.samples()[whole.len() - edge..], &whole[whole.len() - edge..]),
        ] {
            worst = worst.min(alike(part, right));
        }
    }
    println!("the least alike of 150 pieces: {worst:.3}");
    assert!(worst > 0.9, "{worst}");
}

/// Every clip has a decoder of its own, which has not heard what came before. The packets it may run in on must be enough for
/// it to say from the first sample on what a decoder says that heard a second and a half more.
#[test]
fn a_clip_begins_as_if_its_decoder_had_heard_everything() {
    let ring = one_side(Side::Them, OPUS, &voice(9, 80_000));
    let (mut worst, mut place) = (0.0f64, 0);
    for from in (2_000..79_000).step_by(70) {
        let clip = ring.cut(Side::Them, from, from + 200, 0, 0).unwrap();
        let longer = ring.cut(Side::Them, from, from + 200, 1_500, 0).unwrap();
        let (mut off, mut all) = (0.0f64, 1.0f64);
        for (&got, &right) in clip.samples().iter().zip(&longer.samples()[at(1_500)..]) {
            off += (f64::from(got) - f64::from(right)).powi(2);
            all += f64::from(right).powi(2);
        }
        let share = (off / all).sqrt();
        if share > worst {
            (worst, place) = (share, from);
        }
    }
    println!("the most that 1,100 beginnings are off: {worst:.3} at {place} ms");
    assert!(worst < 0.05, "{worst} at {place} ms");
}

#[test]
fn plain_samples_come_back_as_they_are() {
    let said = voice(3, 5_000);
    let ring = one_side(Side::Me, Format::Plain, &said);
    for (from, to) in [(0, 5_000), (1, 4_999), (777, 778), (1_234, 3_456)] {
        assert!(ring.cut(Side::Me, from, to, 0, 0).unwrap().samples() == &said[at(from)..at(to)], "{from} to {to}");
    }
    assert_eq!(why(ring.cut(Side::Me, 4_000, 5_001, 0, 0)), NoClip::NotYet { until_ms: 5_000 });
}

#[test]
fn a_line_in_the_first_moments_starts_at_0() {
    let said = voice(4, 4_000);
    let ring = one_side(Side::Me, OPUS, &said);
    for (from, before) in [(0, 0), (0, 300), (120, 300), (299, 1_500)] {
        let clip = ring.cut(Side::Me, from, 2_000, before, 300).unwrap();
        assert_eq!((clip.from_ms(), clip.to_ms()), (0, 2_300));
        assert!(alike(clip.samples(), &said[..at(2_300)]) > 0.9);
    }
}

#[test]
fn a_missing_piece_stays_a_gap_with_its_place() {
    let said = voice(5, 10_000);
    let mut ring = Ring::new();
    send(&mut ring, Side::Them, OPUS, 0, &said, |start| [4_000, 4_100, 7_000].contains(&start));
    let cut = |from, to, before, after| ring.cut(Side::Them, from, to, before, after);
    // The last 6.5 ms before a gap were in the packet that is missing.
    let (first, second) = (NoClip::Gap { from_ms: 3_993, to_ms: 4_200 }, NoClip::Gap { from_ms: 6_993, to_ms: 7_100 });
    assert_eq!(why(cut(3_000, 5_000, 0, 0)), first);
    assert_eq!(why(cut(4_050, 4_060, 0, 0)), NoClip::Gap { from_ms: 4_050, to_ms: 4_060 });
    assert_eq!(why(cut(5_000, 6_000, 1_500, 300)), first);
    assert_eq!(why(cut(5_000, 6_000, 300, 1_500)), second);
    // Both margins reach into a gap: the nearer one is named, and one in the line itself before any other.
    assert_eq!(why(cut(5_000, 6_500, 1_500, 1_500)), second);
    assert_eq!(why(cut(4_600, 6_000, 1_500, 1_500)), first);
    assert_eq!(why(cut(4_250, 8_000, 1_500, 0)), second);
    // What is said around it can still be had, up to its edges.
    for (from, to) in [(2_000, 3_993), (4_200, 6_993), (7_100, 9_000)] {
        let clip = cut(from, to, 0, 0).unwrap();
        assert_eq!(moved_by(clip.samples(), &said, at(from)), 0);
    }
}

/// Behind a gap a new decoder has nothing to go by. The first word there must be right all the same.
#[test]
fn the_sound_right_behind_a_gap_is_right() {
    let mut worst: f64 = 1.0;
    for n in 0..20 {
        let said = voice(100 + n, 3_000);
        let mut ring = Ring::new();
        send(&mut ring, Side::Me, OPUS, 0, &said, |start| start == 1_000);
        let clip = ring.cut(Side::Me, 1_100, 2_000, 0, 0).unwrap();
        for from in [0, 40] {
            worst = worst.min(alike(&clip.samples()[at(from)..at(from + 100)], &said[at(1_100 + from)..at(1_200 + from)]));
        }
    }
    println!("the least alike of 40 pieces behind a gap: {worst:.3}");
    assert!(worst > 0.7, "{worst}");
}

#[test]
fn a_late_piece_fills_its_own_gap_and_nothing_comes_twice() {
    let said = voice(6, 2_000);
    let message = |start: u64| {
        let mut encoder = Encoder::new(Format::Plain).unwrap();
        let part = &said[at(start)..at(start + 100)];
        let packets: Vec<Packet> = part.as_chunks().0.iter().map(|part| encoder.encode(part).unwrap()).collect();
        read(write(Side::Me, start, &packets).unwrap().as_ref()).unwrap()
    };
    let mut ring = Ring::new();
    for start in [0, 100, 300, 400] {
        assert_eq!(ring.push(message(start)), Ok(()));
    }
    assert_eq!(why(ring.cut(Side::Me, 0, 500, 0, 0)), NoClip::Gap { from_ms: 200, to_ms: 300 });
    let held = ring.bytes();
    // The same one again, and ones that lie over one or two others.
    for start in [0, 400, 150, 250, 450] {
        assert_eq!(ring.push(message(start)), Err(NotKept::Twice), "{start}");
    }
    assert_eq!(ring.bytes(), held);
    assert_eq!(ring.push(message(200)), Ok(()));
    assert!(ring.cut(Side::Me, 0, 500, 0, 0).unwrap().samples() == &said[..at(500)]);
    // The other side has its own times.
    send(&mut ring, Side::Them, Format::Plain, 0, &said, |_| false);
}

#[test]
fn not_yet_says_up_to_where_the_sound_is_there() {
    let said = voice(7, 3_000);
    let ring = one_side(Side::Them, OPUS, &said);
    let NoClip::NotYet { until_ms } = why(ring.cut(Side::Them, 1_000, 2_900, 300, 300)) else { panic!() };
    assert_eq!(until_ms, 2_993);
    let clip = ring.cut(Side::Them, 1_000, 2_900, 300, until_ms - 2_900).unwrap();
    assert_eq!(clip.to_ms(), until_ms);
    assert_eq!(moved_by(&clip.samples()[clip.samples().len() - at(60)..], &said, at(until_ms - 60)), 0);
    assert_eq!(why(ring.cut(Side::Them, 1_000, until_ms + 1, 0, 0)), NoClip::NotYet { until_ms });
    assert_eq!(why(ring.cut(Side::Them, 8_000, 9_000, 0, 0)), NoClip::NotYet { until_ms });
    // A side that never sent anything.
    assert_eq!(why(ring.cut(Side::Me, 1_000, 2_000, 0, 0)), NoClip::NotYet { until_ms: 0 });
    assert_eq!(why(ring.cut(Side::Them, 1_000, 2_000, 0, u64::MAX)), NoClip::NotYet { until_ms });
}

#[test]
fn sound_can_be_read_at_89_seconds_and_not_at_91() {
    let said = voice(8, 3_000);
    let mut ring = one_side(Side::Me, OPUS, &said);
    ring.tick(1_000 + 89_000);
    assert!(ring.cut(Side::Me, 1_000, 2_000, 0, 0).is_ok());
    ring.tick(1_000 + 90_000);
    assert!(ring.cut(Side::Me, 1_000, 2_000, 0, 0).is_ok());
    assert_eq!(why(ring.cut(Side::Me, 1_000, 2_000, 300, 0)), NoClip::TooOld { since_ms: 1_000 });
    ring.tick(1_000 + 91_000);
    assert_eq!(why(ring.cut(Side::Me, 1_000, 2_000, 0, 0)), NoClip::TooOld { since_ms: 2_000 });
    // What is younger is still right, although the sound the decoder would settle on is gone.
    let clip = ring.cut(Side::Me, 2_000, 2_900, 0, 0).unwrap();
    assert_eq!(moved_by(clip.samples(), &said, at(2_000)), 0);
    // The time never goes back.
    ring.tick(0);
    assert_eq!(why(ring.cut(Side::Me, 1_000, 2_000, 0, 0)), NoClip::TooOld { since_ms: 2_000 });
    ring.tick(3_000 + KEEP_MS);
    assert_eq!(ring.bytes(), 0);
}

/// The user is muted for the rest of the call. Their old sound goes although nothing new pushes it out.
#[test]
fn a_silent_side_is_forgotten_with_the_time_of_the_other() {
    let mut ring = one_side(Side::Me, Format::Plain, &voice(9, 1_000));
    let before = ring.bytes();
    send(&mut ring, Side::Them, OPUS, 91_000, &voice(10, 1_000), |_| false);
    assert!(ring.bytes() < before / 3, "{} of {before} bytes are left", ring.bytes());
    assert!(matches!(ring.cut(Side::Me, 100, 900, 0, 0), Err(NoClip::TooOld { .. })));
    let mut old = Ring::new();
    old.tick(200_000);
    let packet = Encoder::new(OPUS).unwrap().encode(&[0; 320]).unwrap();
    let message = |start| read(write(Side::Me, start, std::slice::from_ref(&packet)).unwrap().as_ref()).unwrap();
    assert_eq!(old.push(message(110_000 - 20)), Err(NotKept::TooOld));
    assert_eq!(old.push(message(110_000)), Ok(()));
}

#[test]
fn the_two_sides_are_never_mixed() {
    let (mine, theirs) = (voice(11, 4_000), voice(12, 4_000));
    let mut ring = Ring::new();
    send(&mut ring, Side::Me, OPUS, 0, &mine, |_| false);
    send(&mut ring, Side::Them, OPUS, 0, &theirs, |_| false);
    for (side, own, other) in [(Side::Me, &mine, &theirs), (Side::Them, &theirs, &mine)] {
        let clip = ring.cut(side, 1_000, 3_000, 0, 0).unwrap();
        assert!(alike(clip.samples(), &own[at(1_000)..at(3_000)]) > 0.9);
        assert!(alike(clip.samples(), &other[at(1_000)..at(3_000)]).abs() < 0.1);
    }
}

#[test]
fn everything_is_gone_after_clear() {
    let said = voice(13, 2_000);
    let mut ring = one_side(Side::Me, OPUS, &said);
    assert!(ring.bytes() > 0);
    ring.clear();
    assert_eq!(ring.bytes(), 0);
    assert_eq!(why(ring.cut(Side::Me, 500, 1_000, 0, 0)), NoClip::NotYet { until_ms: 0 });
}

#[test]
fn a_line_that_is_hard_to_hear_is_marked() {
    let said = voice(14, 4_000);
    let louder = |by: f32| said.iter().map(|&s| (f32::from(s) * by) as i16).collect::<Vec<_>>(); // `as` stops at the ends
    for format in [OPUS, Format::Plain] {
        for (by, heard) in [(1.0, Heard::Normal), (0.3, Heard::Normal), (0.02, Heard::TooQuiet), (0.0, Heard::TooQuiet), (12.0, Heard::Clipped)] {
            let ring = one_side(Side::Me, format, &louder(by));
            assert_eq!(ring.cut(Side::Me, 1_000, 3_000, 300, 300).unwrap().heard(), heard, "{by} times as loud, {format:?}");
        }
    }
    // Only the line counts: a loud word in the margin does not hide a line that is too quiet.
    let mut mixed = louder(0.02);
    mixed[..at(900)].copy_from_slice(&louder(12.0)[..at(900)]);
    let ring = one_side(Side::Me, Format::Plain, &mixed);
    assert_eq!(ring.cut(Side::Me, 1_000, 3_000, 1_000, 0).unwrap().heard(), Heard::TooQuiet);
}

#[test]
fn a_line_without_length_is_no_clip() {
    let ring = one_side(Side::Me, OPUS, &voice(15, 1_000));
    for (from, to) in [(500, 500), (600, 500), (u64::MAX, 0)] {
        assert_eq!(why(ring.cut(Side::Me, from, to, 300, 300)), NoClip::Empty);
    }
}

/// A packet that is broken inside looks whole until it is unpacked. Its 20 ms are a gap then, never a wrong sound.
#[test]
fn a_packet_that_cannot_be_unpacked_is_a_gap() {
    let said = voice(16, 1_000);
    let mut encoder = Encoder::new(OPUS).unwrap();
    let mut packets: Vec<Packet> = said.as_chunks().0.iter().map(|part| encoder.encode(part).unwrap()).collect();
    // Two frames of 10 ms whose first is said to be longer than the packet.
    packets[25] = Packet::new(OPUS, &[8 << 3 | 2, 200, 1, 2, 3]).unwrap();
    let mut ring = Ring::new();
    for (n, five) in packets.chunks(5).enumerate() {
        ring.push(read(write(Side::Me, n as u64 * 100, five).unwrap().as_ref()).unwrap()).unwrap();
    }
    assert_eq!(why(ring.cut(Side::Me, 300, 800, 0, 0)), NoClip::Gap { from_ms: 500, to_ms: 520 });
    assert!(ring.cut(Side::Me, 100, 450, 0, 0).is_ok());
    // In the run-in of a clip it does no harm: the clip begins behind it.
    for from in [540, 600, 700] {
        let clip = ring.cut(Side::Me, from, 900, 0, 0).unwrap();
        assert!(alike(&clip.samples()[at(100)..], &said[at(from + 100)..at(900)]) > 0.9, "from {from}");
    }
    assert_eq!(why(ring.cut(Side::Me, 510, 900, 0, 0)), NoClip::Gap { from_ms: 500, to_ms: 520 });
}

#[test]
fn the_wav_is_16_khz_one_channel_and_holds_the_samples() {
    let said = voice(17, 2_000);
    let ring = one_side(Side::Me, Format::Plain, &said);
    let clip = ring.cut(Side::Me, 500, 1_500, 0, 0).unwrap();
    let wav = clip.wav();
    let bytes = wav.as_ref();
    let number = |at: usize| u32::from_le_bytes(bytes[at..at + 4].try_into().unwrap());
    assert_eq!((&bytes[..4], &bytes[8..16], &bytes[36..40]), (&b"RIFF"[..], &b"WAVEfmt "[..], &b"data"[..]));
    assert_eq!((number(4), number(16), number(24), number(28), number(40)), (32_036, 16, 16_000, 32_000, 32_000));
    assert_eq!(bytes[20..24], [1, 0, 1, 0]);
    assert_eq!(bytes[32..36], [2, 0, 16, 0]);
    let samples: Vec<i16> = bytes[44..].as_chunks().0.iter().map(|two| i16::from_le_bytes(*two)).collect();
    assert!(samples == said[at(500)..at(1_500)]);
}
