//! Timestamp-anchored placement of packets on a per-channel timeline (docs/research/desktop-audio-native.md §6).
//! Fills gaps with silence (endpoint loopback sends nothing while silent, device reopen leaves holes) and drops
//! overlaps, so both channels stay sample-aligned to a shared T0.

/// What to do with an incoming packet relative to the channel's write cursor.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Placement {
    /// Zero frames to write before the packet.
    pub pad: usize,
    /// Frames to drop from the head of the packet (already covered).
    pub skip: usize,
    /// Frames of the packet to append after skipping.
    pub take: usize,
}

/// Converts a nanosecond delta to frames at `rate`.
pub fn nanos_to_frames(delta_ns: u64, rate: u32) -> u64 {
    ((delta_ns as u128 * rate as u128 + 500_000_000) / 1_000_000_000) as u64
}

/// Converts a frame count at `rate` to nanoseconds (inverse of [`nanos_to_frames`], rounded to the nearest ns).
pub fn frames_to_nanos(frames: u64, rate: u32) -> u64 {
    ((frames as u128 * 1_000_000_000 + rate as u128 / 2) / rate as u128) as u64
}

/// Places a packet of `len` frames whose first frame belongs at `target`, given the current write `cursor`.
/// Differences within `tolerance` frames are absorbed (jitter) and the packet is appended as-is.
pub fn place_packet(cursor: u64, target: u64, len: usize, tolerance: u64) -> Placement {
    if target > cursor + tolerance {
        Placement { pad: (target - cursor) as usize, skip: 0, take: len }
    } else if target + tolerance < cursor {
        let skip = ((cursor - target) as usize).min(len);
        Placement { pad: 0, skip, take: len - skip }
    } else {
        Placement { pad: 0, skip: 0, take: len }
    }
}

/// Which place of the recording belongs to a moment, by the sound of the last minute that came with the least delay. Sound that
/// comes late, at once or little by little, says nothing of it, so it does not turn the time back.
#[derive(Clone, Debug, Default)]
pub struct Moments {
    /// How far the place is ahead of the time awake, in frames, at its most: in this half minute, and in the one before.
    ahead: [Option<i64>; 2],
    since_ns: u64,
    /// The packet before. One alone with a wrong time counts for nothing.
    last: Option<i64>,
}

impl Moments {
    const HALF_A_MINUTE_NS: u64 = 30_000_000_000;

    fn of(moment_ns: u64, rate: u32) -> i64 {
        i64::try_from(nanos_to_frames(moment_ns, rate)).unwrap_or(i64::MAX)
    }

    /// Sound that ends at `frame` came now (time awake).
    pub fn came(&mut self, frame: u64, awake_ns: u64, rate: u32) {
        if awake_ns.saturating_sub(self.since_ns) >= Self::HALF_A_MINUTE_NS {
            self.ahead = [None, self.ahead[0]];
            self.since_ns = awake_ns;
        }
        let ahead = i64::try_from(frame).unwrap_or(i64::MAX).saturating_sub(Self::of(awake_ns, rate));
        if let Some(last) = self.last.replace(ahead) {
            self.ahead[0] = self.ahead[0].max(Some(ahead.min(last)));
        }
    }

    /// The place of that moment (time awake); none while nothing has come.
    pub fn place(&self, moment_ns: u64, rate: u32) -> Option<u64> {
        let ahead = self.ahead[0].max(self.ahead[1])?;
        Some(u64::try_from(Self::of(moment_ns, rate).saturating_add(ahead)).unwrap_or(0))
    }
}

/// One channel's timeline: shared T0 (set by whichever channel speaks first) and a write cursor in frames.
#[derive(Clone, Debug)]
pub struct Timeline {
    rate: u32,
    tolerance: u64,
    cursor: u64,
}

impl Timeline {
    pub fn new(rate: u32) -> Self {
        // ~5 ms tolerance absorbs scheduling jitter without audible artifacts.
        Self { rate, tolerance: (rate / 200) as u64, cursor: 0 }
    }

    pub fn cursor(&self) -> u64 {
        self.cursor
    }

    /// Returns where to put `len` frames stamped `ts_ns` (relative to the shared `t0_ns`).
    /// Packets without timestamps are appended at the cursor.
    pub fn place(&mut self, t0_ns: u64, ts_ns: Option<u64>, len: usize) -> Placement {
        let placement = match ts_ns {
            Some(ts) if ts >= t0_ns => place_packet(self.cursor, nanos_to_frames(ts - t0_ns, self.rate), len, self.tolerance),
            Some(_) => place_packet(self.cursor, 0, len, self.tolerance),
            None => Placement { pad: 0, skip: 0, take: len },
        };
        self.cursor += (placement.pad + placement.take) as u64;
        placement
    }

    /// Advances the cursor by explicitly written frames (e.g. trailing padding at stop).
    pub fn advance(&mut self, frames: u64) {
        self.cursor += frames;
    }
}
