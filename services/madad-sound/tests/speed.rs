//! How long a clip takes. Ignored by default, because it says something in a release build only:
//!     cargo test --release --test speed -- --ignored --nocapture

mod common;

use std::time::Instant;

use common::{one_side, voice};
use madad_sound::frame::{PACKETS, read, write};
use madad_sound::{Encoder, Format, Loudness, Packet, Side};

#[test]
#[ignore = "run in a release build"]
fn a_clip_of_4_seconds_takes_under_10_ms() {
    let said = voice(30, 90_000);
    let ring = one_side(Side::Them, Format::Opus, &said);
    let mut took: Vec<f64> = (0..200)
        .map(|n| {
            let from = 1_000 + n * 400;
            // The fastest of five, so that the time other programs take on this machine does not count.
            let cut = || {
                let start = Instant::now();
                let clip = ring.cut(Side::Them, from, from + 4_000, 0, 0).unwrap();
                let wav = clip.wav();
                assert_eq!(wav.as_ref().len(), 44 + 128_000);
                start.elapsed().as_secs_f64() * 1_000.0
            };
            (0..5).map(|_| cut()).fold(f64::INFINITY, f64::min)
        })
        .collect();
    took.sort_by(f64::total_cmp);
    let start = Instant::now();
    let mut encoder = Encoder::new(Format::Opus).unwrap();
    for part in said.as_chunks().0 {
        encoder.encode(part).unwrap();
    }
    let pack = start.elapsed().as_secs_f64() / 90.0 * 100.0;
    println!("a clip of 4 s: {:.2} ms in the middle, {:.2} ms for 95 of 100, {:.2} ms at worst", took[100], took[189], took[199]);
    println!("packing one side takes {pack:.2}% of one core");
    assert!(took[189] < 10.0);
}

/// The relay looks at every packet of the other side to find the pauses: with 1,000 calls, one side each.
#[test]
#[ignore = "run in a release build"]
fn the_loudness_of_one_side_takes_under_one_percent_of_a_core() {
    let mut encoder = Encoder::new(Format::Opus).unwrap();
    let said = voice(30, 90_000);
    let packets: Vec<Packet> = said.chunks_exact(320).map(|part| encoder.encode(part.try_into().unwrap()).unwrap()).collect();
    let messages: Vec<_> = packets.chunks_exact(PACKETS).map(|five| read(write(Side::Them, 0, five).unwrap().as_ref()).unwrap()).collect();
    let start = Instant::now();
    let mut loudness = Loudness::new();
    for message in &messages {
        assert_eq!(loudness.of(message).unwrap().len(), PACKETS);
    }
    let part = start.elapsed().as_secs_f64() / 90.0 * 100.0;
    println!("the loudness of one side takes {part:.3}% of one core");
    assert!(part < 1.0);
}
