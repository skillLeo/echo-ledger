//! How loud each channel was over the last half minute: where a sentence heard on both channels was said
//! ([`crate::echo::said_on`]). Kept in tenths of a second, on the clock the turns carry ([`FinalTurn::wall_ms`]).
//!
//! [`FinalTurn::wall_ms`]: crate::turns::FinalTurn::wall_ms

use std::collections::VecDeque;

use crate::turns::Channel;

/// One tenth of a second.
const BUCKET_MS: u64 = 100;
/// How far back levels are kept.
pub const KEPT_MS: u64 = 30_000;

#[derive(Clone, Copy, Debug, PartialEq)]
struct Bucket {
    /// Start of the tenth (wall-clock ms, a multiple of [`BUCKET_MS`]).
    at: u64,
    /// Sum of the packets' squared RMS levels, and how many packets.
    power: f64,
    packets: u32,
}

#[derive(Clone, Debug, Default)]
pub struct LevelHistory {
    channels: [VecDeque<Bucket>; 2],
}

impl LevelHistory {
    /// A packet of `channel` with RMS level `rms` (0-1) captured at `wall_ms`.
    pub fn push(&mut self, channel: Channel, wall_ms: u64, rms: f32) {
        let buckets = &mut self.channels[channel.index()];
        let at = wall_ms - wall_ms % BUCKET_MS;
        match buckets.back_mut() {
            // Its tenth, or (a clock that stepped back) one stamped before the newest tenth: joins that one.
            Some(last) if last.at >= at => {
                last.power += f64::from(rms) * f64::from(rms);
                last.packets += 1;
            }
            _ => buckets.push_back(Bucket { at, power: f64::from(rms) * f64::from(rms), packets: 1 }),
        }
        while buckets.front().is_some_and(|b| b.at + KEPT_MS < at) {
            buckets.pop_front();
        }
    }

    /// The level (RMS 0-1) of `channel` from `from_ms` to `to_ms` (wall clock), none when nothing was captured then.
    pub fn level(&self, channel: Channel, from_ms: u64, to_ms: u64) -> Option<f32> {
        let (power, packets) = self.channels[channel.index()]
            .iter()
            .filter(|b| b.at + BUCKET_MS > from_ms && b.at <= to_ms)
            .fold((0.0_f64, 0_u32), |(p, n), b| (p + b.power, n + b.packets));
        (packets > 0).then(|| (power / f64::from(packets)).sqrt() as f32)
    }

    /// Whether `channel` was at least `rms` loud in half of the tenths from `from_ms` to `to_ms` or more. A tenth of which
    /// nothing is known was silent.
    pub fn loud(&self, channel: Channel, from_ms: u64, to_ms: u64, rms: f32) -> bool {
        let first = from_ms - from_ms % BUCKET_MS;
        let tenths = to_ms.saturating_sub(first) / BUCKET_MS + 1;
        let loud = self.channels[channel.index()]
            .iter()
            .filter(|b| b.at >= first && b.at <= to_ms && (b.power / f64::from(b.packets)).sqrt() >= f64::from(rms))
            .count() as u64;
        loud * 2 >= tenths
    }

    /// Both channels' levels over a span, index [`Channel::index`].
    pub fn levels(&self, from_ms: u64, to_ms: u64) -> [Option<f32>; 2] {
        [self.level(Channel::Mic, from_ms, to_ms), self.level(Channel::System, from_ms, to_ms)]
    }

    pub fn clear(&mut self) {
        self.channels = Default::default();
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_span_s_level_is_the_rms_of_its_packets() {
        let mut history = LevelHistory::default();
        for ms in (10_000..12_000).step_by(10) {
            history.push(Channel::System, ms, 0.08);
            history.push(Channel::Mic, ms, 0.02);
        }
        let [mic, system] = history.levels(10_000, 12_000);
        assert!((mic.unwrap() - 0.02).abs() < 1e-6);
        assert!((system.unwrap() - 0.08).abs() < 1e-6);
        // Louder for half the span: in between.
        history.push(Channel::Mic, 12_050, 0.5);
        let mic = history.level(Channel::Mic, 11_900, 12_100).unwrap();
        assert!(mic > 0.02 && mic < 0.5, "{mic}");
        // Nothing captured then: unknown.
        assert_eq!(history.level(Channel::Mic, 20_000, 21_000), None);
        assert_eq!(history.level(Channel::Mic, 0, 9_000), None);
    }

    #[test]
    fn only_the_last_half_minute_is_kept() {
        let mut history = LevelHistory::default();
        history.push(Channel::Mic, 1_000, 0.1);
        history.push(Channel::Mic, 1_000 + KEPT_MS, 0.1);
        assert!(history.level(Channel::Mic, 0, 1_100).is_some(), "30 s ago: still kept");
        history.push(Channel::Mic, 1_200 + KEPT_MS, 0.1);
        assert_eq!(history.level(Channel::Mic, 0, 1_100), None, "older: gone");
        // A clock that stepped back joins the newest tenth instead of piling up.
        history.push(Channel::Mic, 500, 0.1);
        assert_eq!(history.level(Channel::Mic, 0, 600), None);
        history.clear();
        assert_eq!(history.levels(0, u64::MAX), [None, None]);
    }
}
