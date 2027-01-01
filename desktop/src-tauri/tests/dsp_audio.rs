//! DSP helpers: sample conversion, clipping, down-mixing, interleaving, level metering and the streaming
//! resampler (ratios, block-size independence, drift, odd block sizes, non-finite input).

use desktop_lib::audio::dsp::{self, Resampler, TimedResampler, in_rate};
use desktop_lib::audio::timeline::Timeline;

fn sine(rate: u32, freq: f32, amplitude: f32, frames: usize) -> Vec<f32> {
    (0..frames)
        .map(|n| amplitude * (2.0 * std::f32::consts::PI * freq * n as f32 / rate as f32).sin())
        .collect()
}

/// Runs `input` through a fresh resampler in blocks whose sizes cycle through `sizes`.
fn resample_in_blocks(
    input_rate: u32,
    output_rate: u32,
    input: &[f32],
    sizes: &[usize],
) -> Vec<f32> {
    let mut resampler = Resampler::new(input_rate, output_rate);
    let mut out = Vec::new();
    let (mut pos, mut i) = (0, 0);
    while pos < input.len() {
        let end = (pos + sizes[i % sizes.len()]).min(input.len());
        out.extend(resampler.process(&input[pos..end]));
        pos = end;
        i += 1;
    }
    out.extend(resampler.finish());
    out
}

/// Frequency estimate from the number of rising zero crossings after the start-up transient.
fn estimated_frequency(samples: &[f32], rate: u32) -> f32 {
    let body = &samples[samples.len() / 10..];
    let crossings = body
        .windows(2)
        .filter(|w| w[0] < 0.0 && w[1] >= 0.0)
        .count();
    crossings as f32 * rate as f32 / body.len() as f32
}

// ---- Sample conversion and clipping ----------------------------------------------------------------------------

#[test]
fn full_scale_and_mid_scale_samples_convert_exactly() {
    assert_eq!(dsp::f32_to_i16(0.0), 0);
    assert_eq!(dsp::f32_to_i16(-0.0), 0);
    assert_eq!(dsp::f32_to_i16(1.0), 32_767);
    assert_eq!(dsp::f32_to_i16(-1.0), -32_768);
    assert_eq!(dsp::f32_to_i16(0.5), 16_384);
    assert_eq!(dsp::f32_to_i16(-0.5), -16_384);
    assert_eq!(dsp::f32_to_i16(0.25), 8_192);
}

#[test]
fn out_of_range_samples_are_clipped_not_wrapped() {
    for loud in [1.0001f32, 1.5, 2.0, 100.0, 1.0e9, f32::MAX, f32::INFINITY] {
        assert_eq!(dsp::f32_to_i16(loud), i16::MAX, "{loud}");
        assert_eq!(dsp::f32_to_i16(-loud), i16::MIN, "-{loud}");
    }
}

#[test]
fn nan_and_denormals_become_silence_without_panicking() {
    assert_eq!(dsp::f32_to_i16(f32::NAN), 0);
    assert_eq!(dsp::f32_to_i16(-f32::NAN), 0);
    assert_eq!(dsp::f32_to_i16(f32::MIN_POSITIVE / 2.0), 0);
    assert_eq!(dsp::f32_to_i16(1.0e-9), 0);
}

#[test]
fn conversion_is_monotonic_and_nearly_symmetric() {
    let mut previous = i16::MIN;
    for step in -15_000i32..=15_000 {
        let x = step as f32 / 10_000.0;
        let y = dsp::f32_to_i16(x);
        assert!(y >= previous, "not monotonic at {x}: {previous} then {y}");
        previous = y;
        let mirrored = dsp::f32_to_i16(-x);
        assert!(
            (i32::from(y) + i32::from(mirrored)).abs() <= 1,
            "asymmetry at {x}: {y} vs {mirrored}"
        );
    }
}

#[test]
fn quantisation_error_stays_within_one_and_a_half_steps() {
    for n in 0..2_000 {
        let x = (n as f32 * 0.7137).sin() * 0.999;
        let back = f32::from(dsp::f32_to_i16(x)) / 32_768.0;
        assert!((back - x).abs() <= 1.5 / 32_768.0 + 1e-6, "{x} -> {back}");
    }
}

// ---- Mixing helpers --------------------------------------------------------------------------------------------

#[test]
fn downmix_handles_stereo_surround_and_odd_frame_counts() {
    assert_eq!(
        dsp::downmix_to_mono(&[1.0, 3.0, 2.0, 4.0], 2),
        vec![2.0, 3.0]
    );
    assert_eq!(
        dsp::downmix_to_mono(&[1.0, 2.0, 3.0, 4.0, 5.0, 6.0], 3),
        vec![2.0, 5.0]
    );
    assert_eq!(
        dsp::downmix_to_mono(&[1.0, 2.0, 3.0, 4.0, 5.0, 6.0], 6),
        vec![3.5]
    );
    // A trailing partial frame (5 samples at 2 channels) is dropped rather than read out of bounds.
    assert_eq!(
        dsp::downmix_to_mono(&[1.0, 3.0, 2.0, 4.0, 9.0], 2),
        vec![2.0, 3.0]
    );
    assert_eq!(dsp::downmix_to_mono(&[7.0], 2), Vec::<f32>::new());
    assert_eq!(dsp::downmix_to_mono(&[], 2), Vec::<f32>::new());
}

#[test]
fn downmix_with_one_or_zero_channels_returns_the_input_unchanged() {
    assert_eq!(
        dsp::downmix_to_mono(&[0.1, 0.2, 0.3], 1),
        vec![0.1, 0.2, 0.3]
    );
    assert_eq!(
        dsp::downmix_to_mono(&[0.1, 0.2, 0.3], 0),
        vec![0.1, 0.2, 0.3]
    );
}

#[test]
fn downmix_keeps_opposite_phase_channels_silent() {
    let left = sine(16_000, 440.0, 0.5, 1_000);
    let right: Vec<f32> = left.iter().map(|s| -s).collect();
    let mono = dsp::downmix_to_mono(&dsp::interleave(&left, &right), 2);
    assert_eq!(mono.len(), 1_000);
    assert!(mono.iter().all(|s| s.abs() < 1e-6));
}

#[test]
fn interleave_alternates_left_and_right_and_pads_the_shorter_side() {
    assert_eq!(
        dsp::interleave(&[1.0, 2.0, 3.0], &[10.0, 20.0, 30.0]),
        vec![1.0, 10.0, 2.0, 20.0, 3.0, 30.0]
    );
    assert_eq!(
        dsp::interleave(&[1.0], &[10.0, 20.0, 30.0]),
        vec![1.0, 10.0, 0.0, 20.0, 0.0, 30.0]
    );
    assert_eq!(
        dsp::interleave(&[1.0, 2.0, 3.0], &[10.0]),
        vec![1.0, 10.0, 2.0, 0.0, 3.0, 0.0]
    );
    assert_eq!(dsp::interleave(&[], &[5.0]), vec![0.0, 5.0]);
    assert_eq!(dsp::interleave(&[], &[]), Vec::<f32>::new());
}

#[test]
fn pad_to_equal_extends_whichever_side_is_shorter() {
    let (mut a, mut b) = (vec![1.0, 2.0, 3.0], vec![9.0]);
    dsp::pad_to_equal(&mut a, &mut b);
    assert_eq!(
        (a.clone(), b.clone()),
        (vec![1.0, 2.0, 3.0], vec![9.0, 0.0, 0.0])
    );
    dsp::pad_to_equal(&mut a, &mut b);
    assert_eq!(a.len(), b.len());
    let (mut e1, mut e2): (Vec<f32>, Vec<f32>) = (vec![], vec![]);
    dsp::pad_to_equal(&mut e1, &mut e2);
    assert!(e1.is_empty() && e2.is_empty());
}

#[test]
fn interleaving_then_downmixing_averages_the_two_channels() {
    let (a, b) = (sine(16_000, 300.0, 0.4, 800), sine(16_000, 700.0, 0.2, 800));
    let mono = dsp::downmix_to_mono(&dsp::interleave(&a, &b), 2);
    for n in 0..800 {
        assert!((mono[n] - (a[n] + b[n]) / 2.0).abs() < 1e-6);
    }
}

// ---- Level metering and silence --------------------------------------------------------------------------------

#[test]
fn rms_of_known_signals() {
    assert_eq!(dsp::rms(&[]), 0.0);
    assert_eq!(dsp::rms(&[0.0; 4_096]), 0.0);
    assert!((dsp::rms(&[0.25; 100]) - 0.25).abs() < 1e-6);
    assert!((dsp::rms(&[-0.25; 100]) - 0.25).abs() < 1e-6);
    let tone = sine(16_000, 440.0, 0.5, 16_000);
    assert!((dsp::rms(&tone) - 0.5 / std::f32::consts::SQRT_2).abs() < 1e-3);
    assert!(dsp::rms(&[1.0e-20; 10]).is_finite());
}

#[test]
fn rms_stays_accurate_over_a_long_buffer() {
    let one_minute = vec![0.5f32; 16_000 * 60];
    assert!((dsp::rms(&one_minute) - 0.5).abs() < 1e-3);
}

#[test]
fn a_non_finite_sample_does_not_panic_the_meter() {
    assert!(dsp::rms(&[0.1, f32::NAN, 0.1]).is_nan());
    assert!(dsp::rms(&[0.1, f32::INFINITY]).is_infinite());
}

// ---- Resampler -------------------------------------------------------------------------------------------------

#[test]
fn equal_rates_pass_samples_through_untouched() {
    let mut r = Resampler::new(16_000, 16_000);
    assert!(r.is_passthrough());
    let input = vec![0.1, -0.2, f32::NAN, 0.4];
    let out = r.process(&input);
    assert_eq!(out.len(), 4);
    assert_eq!(out[0], 0.1);
    assert!(out[2].is_nan());
    assert!(!Resampler::new(48_000, 16_000).is_passthrough());
    assert!(!Resampler::new(16_001, 16_000).is_passthrough());
}

#[test]
fn output_length_follows_the_rate_ratio_for_common_device_rates() {
    let block_sizes = [480, 441, 1, 7, 1_023, 4_096, 3, 160];
    for (input_rate, output_rate) in [
        (48_000, 16_000),
        (44_100, 16_000),
        (32_000, 16_000),
        (24_000, 16_000),
        (22_050, 16_000),
        (11_025, 16_000),
        (8_000, 16_000),
        (96_000, 16_000),
        (192_000, 16_000),
        (16_000, 48_000),
    ] {
        let frames = input_rate as usize * 2;
        let input = sine(input_rate, 440.0, 0.5, frames);
        let out = resample_in_blocks(input_rate, output_rate, &input, &block_sizes);
        let expected = frames as f64 * output_rate as f64 / input_rate as f64;
        // The first output sits one input sample into the stream, so an upsampler is up to one input period short.
        let allowed = (output_rate as f64 / input_rate as f64).ceil() + 2.0;
        assert!(
            (out.len() as f64 - expected).abs() <= allowed,
            "{input_rate} -> {output_rate}: {} samples, expected about {expected}",
            out.len()
        );
        assert!(
            out.iter().all(|s| s.is_finite() && s.abs() <= 0.5 + 1e-3),
            "{input_rate} -> {output_rate}: sample out of range"
        );
    }
}

#[test]
fn a_tone_keeps_its_pitch_through_every_ratio() {
    for (input_rate, output_rate) in [
        (48_000, 16_000),
        (44_100, 16_000),
        (8_000, 16_000),
        (16_000, 48_000),
    ] {
        let input = sine(input_rate, 440.0, 0.5, input_rate as usize * 2);
        let out = resample_in_blocks(input_rate, output_rate, &input, &[512]);
        let hz = estimated_frequency(&out, output_rate);
        assert!(
            (hz - 440.0).abs() < 8.0,
            "{input_rate} -> {output_rate}: measured {hz} Hz"
        );
    }
}

#[test]
fn a_tone_below_the_cutoff_keeps_almost_all_of_its_level() {
    let input = sine(48_000, 1_000.0, 0.5, 48_000);
    let out = resample_in_blocks(48_000, 16_000, &input, &[480]);
    let level = dsp::rms(&out[1_000..]);
    let expected = 0.5 / std::f32::consts::SQRT_2;
    assert!(
        level > expected * 0.9 && level < expected * 1.02,
        "level {level}, expected about {expected}"
    );
}

#[test]
fn block_boundaries_do_not_change_the_result() {
    let input = sine(44_100, 523.0, 0.4, 44_100);
    let whole = resample_in_blocks(44_100, 16_000, &input, &[input.len()]);
    for sizes in [
        vec![1usize],
        vec![7],
        vec![441],
        vec![1_000, 3, 77],
        vec![4_096],
    ] {
        let chunked = resample_in_blocks(44_100, 16_000, &input, &sizes);
        assert!(
            (chunked.len() as i64 - whole.len() as i64).abs() <= 1,
            "block sizes {sizes:?}: {} vs {}",
            chunked.len(),
            whole.len()
        );
        let worst = whole
            .iter()
            .zip(&chunked)
            .map(|(a, b)| (a - b).abs())
            .fold(0.0f32, f32::max);
        assert!(worst < 1e-3, "block sizes {sizes:?} differ by {worst}");
    }
}

#[test]
fn long_streams_do_not_drift_against_the_ideal_ratio() {
    // 30 s of 44.1 kHz audio in 10 ms blocks: the fractional read position must not accumulate an error.
    let input = vec![0.1f32; 44_100 * 30];
    let out = resample_in_blocks(44_100, 16_000, &input, &[441]);
    assert!(
        (out.len() as i64 - 480_000).abs() <= 2,
        "{} samples",
        out.len()
    );
}

#[test]
fn constant_input_settles_to_the_same_constant() {
    for (input_rate, output_rate) in [(48_000, 16_000), (8_000, 16_000), (44_100, 16_000)] {
        let out = resample_in_blocks(
            input_rate,
            output_rate,
            &vec![0.5; input_rate as usize],
            &[256],
        );
        assert!(
            out[out.len() / 2..].iter().all(|s| (s - 0.5).abs() < 1e-3),
            "{input_rate} -> {output_rate}"
        );
    }
}

#[test]
fn a_step_does_not_overshoot() {
    let out = resample_in_blocks(48_000, 16_000, &vec![1.0; 4_800], &[480]);
    assert!(
        out.windows(2).all(|w| w[1] >= w[0] - 1e-6),
        "step response must be monotonic"
    );
    assert!(out.iter().all(|s| *s <= 1.0 + 1e-6));
}

#[test]
fn silence_stays_silent() {
    let out = resample_in_blocks(48_000, 16_000, &[0.0; 9_600], &[333]);
    assert!(
        (out.len() as i64 - 3_200).abs() <= 2,
        "{} samples",
        out.len()
    );
    assert!(out.iter().all(|s| *s == 0.0));
}

#[test]
fn empty_and_single_sample_blocks_are_accepted() {
    let mut r = Resampler::new(48_000, 16_000);
    assert!(r.process(&[]).is_empty());
    let mut total = 0;
    for _ in 0..4_800 {
        total += r.process(&[0.25]).len();
        total += r.process(&[]).len();
    }
    total += r.finish().len();
    assert!((total as i64 - 1_600).abs() <= 1, "{total}");
}

#[test]
fn the_resampler_recovers_after_a_non_finite_sample() {
    // One bad sample from a driver must not turn the rest of the stream into NaN (which would be written as silence).
    let mut r = Resampler::new(48_000, 16_000);
    r.process(&[0.1; 480]);
    r.process(&[f32::NAN]);
    let mut tail = Vec::new();
    for _ in 0..20 {
        tail.extend(r.process(&[0.2; 480]));
    }
    let last = &tail[tail.len() - 100..];
    assert!(
        last.iter().all(|s| s.is_finite()),
        "output is still non-finite 9600 samples after the glitch"
    );
}

#[test]
fn a_device_rate_of_0_ends_and_takes_the_sound_as_it_is() {
    assert_eq!(Resampler::new(0, 16_000).process(&[0.1, 0.2]), [0.1, 0.2]);
}

/// How loud a tone at full level comes out of the conversion to 16 kHz, in dB, away from its ends.
fn comes_out_at(rate: u32, freq: f32) -> f32 {
    // Made exactly: a tone counted in f32 has a noise of its own at -55 dB.
    let tone: Vec<f32> = (0..rate).map(|n| (std::f64::consts::TAU * f64::from(freq) * f64::from(n) / f64::from(rate)).sin() as f32).collect();
    let out = in_rate(&tone, rate, 16_000);
    20.0 * (dsp::rms(&out[400..15_600]).max(1e-9) * std::f32::consts::SQRT_2).log10()
}

#[test]
fn what_lies_above_8_khz_does_not_fold_into_the_words_and_speech_keeps_its_sound() {
    for rate in [22_050, 24_000, 32_000, 44_100, 48_000, 88_200, 96_000, 192_000] {
        for freq in [100.0, 1_000.0, 3_000.0, 5_000.0, 6_500.0, 7_000.0] {
            let db = comes_out_at(rate, freq);
            assert!(db.abs() < 0.1, "{freq} Hz at {rate}: {db:.2} dB");
        }
        for freq in [8_200.0, 9_500.0, 11_000.0, 13_000.0, 15_000.0, 20_000.0, 23_000.0] {
            let db = comes_out_at(rate, freq);
            assert!(freq > rate as f32 / 2.0 || db < -70.0, "{freq} Hz at {rate}: {db:.1} dB");
        }
    }
}

#[test]
fn the_size_of_the_packets_changes_no_sample_and_the_piece_is_as_long_as_it_was() {
    for rate in [8_000, 22_050, 44_100, 48_000, 96_000, 47_999] {
        let input: Vec<f32> = sine(rate, 300.0, 0.3, rate as usize).iter().zip(sine(rate, 3_100.0, 0.3, rate as usize)).map(|(a, b)| a + b).collect();
        let whole = in_rate(&input, rate, 16_000);
        assert_eq!(whole.len(), 16_000, "{rate}");
        for sizes in [vec![1usize], vec![7, 512, 3], vec![480], vec![4_096]] {
            assert!(resample_in_blocks(rate, 16_000, &input, &sizes) == whole, "{rate} in packets of {sizes:?}");
        }
    }
}

#[test]
fn every_new_sample_stands_at_its_own_moment_up_to_both_ends() {
    for rate in [8_000, 44_100, 48_000, 96_000] {
        // Loud for its first and its last 5 ms only.
        let (frames, loud) = (rate as usize / 2, rate as usize / 200);
        let mut input = sine(rate, 1_000.0, 0.8, frames);
        input[loud..frames - loud].fill(0.0);
        let out = in_rate(&input, rate, 16_000);
        let want: Vec<f32> = (0..8_000).map(|n| if (80..7_920).contains(&n) { 0.0 } else { 0.8 * (std::f32::consts::TAU * n as f32 / 16.0).sin() }).collect();
        for part in [0..64, 120..7_880, 7_936..8_000] {
            let away = out[part.clone()].iter().zip(&want[part.clone()]).map(|(a, b)| (a - b).abs()).fold(0.0f32, f32::max);
            assert!(away < 0.1, "{rate}, {part:?}: {away}");
        }
    }
}

#[test]
fn a_step_in_the_middle_rings_for_a_moment_and_by_a_tenth_at_most() {
    let input: Vec<f32> = (0..9_600).map(|n| if n < 4_800 { 0.0 } else { 0.5 }).collect();
    let out = in_rate(&input, 48_000, 16_000);
    assert!(out.iter().all(|s| (-0.05..=0.55).contains(s)));
    assert!(out[..1_600 - 33].iter().all(|s| s.abs() < 1e-3) && out[1_600 + 33..].iter().all(|s| (s - 0.5).abs() < 1e-3), "2 ms on either side");
}

// ---- One side of a recording, packet by packet -----------------------------------------------------------------

const T0: u64 = 5_000_000_000_000;

/// The pieces of `sound` given in packets of `packet` frames from [`T0`] on, and what is left at the end.
fn in_packets(side: &mut TimedResampler, sound: &[f32], rate: u32, packet: usize, moved_ns: impl Fn(usize) -> i64) -> Vec<(u64, Vec<f32>)> {
    let at = |k: usize| (T0 + (k * packet) as u64 * 1_000_000_000 / u64::from(rate)).saturating_add_signed(moved_ns(k));
    let mut pieces: Vec<_> = sound.chunks(packet).enumerate().flat_map(|(k, part)| side.packet(part, at(k))).collect();
    pieces.extend(side.end());
    pieces
}

fn joined(pieces: &[(u64, Vec<f32>)]) -> Vec<f32> {
    pieces.iter().flat_map(|(_, samples)| samples.iter().copied()).collect()
}

#[test]
fn each_piece_has_the_time_of_its_own_first_sample_and_nothing_is_lost_at_the_end() {
    for (rate, packet) in [(48_000, 512), (44_100, 512), (24_000, 240), (16_000, 160), (96_000, 1_024), (48_000, 7), (8_000, 1)] {
        let sound = sine(rate, 440.0, 0.5, rate as usize);
        let mut side = TimedResampler::new(rate, 16_000);
        let pieces = in_packets(&mut side, &sound, rate, packet, |_| 0);
        assert_eq!(pieces[0].0, T0, "{rate}: the first sound has the first packet's time");
        let mut end = T0;
        for (begins, samples) in &pieces {
            assert!(begins.abs_diff(end) < 62_500 + 1_000, "{rate} in packets of {packet}: {begins} after {end}");
            end = begins + samples.len() as u64 * 62_500;
        }
        assert!(end.abs_diff(T0 + 1_000_000_000) < 62_500 + 1_000, "{rate}: it ends with the last packet");
        assert!(joined(&pieces) == in_rate(&sound, rate, 16_000), "{rate} in packets of {packet}");
        assert!(side.end().is_none(), "once");
    }
}

#[test]
fn packets_that_come_a_little_early_or_late_go_on_and_missing_sound_is_a_hole_between_two_pieces() {
    let (a, b) = (sine(48_000, 440.0, 0.5, 4_800), sine(48_000, 1_000.0, 0.5, 4_800));
    // A clock that trembles: 5.2 ms from packet to packet, and never more than 2.6 ms away from where the sound stands. One sound all the same.
    let trembling = |k: usize| if k == 0 { 0 } else if k.is_multiple_of(2) { 2_600_000 } else { -2_600_000 };
    let pieces = in_packets(&mut TimedResampler::new(48_000, 16_000), &a, 48_000, 480, trembling);
    assert!(joined(&pieces) == in_rate(&a, 48_000, 16_000));
    // One that runs 300 parts in a million fast stands 5 ms beside it after 17 s, as for the recorder: one new beginning, and no sample goes.
    let long = sine(48_000, 440.0, 0.5, 48_000 * 20);
    let pieces = in_packets(&mut TimedResampler::new(48_000, 16_000), &long, 48_000, 480, |k| k as i64 * 3_000);
    assert!((320_000..=320_001).contains(&joined(&pieces).len()), "{}", joined(&pieces).len());
    assert_eq!(pieces.len(), 2_000 + 2, "one new beginning, and the end");
    // 200 ms are missing: what was held back stands before the hole, at its own time, and neither sound rings into the other.
    let mut side = TimedResampler::new(48_000, 16_000);
    let mut pieces = side.packet(&a, T0);
    pieces.extend(side.packet(&b, T0 + 300_000_000));
    pieces.extend(side.end());
    assert_eq!(pieces.len(), 4);
    assert_eq!(pieces[1].0 + pieces[1].1.len() as u64 * 62_500, T0 + 100_000_000);
    assert_eq!(pieces[2].0, T0 + 300_000_000);
    assert!(joined(&pieces[..2]) == in_rate(&a, 48_000, 16_000) && joined(&pieces[2..]) == in_rate(&b, 48_000, 16_000));
}

#[test]
fn a_clock_that_trembles_within_the_recorder_s_own_limit_makes_it_cut_and_pad_nothing() {
    let sound = sine(48_000, 440.0, 0.5, 48_000 * 20);
    for away_ns in [1_000_000, 2_600_000, 4_000_000, 4_800_000] {
        let trembling = |k: usize| if k == 0 { 0 } else if k.is_multiple_of(2) { away_ns } else { -away_ns };
        let pieces = in_packets(&mut TimedResampler::new(48_000, 16_000), &sound, 48_000, 512, trembling);
        let mut file = Timeline::new(16_000);
        for (begins, samples) in &pieces {
            let placed = file.place(T0, Some(*begins), samples.len());
            assert_eq!((placed.pad, placed.skip), (0, 0), "{away_ns} ns beside its time");
        }
        assert_eq!(file.cursor(), 320_000);
    }
}
