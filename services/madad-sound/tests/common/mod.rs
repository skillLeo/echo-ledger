//! Invented sound and the way it takes from the app into the ring.
#![allow(dead_code)] // each test file uses its own part

use madad_sound::frame::{PACKETS, read, write};
use madad_sound::{Encoder, Format, PACKET_MS, PACKET_SAMPLES, Packet, Ring, SAMPLES_PER_MS, Side};

/// Numbers without a pattern, the same in every run.
pub struct Numbers(u64);

impl Numbers {
    pub fn new(seed: u64) -> Self {
        Self(seed.wrapping_mul(0x9e37_79b9_7f4a_7c15) | 1)
    }

    pub fn next(&mut self) -> u64 {
        self.0 ^= self.0 << 13;
        self.0 ^= self.0 >> 7;
        self.0 ^= self.0 << 17;
        self.0
    }

    pub fn between(&mut self, from: u64, to: u64) -> u64 {
        from + self.next() % (to - from)
    }

    fn part(&mut self) -> f32 {
        (self.next() >> 40) as f32 / (1u64 << 24) as f32
    }
}

/// `ms` of a voice nobody has: syllables of 60 to 220 ms, each with its own pitch and vowel, some of them hissed. No
/// two places sound alike, so a clip that is moved by a few samples is found out.
pub fn voice(seed: u64, ms: usize) -> Vec<i16> {
    let mut numbers = Numbers::new(seed);
    let mut out = Vec::with_capacity(ms * SAMPLES_PER_MS);
    let mut phase = 0.0f32;
    while out.len() < ms * SAMPLES_PER_MS {
        let len = numbers.between(60, 220) as usize * SAMPLES_PER_MS;
        let (pitch, glide) = (90.0 + 140.0 * numbers.part(), 0.8 + 0.4 * numbers.part());
        let (first, second) = (300.0 + 500.0 * numbers.part(), 900.0 + 1_500.0 * numbers.part());
        let loud = 3_000.0 + 6_000.0 * numbers.part();
        let hiss = if numbers.next() % 4 == 0 { 0.6 } else { 0.03 };
        for n in 0..len {
            let along = n as f32 / len as f32;
            phase = (phase + pitch * (1.0 + (glide - 1.0) * along) / 16_000.0).fract();
            let tone: f32 = (1..=20)
                .map(|harmonic| {
                    let at = pitch * harmonic as f32;
                    let vowel = 1.0 / (1.0 + ((at - first) / 120.0).powi(2)) + 0.6 / (1.0 + ((at - second) / 160.0).powi(2));
                    vowel * (std::f32::consts::TAU * phase * harmonic as f32).sin()
                })
                .sum();
            let shape = (std::f32::consts::PI * along).sin().sqrt();
            out.push((loud * shape * (tone + hiss * (2.0 * numbers.part() - 1.0))) as i16);
        }
    }
    out.truncate(ms * SAMPLES_PER_MS);
    out
}

/// The app's half: samples from `start_ms` on, in messages of 100 ms as they travel. `lost` names the ones that never
/// arrive; the app's encoder does not know about it and goes on.
pub fn send(ring: &mut Ring, side: Side, format: Format, start_ms: u64, samples: &[i16], lost: impl Fn(u64) -> bool) {
    let mut encoder = Encoder::new(format).unwrap();
    let mut start_ms = start_ms;
    for piece in samples.chunks_exact(PACKET_SAMPLES).collect::<Vec<_>>().chunks(PACKETS) {
        let packets: Vec<Packet> = piece.iter().map(|part| encoder.encode((*part).try_into().unwrap()).unwrap()).collect();
        if !lost(start_ms) {
            ring.push(read(write(side, start_ms, &packets).unwrap().as_ref()).unwrap()).unwrap();
        }
        start_ms += packets.len() as u64 * PACKET_MS;
    }
}

/// A ring with one voice on one side, from 0 on.
pub fn one_side(side: Side, format: Format, samples: &[i16]) -> Ring {
    let mut ring = Ring::new();
    send(&mut ring, side, format, 0, samples, |_| false);
    ring
}

/// How alike two pieces are: 1 is the same but for the volume, 0 has nothing in common.
pub fn alike(a: &[i16], b: &[i16]) -> f64 {
    let sum = |x: &[i16], y: &[i16]| x.iter().zip(y).map(|(&x, &y)| f64::from(x) * f64::from(y)).sum::<f64>();
    sum(a, b) / (sum(a, a) * sum(b, b)).sqrt().max(1.0)
}

/// By how many samples a piece lies away from where it should be: the place within 20 ms where it fits `whole` best.
pub fn moved_by(piece: &[i16], whole: &[i16], at: usize) -> i64 {
    (-320i64..=320)
        .filter_map(|by| {
            let from = usize::try_from(at as i64 + by).ok()?;
            Some((by, alike(piece, whole.get(from..from + piece.len())?)))
        })
        .max_by(|a, b| a.1.total_cmp(&b.1))
        .map(|(by, _)| by)
        .unwrap()
}
