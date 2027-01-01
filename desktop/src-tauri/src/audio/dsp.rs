//! Small, allocation-light DSP helpers (pure; unit-tested in Phase 4).

use super::timeline::frames_to_nanos;

/// Converts f32 [-1, 1] to i16 with clipping.
pub fn f32_to_i16(sample: f32) -> i16 {
    let clamped = sample.clamp(-1.0, 1.0);
    if clamped >= 0.0 { (clamped * i16::MAX as f32).round() as i16 } else { (clamped * 32768.0).round() as i16 }
}

/// Averages interleaved frames down to mono.
pub fn downmix_to_mono(interleaved: &[f32], channels: usize) -> Vec<f32> {
    if channels <= 1 {
        return interleaved.to_vec();
    }
    interleaved.chunks_exact(channels).map(|frame| frame.iter().sum::<f32>() / channels as f32).collect()
}

/// Pads the shorter channel with silence so both have equal length (acceptance: equal-length mic/system files).
pub fn pad_to_equal(a: &mut Vec<f32>, b: &mut Vec<f32>) {
    let len = a.len().max(b.len());
    a.resize(len, 0.0);
    b.resize(len, 0.0);
}

/// Interleaves two mono channels as L = mic ("Me"), R = system ("Client").
pub fn interleave(left: &[f32], right: &[f32]) -> Vec<f32> {
    let len = left.len().max(right.len());
    let mut out = Vec::with_capacity(len * 2);
    for i in 0..len {
        out.push(left.get(i).copied().unwrap_or(0.0));
        out.push(right.get(i).copied().unwrap_or(0.0));
    }
    out
}

/// Root-mean-square level, used for the UI level meter and silence detection.
pub fn rms(samples: &[f32]) -> f32 {
    if samples.is_empty() {
        return 0.0;
    }
    (samples.iter().map(|s| s * s).sum::<f32>() / samples.len() as f32).sqrt()
}

/// Replaces NaN and ±infinity with silence.
pub fn finite_or_zero(sample: f32) -> f32 {
    if sample.is_finite() { sample } else { 0.0 }
}

/// Changes the rate of a stream: each new sample is made of the sound around its moment, through a low pass (a windowed sinc). Sound above
/// half of the slower rate would fold into the words as noise of another pitch, so it goes first: from 48 to 16 kHz everything up to 7 kHz
/// stays as it is, and what lies above 8.2 kHz is 70 dB down. A sample needs the 2 ms behind it too: they are held back until the next
/// block comes, and [`finish`](Self::finish) gives them at the end.
#[derive(Clone, Debug)]
pub struct Resampler {
    /// The output's rate over the input's, in lowest terms: `up` new samples for `down` old ones.
    up: u64,
    down: u64,
    /// One row of weights for each place a new sample can have between two old ones.
    weights: std::sync::Arc<[f32]>,
    /// Old samples on either side of a new one.
    reach: usize,
    /// The old samples that are still needed: the first of them stands `reach` before the place `from` of the stream.
    kept: Vec<f32>,
    from: u64,
    /// The next new sample, counted from the start.
    next: u64,
    input_rate: u32,
}

/// A window this long on either side of a sample, and its shape (Kaiser): 70 dB down within 1.2 kHz at 48 kHz.
const REACH_MS: f64 = 2.0;
const SHAPE: f64 = 7.0;
/// Where the low pass is at half, as a part of the slower rate: 7.6 kHz of 16.
const CUT: f64 = 0.475;
/// More places between two samples than this are rounded to the nearest (a rate no device should have).
const PLACES: u64 = 640;

impl Resampler {
    pub fn new(input_rate: u32, output_rate: u32) -> Self {
        // A device that is going away may answer with a rate of 0: taken as it is.
        let (input, output) = if input_rate == 0 || output_rate == 0 { (1, 1) } else { (u64::from(input_rate), u64::from(output_rate)) };
        let common = gcd(input, output);
        let (up, down) = (output / common, input / common);
        let slower = input.min(output) as f64;
        // The window is counted in samples of the slower rate, so that the filter is as sharp from every device.
        let reach = if up == down { 0 } else { (REACH_MS / 1_000.0 * 16_000.0 * input as f64 / slower).ceil() as usize };
        let places = up.min(PLACES);
        let mut weights = Vec::with_capacity(places as usize * 2 * (reach + 1));
        for place in 0..places {
            let after = place as f64 / places as f64;
            let row: Vec<f64> = (0..2 * (reach + 1)).map(|k| weight(k as f64 - reach as f64 - after, CUT * slower / input as f64, reach as f64 + 1.0)).collect();
            // Each place weighs the same: a level stays a level.
            let sum: f64 = row.iter().sum();
            weights.extend(row.iter().map(|w| (w / sum) as f32));
        }
        Self { up, down, weights: weights.into(), reach, kept: Vec::new(), from: 0, next: 0, input_rate }
    }

    pub fn is_passthrough(&self) -> bool {
        self.up == self.down
    }

    /// The new samples whose whole neighbourhood is there by now, block by block the same as in one piece.
    pub fn process(&mut self, input: &[f32]) -> Vec<f32> {
        if self.is_passthrough() {
            return input.to_vec(); // no filter state to poison; the writer maps NaN to 0 (`f32_to_i16`)
        }
        let Some(&first) = input.first() else { return Vec::new() };
        if self.kept.is_empty() {
            // Before its first sample a stream is as loud as that one: a start in the middle of a sound is no click.
            self.kept.resize(self.reach, finite_or_zero(first));
        }
        // A NaN or infinite sample from a driver would stand in every sum around it (A6.DR14): treat it as 0.0.
        self.kept.extend(input.iter().map(|&x| finite_or_zero(x)));
        let (reach, row) = (self.reach as u64, 2 * (self.reach + 1));
        let places = (self.weights.len() / row) as u64;
        let end = self.from + self.kept.len() as u64;
        let mut out = Vec::with_capacity((input.len() as u64 * self.up / self.down) as usize + 1);
        loop {
            let (at, rest) = (self.next * self.down / self.up, self.next * self.down % self.up);
            // The sample at the place `at` of the stream stands at `at + reach` here.
            if at + 2 * reach + 2 > end {
                break;
            }
            let first = (at - self.from.min(at)) as usize;
            let weights = &self.weights[(rest * places / self.up) as usize * row..][..row];
            out.push(self.kept[first..first + row].iter().zip(weights).map(|(x, w)| x * w).sum());
            self.next += 1;
        }
        let needed = (self.next * self.down / self.up).min(end);
        self.kept.drain(..(needed - self.from) as usize);
        self.from = needed;
        out
    }

    /// The last samples of a stream that ends here, up to its last old one. Behind that one the sound is taken to go on as it came,
    /// turned about it, so that the end is no click either.
    pub fn finish(mut self) -> Vec<f32> {
        let Some(&last) = self.kept.last() else { return Vec::new() };
        let behind: Vec<f32> = (1..=self.reach + 1).map(|k| 2.0 * last - self.kept[self.kept.len().saturating_sub(k + 1)]).collect();
        self.process(&behind)
    }

    /// How long before the sound that is given next the next new sample stands: nothing at the start, later what is held back.
    pub fn behind_ns(&self) -> u64 {
        if self.kept.is_empty() || self.input_rate == 0 {
            return 0;
        }
        let given = self.from + (self.kept.len() - self.reach) as u64;
        (given * self.up).saturating_sub(self.next * self.down) * 1_000_000_000 / (self.up * u64::from(self.input_rate))
    }
}

/// A whole piece of sound in another rate.
pub fn in_rate(samples: &[f32], input_rate: u32, output_rate: u32) -> Vec<f32> {
    let mut resampler = Resampler::new(input_rate, output_rate);
    let mut out = resampler.process(samples);
    out.extend(resampler.finish());
    out
}

/// One side of a recording, packet by packet, in the recording's rate: each piece with the time of its own first sample. What the
/// [`Resampler`] holds back of a packet comes with the next one, and at the [`end`](Self::end), or before sound that is missing, by itself.
#[derive(Debug)]
pub struct TimedResampler {
    fresh: Resampler,
    now: Resampler,
    /// When the sound that goes on here began, and how many samples of it were given.
    since: Option<(u64, u64)>,
}

/// A packet so far from where the sound stands doesn't go on from it, for the recorder neither (`timeline::ChannelTimeline`). Counted from
/// the beginning and not from the packet before: a clock that trembles makes no holes.
const HOLE_NS: u64 = 5_000_000;

impl TimedResampler {
    pub fn new(input_rate: u32, output_rate: u32) -> Self {
        let fresh = Resampler::new(input_rate, output_rate);
        Self { now: fresh.clone(), fresh, since: None }
    }

    /// Where the sound stands that was given so far.
    fn stands_ns(&self) -> Option<u64> {
        self.since.map(|(began, given)| began + frames_to_nanos(given, self.fresh.input_rate.max(1)))
    }

    /// What there is of it by now: one piece, or two where the packet doesn't go on from the one before.
    pub fn packet(&mut self, samples: &[f32], ts_ns: u64) -> Vec<(u64, Vec<f32>)> {
        let is_broken = self.stands_ns().is_some_and(|stands| stands.abs_diff(ts_ns) > HOLE_NS);
        let rest = if is_broken { self.end() } else { None };
        let begins = ts_ns.saturating_sub(self.now.behind_ns());
        self.since.get_or_insert((ts_ns, 0)).1 += samples.len() as u64;
        let piece = self.now.process(samples);
        rest.into_iter().chain((!piece.is_empty()).then_some((begins, piece))).collect()
    }

    /// The rest of it: the sound ends here.
    pub fn end(&mut self) -> Option<(u64, Vec<f32>)> {
        let begins = self.stands_ns()?.saturating_sub(self.now.behind_ns());
        self.since = None;
        let rest = std::mem::replace(&mut self.now, self.fresh.clone()).finish();
        (!rest.is_empty()).then_some((begins, rest))
    }
}

fn gcd(a: u64, b: u64) -> u64 {
    if b == 0 { a } else { gcd(b, a % b) }
}

/// The weight of a sample `x` samples away, for a low pass at `cut` (a part of the rate) and a window of `reach` samples.
fn weight(x: f64, cut: f64, reach: f64) -> f64 {
    if x.abs() >= reach {
        return 0.0;
    }
    let sinc = if x == 0.0 { 2.0 * cut } else { (2.0 * std::f64::consts::PI * cut * x).sin() / (std::f64::consts::PI * x) };
    sinc * bessel(SHAPE * (1.0 - (x / reach).powi(2)).sqrt()) / bessel(SHAPE)
}

/// The modified Bessel function I0, of which a Kaiser window is made.
fn bessel(x: f64) -> f64 {
    let (mut sum, mut term) = (1.0, 1.0);
    for k in 1..30 {
        term *= (x / 2.0 / f64::from(k)).powi(2);
        sum += term;
    }
    sum
}
