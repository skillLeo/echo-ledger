//! The sound of one call: the last 90 seconds of each side, in memory only.
//!
//! The shared crate `madad-sound` keeps the packets, forgets the old ones and cuts clips. It has no clock, so this gives
//! it one: a piece is gone 90 seconds after it came, also when nothing comes any more (a muted side, a lost connection,
//! a paused recording whose own clock stands still).

use std::panic::{AssertUnwindSafe, catch_unwind};

use madad_sound::{Clip, Message, NoClip, Ring, Side};
use tokio::time::Instant;

use super::limits::{Full, Hold, Meter};

/// What cuts a clip out of the ring: [`cut`], or something that breaks in a test. All sound before the last number is gone.
pub(super) type Cutter = fn(&Ring, Span, u64) -> Result<Clip, NoClip>;

/// The sound of one call. It has one owner, the call, and there is no other way to it.
///
/// It cannot be printed, saved or copied. The first line of each block compiles for text, the second must not for sound:
///
/// ```
/// fn print<T: std::fmt::Debug>() {}
/// print::<String>();
/// ```
/// ```compile_fail,E0277
/// fn print<T: std::fmt::Debug>() {}
/// print::<assist_relay::hearing::ring::CallSound>();
/// ```
/// ```
/// fn save<T: serde::Serialize>() {}
/// save::<String>();
/// ```
/// ```compile_fail,E0277
/// fn save<T: serde::Serialize>() {}
/// save::<assist_relay::hearing::ring::CallSound>();
/// ```
/// ```compile_fail,E0277
/// fn copy<T: Clone>() {}
/// copy::<assist_relay::hearing::ring::CallSound>();
/// ```
#[allow(missing_debug_implementations, reason = "sound is never printed")]
pub struct CallSound {
    ring: Ring,
    cutter: Cutter,
    held: Hold,
    /// When the newest piece came, and where it ends on the recording clock.
    newest: Option<(Instant, u64)>,
    /// Up to where the sound of me and of them has come.
    until_ms: [u64; 2],
    /// All sound before this place is gone.
    gone_ms: u64,
}

/// Why a piece was not kept.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum NotKept {
    /// Too old, or this place has its sound already.
    Place,
    /// It does not fit into the memory of this call, or of all calls.
    Full(Full),
}

/// Which sound a clip holds: a line of one side with some sound around it, or as much of that as there is.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) struct Span {
    pub side: Side,
    pub from_ms: u64,
    pub to_ms: u64,
    pub before_ms: u64,
    pub after_ms: u64,
}

impl CallSound {
    pub(super) fn new(meter: &std::sync::Arc<Meter>, cutter: Cutter) -> Self {
        CallSound {
            ring: Ring::new(),
            cutter,
            held: Hold::none(meter),
            newest: None,
            until_ms: [0; 2],
            gone_ms: 0,
        }
    }

    /// Keeps a piece that is `bytes` long.
    pub(super) fn push(
        &mut self,
        piece: Message,
        bytes: usize,
        now: Instant,
    ) -> Result<(), NotKept> {
        self.held.grow(bytes).map_err(NotKept::Full)?;
        let (side, end_ms) = (piece.side(), piece.end_ms());
        if self.ring.push(piece).is_err() {
            self.held.shrink_to(self.ring.bytes());
            return Err(NotKept::Place);
        }
        if self.newest.is_none_or(|(_, newest_ms)| newest_ms < end_ms) {
            self.newest = Some((now, end_ms));
        }
        let until_ms = &mut self.until_ms[side as usize];
        *until_ms = end_ms.max(*until_ms);
        Ok(())
    }

    /// Up to where the sound of a side has come.
    pub(super) fn until_ms(&self, side: Side) -> u64 {
        self.until_ms[side as usize]
    }

    /// Forgets what is older than 90 seconds at `now`.
    pub(super) fn age(&mut self, now: Instant) {
        let Some((came, end_ms)) = self.newest else {
            return;
        };
        let since =
            u64::try_from(now.saturating_duration_since(came).as_millis()).unwrap_or(u64::MAX);
        self.ring.tick(end_ms.saturating_add(since));
        let left = self.ring.bytes();
        self.held.shrink_to(left);
        if left == 0 {
            // A recording that stood still goes on where it stopped: a new ring does not take that for old.
            self.clear();
        }
    }

    /// Forgets all of it now.
    pub(super) fn clear(&mut self) {
        self.ring = Ring::new();
        self.held.shrink_to(0);
        if let Some((_, end_ms)) = self.newest.take() {
            self.gone_ms = self.gone_ms.max(end_ms);
        }
    }

    /// Cuts a clip on a thread of its own, because it decodes. The ring goes there and comes back; nothing else of the
    /// call happens meanwhile, so a call cuts one clip at a time. `None`: the cut broke, and only this clip is lost.
    pub(super) async fn cut(&mut self, span: Span, now: Instant) -> Option<Result<Clip, NoClip>> {
        self.age(now);
        let (cutter, gone_ms) = (self.cutter, self.gone_ms);
        let ring = std::mem::take(&mut self.ring);
        let cut = tokio::task::spawn_blocking(move || {
            // The ring is only read, so it is whole whatever happens to the clip.
            let clip = catch_unwind(AssertUnwindSafe(|| cutter(&ring, span, gone_ms))).ok();
            (ring, clip)
        });
        match cut.await {
            Ok((ring, clip)) => {
                self.ring = ring;
                clip
            }
            // The process ends: there was no thread for it any more.
            Err(_) => {
                self.clear();
                None
            }
        }
    }
}

/// The whole line, or the reason why not. The sound around it only makes it easier to hear: where there is less of it (the
/// recording started, or was paused, or a piece is missing there), the clip has less.
pub(super) fn cut(ring: &Ring, mut span: Span, gone_ms: u64) -> Result<Clip, NoClip> {
    if span.from_ms < gone_ms {
        return Err(NoClip::TooOld { since_ms: gone_ms });
    }
    span.before_ms = span.before_ms.min(span.from_ms - gone_ms);
    // One try for each end that is short, and one for the clip.
    let mut tries = 3;
    loop {
        tries -= 1;
        let why = match ring.cut(
            span.side,
            span.from_ms,
            span.to_ms,
            span.before_ms,
            span.after_ms,
        ) {
            Err(why) if tries > 0 => why,
            done => return done,
        };
        match why {
            NoClip::Gap { to_ms, .. } if to_ms <= span.from_ms => {
                span.before_ms = span.from_ms - to_ms
            }
            NoClip::TooOld { since_ms } if since_ms <= span.from_ms => {
                span.before_ms = span.from_ms - since_ms
            }
            NoClip::Gap { from_ms, .. } if from_ms >= span.to_ms => {
                span.after_ms = from_ms - span.to_ms
            }
            NoClip::NotYet { until_ms } if until_ms >= span.to_ms => {
                span.after_ms = until_ms - span.to_ms
            }
            why => return Err(why),
        }
    }
}

#[cfg(test)]
mod tests {
    use std::time::Duration;

    use madad_sound::frame::{Format, Packet, read, write};

    use super::*;

    /// 100 ms of silence, as an app sends it: plain samples.
    fn piece(side: Side, start_ms: u64) -> (Message, usize) {
        let packets: Vec<Packet> = (0..5)
            .map(|_| Packet::new(Format::Plain, &[0; 640]).unwrap())
            .collect();
        let sent = write(side, start_ms, &packets).unwrap();
        (read(sent.as_ref()).unwrap(), sent.as_ref().len() - 10)
    }

    fn filled(
        meter: &std::sync::Arc<Meter>,
        places: impl IntoIterator<Item = u64>,
        now: Instant,
    ) -> CallSound {
        let mut sound = CallSound::new(meter, cut);
        for start_ms in places {
            let (piece, bytes) = piece(Side::Them, start_ms);
            sound.push(piece, bytes, now).unwrap();
        }
        sound
    }

    fn line(from_ms: u64, to_ms: u64) -> Span {
        Span {
            side: Side::Them,
            from_ms,
            to_ms,
            before_ms: 300,
            after_ms: 300,
        }
    }

    #[test]
    fn sound_is_gone_90_seconds_after_it_came_though_nothing_new_comes() {
        let meter = Meter::for_all(10_000_000);
        let came = Instant::now();
        let mut sound = filled(&meter, (0..2_000).step_by(100), came);
        let all = meter.held();
        sound.age(came + Duration::from_secs(88));
        assert_eq!(meter.held(), all);
        sound.age(came + Duration::from_secs(89));
        assert_eq!(meter.held(), all / 2, "the older second is gone");
        sound.age(came + Duration::from_secs(90));
        assert_eq!(meter.held(), 0);
        // The recording stood still meanwhile: it goes on at 2,000 ms, and its sound is new.
        let (next, bytes) = piece(Side::Them, 2_000);
        assert_eq!(
            sound.push(next, bytes, came + Duration::from_secs(300)),
            Ok(())
        );
        sound.age(came + Duration::from_secs(389));
        assert!(meter.held() > 0);
    }

    #[tokio::test]
    async fn a_line_has_the_sound_around_it_that_there_is_and_never_less_than_itself() {
        let meter = Meter::for_all(10_000_000);
        let now = Instant::now();
        let mut sound = filled(
            &meter,
            (0..1_000).step_by(100).chain((1_200..3_000).step_by(100)),
            now,
        );
        for (from_ms, to_ms, clip) in [
            (1_600, 2_000, Ok((1_300, 2_300))),
            (100, 400, Ok((0, 700))),
            (1_300, 2_000, Ok((1_200, 2_300))),
            (600, 900, Ok((300, 1_000))),
            (2_500, 2_900, Ok((2_200, 3_000))),
            (900, 1_300, Err("gap")),
            (2_900, 3_100, Err("not_yet")),
            (900, 900, Err("empty")),
        ] {
            let got = sound.cut(line(from_ms, to_ms), now).await.expect("the cut");
            assert_eq!(
                got.map(|c| (c.from_ms(), c.to_ms()))
                    .map_err(|why| why.code()),
                clip,
                "{from_ms} to {to_ms}"
            );
        }
        assert!(meter.held() > 0, "the ring came back");

        sound.clear();
        assert_eq!(meter.held(), 0);
        let got = sound.cut(line(1_600, 2_000), now).await.expect("the cut");
        assert_eq!(got.map(|_| ()), Err(NoClip::TooOld { since_ms: 3_000 }));
        // After a pause: the first line starts where the old sound ended.
        for start_ms in (3_000..4_000).step_by(100) {
            let (piece, bytes) = piece(Side::Them, start_ms);
            sound.push(piece, bytes, now).unwrap();
        }
        let got = sound
            .cut(line(3_100, 3_500), now)
            .await
            .expect("the cut")
            .map_err(|why| why.code());
        assert_eq!(got.map(|c| (c.from_ms(), c.to_ms())), Ok((3_000, 3_800)));
    }
}
