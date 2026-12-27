//! How loud a side is, packet by packet, for a caller that waits until somebody stops speaking. The samples stay in here:
//! what comes out is one number for 20 ms.

use zeroize::Zeroize;

use crate::PACKET_SAMPLES;
use crate::frame::Message;
use crate::opus::{Decoder, OpusError};
use crate::ring::unpack;

/// Follows one side. After a missing piece a new one starts, as with [`crate::Encoder`].
#[derive(Default)]
pub struct Loudness(Option<Decoder>);

impl Loudness {
    pub fn new() -> Self {
        Self::default()
    }

    /// The loudness of each packet of `message`, the oldest first: 0.0 is digital silence, 1.0 the loudest there is.
    pub fn of(&mut self, message: &Message) -> Result<Vec<f32>, OpusError> {
        let mut samples = [0i16; PACKET_SAMPLES];
        let levels = message
            .packets()
            .map(|packet| unpack(message.format(), &mut self.0, packet, &mut samples).map(|()| level(&samples)))
            .collect();
        samples.zeroize();
        levels
    }
}

fn level(samples: &[i16]) -> f32 {
    let sum: f32 = samples.iter().map(|sample| (f32::from(*sample) / 32_768.0).powi(2)).sum();
    (sum / samples.len().max(1) as f32).sqrt()
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::frame::{Format, Side, read, write};
    use crate::opus::Encoder;

    /// 100 ms of a tone as loud as `loud`, packed as an app packs it.
    fn message(encoder: &mut Encoder, loud: f32) -> Message {
        let packets: Vec<_> = (0..5)
            .map(|packet| {
                let samples = std::array::from_fn(|n| {
                    let at = (packet * PACKET_SAMPLES + n) as f32 / 16_000.0;
                    ((at * 200.0 * std::f32::consts::TAU).sin() * loud * std::f32::consts::SQRT_2 * 32_767.0) as i16
                });
                encoder.encode(&samples).unwrap()
            })
            .collect();
        read(write(Side::Them, 0, &packets).unwrap().as_ref()).unwrap()
    }

    #[test]
    fn each_packet_has_its_own_loudness_in_both_formats() {
        for format in [Format::Opus, Format::Plain] {
            let (mut encoder, mut loudness) = (Encoder::new(format).unwrap(), Loudness::new());
            for loud in [0.0, 0.1, 0.4, 0.02] {
                let levels = loudness.of(&message(&mut encoder, loud)).unwrap();
                assert_eq!(levels.len(), 5);
                // Opus needs a moment to follow a jump.
                let last = levels[4];
                assert!((last - loud).abs() <= loud * 0.25 + 0.001, "{format:?}: {last} for {loud}");
            }
        }
    }
}
