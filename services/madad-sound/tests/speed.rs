//! How long a clip takes. Ignored by default, because it says something in a release build only:
//!     cargo test --release --test speed -- --ignored --nocapture

mod common;

use std::time::Instant;

use common::{one_side, voice};
use madad_sound::{Encoder, Format, Side};

#[test]
#[ignore = "run in a release build"]
fn a_clip_of_4_seconds_takes_under_10_ms() {
    let said = voice(30, 90_000);
    let ring = one_side(Side::Them, Format::Opus, &said);
    let mut took: Vec<f64> = (0..200)
        .map(|n| {
            let from = 1_000 + n * 400;
            let start = Instant::now();
            let clip = ring.cut(Side::Them, from, from + 4_000, 0, 0).unwrap();
            let wav = clip.wav();
            assert_eq!(wav.as_ref().len(), 44 + 128_000);
            start.elapsed().as_secs_f64() * 1_000.0
        })
        .collect();
    took.sort_by(f64::total_cmp);
    let start = Instant::now();
    let mut encoder = Encoder::new(Format::Opus).unwrap();
    for part in said.chunks_exact(320) {
        encoder.encode(part.try_into().unwrap()).unwrap();
    }
    let pack = start.elapsed().as_secs_f64() / 90.0 * 100.0;
    println!("a clip of 4 s: {:.2} ms in the middle, {:.2} ms for 95 of 100, {:.2} ms at worst", took[100], took[189], took[199]);
    println!("packing one side takes {pack:.2}% of one core");
    assert!(took[189] < 10.0);
}
