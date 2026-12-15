//! The Ogg Opus upload file (STO-E): its pages and headers checked byte by byte (RFC 3533, RFC 7845), its audio
//! decoded with libopus' own decoder, and mocked captures run through the recorder.

mod common;

use std::path::Path;

use desktop_lib::audio::mock::MockSource;
use desktop_lib::audio::opus::{CALL_BITS_PER_CHANNEL, decode_ogg_opus_mono, decode_ogg_opus_mono_into, encode_opus, is_ogg_opus, playable_flac};
use desktop_lib::audio::recorder::{Recorder, RecordingOutput, encode_upload, opus_marker};
use desktop_lib::audio::types::{AudioChunk, Channel, TARGET_RATE};
use desktop_lib::audio::writer::{encode_stereo_flac, read_mono_i16};
use unsafe_libopus::{OPUS_OK, opus_decode, opus_decoder_create, opus_decoder_destroy};

struct Page {
    flags: u8,
    granule: u64,
    sequence: u32,
    packets: Vec<Vec<u8>>,
}

/// Every page of an Ogg file, each with a checked CRC. Packets here never span pages.
fn pages(bytes: &[u8]) -> Vec<Page> {
    let mut at = 0;
    let mut out = Vec::new();
    while at < bytes.len() {
        assert_eq!(&bytes[at..at + 4], b"OggS", "page {} starts with the capture pattern", out.len());
        assert_eq!(bytes[at + 4], 0, "stream structure version 0");
        let count = bytes[at + 26] as usize;
        let lacing = &bytes[at + 27..at + 27 + count];
        let body: usize = lacing.iter().map(|&l| l as usize).sum();
        let end = at + 27 + count + body;
        let mut page = bytes[at..end].to_vec();
        let crc = u32::from_le_bytes(page[22..26].try_into().unwrap());
        page[22..26].copy_from_slice(&[0; 4]);
        assert_eq!(crc, crc32(&page), "page {} CRC", out.len());
        let mut packets = Vec::new();
        let mut packet = Vec::new();
        let mut offset = at + 27 + count;
        for &l in lacing {
            packet.extend_from_slice(&bytes[offset..offset + l as usize]);
            offset += l as usize;
            if l < 255 {
                packets.push(std::mem::take(&mut packet));
            }
        }
        assert!(packet.is_empty(), "no packet continues on the next page");
        out.push(Page {
            flags: bytes[at + 5],
            granule: u64::from_le_bytes(bytes[at + 6..at + 14].try_into().unwrap()),
            sequence: u32::from_le_bytes(bytes[at + 18..at + 22].try_into().unwrap()),
            packets,
        });
        at = end;
    }
    out
}

/// Ogg's CRC, written out independently of the app's (table-free, MSB first).
fn crc32(bytes: &[u8]) -> u32 {
    bytes.iter().fold(0u32, |mut crc, &b| {
        crc ^= u32::from(b) << 24;
        for _ in 0..8 {
            crc = if crc & 0x8000_0000 != 0 { (crc << 1) ^ 0x04c1_1db7 } else { crc << 1 };
        }
        crc
    })
}

struct Decoded {
    channels: usize,
    pre_skip: usize,
    input_rate: u32,
    family: u8,
    /// One vector per channel, 16 kHz, with the pre-skip and the end padding trimmed as a player does.
    audio: Vec<Vec<i16>>,
    pages: Vec<Page>,
}

fn decode(path: &Path) -> Decoded {
    let bytes = std::fs::read(path).unwrap();
    let pages = pages(&bytes);
    assert!(pages.len() >= 3, "head, tags and audio");
    assert_eq!(pages[0].flags, 0x02, "the first page begins the stream");
    assert_eq!(pages.last().unwrap().flags, 0x04, "the last page ends it");
    assert!(pages[1..pages.len() - 1].iter().all(|p| p.flags == 0));
    assert!(pages.iter().enumerate().all(|(n, p)| p.sequence == n as u32), "pages numbered in order");
    let head = &pages[0].packets[0];
    assert_eq!(pages[0].packets.len(), 1, "the ID header is alone on its page");
    assert_eq!(&head[..8], b"OpusHead");
    assert_eq!(head[8], 1, "version 1");
    let channels = head[9] as usize;
    let pre_skip = u16::from_le_bytes([head[10], head[11]]) as usize;
    let input_rate = u32::from_le_bytes(head[12..16].try_into().unwrap());
    assert_eq!(i16::from_le_bytes([head[16], head[17]]), 0, "no output gain");
    let family = head[18];
    assert_eq!(&pages[1].packets[0][..8], b"OpusTags");
    assert_eq!((pages[0].granule, pages[1].granule), (0, 0), "header pages have granule 0");

    let mut error = 0;
    let decoder = unsafe { opus_decoder_create(16_000, channels as i32, &mut error) };
    assert_eq!(error, OPUS_OK);
    let mut interleaved = Vec::new();
    let mut frame = vec![0i16; 5_760 * channels];
    for page in &pages[2..] {
        for packet in &page.packets {
            let n = unsafe { opus_decode(decoder, packet.as_ptr(), packet.len() as i32, frame.as_mut_ptr(), 5_760, 0) };
            assert!(n > 0, "the packet decodes ({n})");
            interleaved.extend_from_slice(&frame[..n as usize * channels]);
        }
    }
    unsafe { opus_decoder_destroy(decoder) };
    // Granules count 48 kHz samples; decoded here at 16 kHz.
    let end = pages.last().unwrap().granule as usize / 3;
    let start = pre_skip / 3;
    assert!(end * channels <= interleaved.len(), "the end granule is inside the decoded audio");
    let audio = (0..channels)
        .map(|c| interleaved[start * channels..end * channels].iter().skip(c).step_by(channels).copied().collect())
        .collect();
    Decoded { channels, pre_skip, input_rate, family, audio, pages }
}

fn rms(samples: &[i16]) -> f64 {
    if samples.is_empty() {
        return 0.0;
    }
    (samples.iter().map(|&s| f64::from(s) * f64::from(s)).sum::<f64>() / samples.len() as f64).sqrt()
}

fn rising_crossings(samples: &[i16]) -> usize {
    samples.windows(2).filter(|w| w[0] < 0 && w[1] >= 0).count()
}

fn hz(samples: &[i16]) -> f32 {
    rising_crossings(samples) as f32 / (samples.len() as f32 / TARGET_RATE as f32)
}

/// Speech-like: noise shaped by a 4 Hz syllable envelope with pauses, so VBR works as it would on a voice.
fn speechlike(seconds: usize, seed: u64) -> Vec<i16> {
    let noise = common::pseudo_random_bytes(seconds * TARGET_RATE as usize * 2, seed);
    noise
        .as_chunks::<2>()
        .0
        .iter()
        .enumerate()
        .map(|(n, b)| {
            let t = n as f32 / TARGET_RATE as f32;
            let envelope = (std::f32::consts::PI * 4.0 * t).sin().abs() * if (t as usize) % 5 == 4 { 0.0 } else { 1.0 };
            let voiced = (2.0 * std::f32::consts::PI * 140.0 * t).sin() * 0.6;
            let hiss = f32::from(i16::from_le_bytes(*b)) / 32_768.0 * 0.15;
            ((voiced + hiss) * envelope * 12_000.0) as i16
        })
        .collect()
}

fn record(dir: &Path, mono_system_only: bool, keep: impl Fn(&AudioChunk) -> bool) -> RecordingOutput {
    let mut recorder = Recorder::create(dir, mono_system_only).unwrap();
    for chunk in MockSource::default().chunks().into_iter().filter(|c| keep(c)) {
        recorder.push(chunk).unwrap();
    }
    recorder.finish().unwrap()
}

// ---- The recorder's upload file ------------------------------------------------------------------------------------

#[test]
fn a_mocked_call_uploads_a_stereo_ogg_opus_with_both_channels_in_place() {
    let dir = tempfile::tempdir().unwrap();
    let output = record(dir.path(), false, |_| true);
    assert_eq!(output.primary.file_name().unwrap(), "recording.ogg");
    assert_eq!(output.channels, 2);

    let mic = read_mono_i16(&output.mic_wav).unwrap();
    let system = read_mono_i16(&output.system_wav).unwrap();
    let decoded = decode(&output.primary);
    assert_eq!((decoded.channels, decoded.input_rate, decoded.family), (2, 16_000, 0), "stereo, 16 kHz in, family 0 as the phone's");
    assert_eq!(decoded.pre_skip, 312, "libopus' delay at 16 kHz (104 samples), in 48 kHz units");
    assert_eq!(decoded.audio[0].len(), mic.len(), "exactly as long as the recording");
    assert_eq!(output.duration_ms, mic.len() as u64 * 1_000 / 16_000);

    let (me, client) = (&decoded.audio[0], &decoded.audio[1]);
    assert!((hz(me) - 330.0).abs() < 4.0, "Me carries the 330 Hz tone, measured {}", hz(me));
    let after_gap = &client[26_000..];
    assert!((hz(after_gap) - 440.0).abs() < 6.0, "Client carries the 440 Hz tone, measured {}", hz(after_gap));
    // The mock stops the system channel between 1.0 s and 1.6 s: still silence after encoding.
    assert!(rms(&client[16_800..24_800]) < 30.0, "the gap stays silent ({})", rms(&client[16_800..24_800]));
    assert!(rms(&client[2_000..15_800]) > 1_000.0 && rms(&system[2_000..15_800]) > 1_000.0);
}

#[test]
fn each_side_stays_on_its_own_channel() {
    // Only the microphone is heard: nothing of it may leak into the Client channel, or the transcript would put the
    // person's words on the other side.
    let dir = tempfile::tempdir().unwrap();
    let output = record(dir.path(), false, |c| c.channel == Channel::Mic);
    let decoded = decode(&output.primary);
    let (me, client) = (&decoded.audio[0], &decoded.audio[1]);
    let leak_db = 20.0 * (rms(client).max(1.0) / rms(me)).log10();
    assert!(leak_db < -50.0, "Client channel {leak_db:.1} dB below Me");

    // And with speech-like sound on both sides, each side keeps its own.
    let path = dir.path().join("two.ogg");
    let (left, right) = (speechlike(6, 3), vec![0i16; 6 * TARGET_RATE as usize]);
    encode_opus(&[&left, &right], None, &path).unwrap();
    let decoded = decode(&path);
    let leak_db = 20.0 * (rms(&decoded.audio[1]).max(1.0) / rms(&decoded.audio[0])).log10();
    assert!(leak_db < -50.0, "silent right channel {leak_db:.1} dB below the left");
}

/// The strength of one frequency in a signal (Goertzel), as a fraction of full scale.
fn level_at(samples: &[i16], hz: f64) -> f64 {
    let w = 2.0 * std::f64::consts::PI * hz / f64::from(TARGET_RATE);
    let (mut s1, mut s2) = (0.0f64, 0.0f64);
    for &x in samples {
        let s0 = f64::from(x) / 32_768.0 + 2.0 * w.cos() * s1 - s2;
        s2 = s1;
        s1 = s0;
    }
    (s1 * s1 + s2 * s2 - 2.0 * w.cos() * s1 * s2).sqrt() * 2.0 / samples.len() as f64
}

#[test]
fn both_sides_talking_at_once_stay_apart() {
    // Me at 300 Hz and the client at 1,200 Hz, at the same time: each channel keeps its own and not the other's.
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("both.ogg");
    let tone = |hz: f64| -> Vec<i16> {
        (0..4 * TARGET_RATE as usize).map(|n| (0.4 * 32_767.0 * (2.0 * std::f64::consts::PI * hz * n as f64 / f64::from(TARGET_RATE)).sin()) as i16).collect()
    };
    let (me, client) = (tone(300.0), tone(1_200.0));
    encode_opus(&[&me, &client], None, &path).unwrap();
    let decoded = decode(&path);
    let (left, right) = (&decoded.audio[0][8_000..56_000], &decoded.audio[1][8_000..56_000]);
    let db = |a: f64, b: f64| 20.0 * (a.max(1e-9) / b).log10();
    let me_in_right = db(level_at(right, 300.0), level_at(left, 300.0));
    let client_in_left = db(level_at(left, 1_200.0), level_at(right, 1_200.0));
    assert!(me_in_right < -40.0, "Me heard on the client's side at {me_in_right:.1} dB");
    assert!(client_in_left < -40.0, "the client heard on my side at {client_in_left:.1} dB");
}

#[test]
fn a_microphone_voice_note_is_a_mono_ogg_opus_of_the_microphone() {
    let dir = tempfile::tempdir().unwrap();
    let mut recorder = Recorder::create_mono(dir.path(), Channel::Mic).unwrap();
    for chunk in MockSource::default().chunks().into_iter().filter(|c| c.channel == Channel::Mic) {
        recorder.push(chunk).unwrap();
    }
    let output = recorder.finish().unwrap();
    assert_eq!(output.channels, 1);
    assert_eq!(output.primary.file_name().unwrap(), "voice-note.ogg");
    let decoded = decode(&output.primary);
    assert_eq!((decoded.channels, decoded.input_rate), (1, 16_000));
    let mic = read_mono_i16(&output.mic_wav).unwrap();
    assert_eq!(decoded.audio[0].len(), mic.len());
    assert!((hz(&decoded.audio[0]) - 330.0).abs() < 4.0);
}

#[test]
fn a_system_audio_voice_note_is_a_mono_ogg_opus_of_the_system_channel() {
    let dir = tempfile::tempdir().unwrap();
    let output = record(dir.path(), true, |c| c.channel == Channel::System);
    assert_eq!(output.channels, 1);
    let decoded = decode(&output.primary);
    assert_eq!(decoded.channels, 1);
    assert_eq!(decoded.audio[0].len(), read_mono_i16(&output.system_wav).unwrap().len());
    assert!(rms(&decoded.audio[0][26_000..]) > 1_000.0);
}

#[test]
fn ending_a_recording_that_heard_nothing_does_not_panic() {
    let dir = tempfile::tempdir().unwrap();
    let recorder = Recorder::create(dir.path(), false).unwrap();
    let outcome = std::panic::catch_unwind(std::panic::AssertUnwindSafe(|| recorder.finish()));
    let result = outcome.expect("finishing an empty recording panicked");
    if let Ok(output) = result {
        assert_eq!(output.duration_ms, 0);
        let decoded = decode(&output.primary);
        assert!(decoded.audio[0].is_empty());
    }
}

// ---- Size --------------------------------------------------------------------------------------------------------

#[test]
fn a_call_is_far_smaller_than_flac() {
    let dir = tempfile::tempdir().unwrap();
    let seconds = 60;
    let (left, right) = (speechlike(seconds, 11), speechlike(seconds, 12));
    let ogg = dir.path().join("call.ogg");
    let flac = dir.path().join("call.flac");
    encode_opus(&[&left, &right], None, &ogg).unwrap();
    encode_stereo_flac(&left, &right, &flac).unwrap();
    let (ogg_bytes, flac_bytes) = (std::fs::metadata(&ogg).unwrap().len(), std::fs::metadata(&flac).unwrap().len());

    // VBR at CALL_BITS_PER_CHANNEL a side, plus the Ogg pages: within 15% of the target rate.
    let target = u64::from(CALL_BITS_PER_CHANNEL.unsigned_abs()) * 2 / 8 * seconds as u64;
    assert!(ogg_bytes < target * 115 / 100, "{ogg_bytes} bytes for {seconds} s, target {target}");
    assert!(ogg_bytes * 5 < flac_bytes, "Opus {ogg_bytes} bytes, FLAC {flac_bytes}");
    assert!(decode(&ogg).pages.len() >= seconds, "about a page a second");
}

#[test]
fn the_last_page_says_where_the_audio_ends() {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("note.ogg");
    let samples = speechlike(3, 5);
    encode_opus(&[&samples[..40_123]], None, &path).unwrap();
    let decoded = decode(&path);
    assert_eq!(decoded.pages.last().unwrap().granule, 312 + 40_123 * 3, "pre-skip plus the input, in 48 kHz units");
    assert_eq!(decoded.audio[0].len(), 40_123, "a player plays exactly the input's length");
}

#[test]
fn a_recording_of_exactly_fifty_frames_still_ends_on_a_page_with_audio() {
    // 50 frames of 20 ms is one full page. The encoder's lookahead (104 samples at 16 kHz) is flushed too, so this many
    // samples make exactly 50 packets: the page must not be written full and then followed by an empty last one.
    for pages in [1usize, 2] {
        let dir = tempfile::tempdir().unwrap();
        let path = dir.path().join("note.ogg");
        let samples = speechlike(3, 7);
        let length = pages * 50 * 320 - 104;
        encode_opus(&[&samples[..length]], None, &path).unwrap();
        let decoded = decode(&path);
        let audio_pages = &decoded.pages[2..];
        assert_eq!(audio_pages.iter().map(|p| p.packets.len()).sum::<usize>(), pages * 50, "{pages} page(s) of packets");
        assert!(audio_pages.iter().all(|p| !p.packets.is_empty()), "no page without a packet, the last one least of all");
        assert_eq!(decoded.pages.last().unwrap().granule, 312 + length as u64 * 3);
        assert_eq!(decoded.audio[0].len(), length);
    }
}

#[test]
fn loud_audio_at_the_highest_bitrate_keeps_every_page_within_255_segments() {
    // At 255 kbit/s a side a 20 ms stereo packet takes over 1,000 bytes: 50 of them would need far more than the 255
    // lacing values a page can list.
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("call.ogg");
    let noise: Vec<i16> = common::pseudo_random_bytes(2 * TARGET_RATE as usize * 2, 3).as_chunks::<2>().0.iter().map(|b| i16::from_le_bytes(*b)).collect();
    encode_opus(&[&noise, &noise.iter().rev().copied().collect::<Vec<_>>()], Some(255_000), &path).unwrap();
    let bytes = std::fs::read(&path).unwrap();
    let decoded = decode(&path);
    assert!(decoded.pages.len() > 4, "split over more pages than one a second");
    let mut at = 0;
    while at < bytes.len() {
        let count = bytes[at + 26] as usize;
        assert!(count <= 255);
        at += 27 + count + bytes[at + 27..at + 27 + count].iter().map(|&l| l as usize).sum::<usize>();
    }
    assert_eq!(decoded.audio[0].len(), noise.len());
}

// ---- The upload file and a crash -----------------------------------------------------------------------------------

fn channel_wavs(dir: &Path, seconds: usize) -> (std::path::PathBuf, std::path::PathBuf) {
    let spec = hound::WavSpec { channels: 1, sample_rate: TARGET_RATE, bits_per_sample: 16, sample_format: hound::SampleFormat::Int };
    let paths = (dir.join("mic.wav"), dir.join("system.wav"));
    for (n, path) in [&paths.0, &paths.1].into_iter().enumerate() {
        let mut w = hound::WavWriter::create(path, spec).unwrap();
        for s in speechlike(seconds, 20 + n as u64) {
            w.write_sample(s).unwrap();
        }
        w.finalize().unwrap();
    }
    paths
}

#[test]
fn the_upload_file_is_opus_and_leaves_no_marker() {
    let dir = tempfile::tempdir().unwrap();
    let (mic, system) = channel_wavs(dir.path(), 2);
    let primary = encode_upload(dir.path(), &[&mic, &system]).unwrap();
    assert_eq!(primary, dir.path().join("recording.ogg"));
    assert!(!opus_marker(dir.path(), "recording").exists(), "removed once it worked");
}

#[test]
fn an_opus_encoding_that_stopped_the_app_goes_straight_to_flac_next_time() {
    let dir = tempfile::tempdir().unwrap();
    let (mic, system) = channel_wavs(dir.path(), 2);
    std::fs::write(dir.path().join("recording.ogg"), b"OggS half written").unwrap();
    std::fs::write(opus_marker(dir.path(), "recording"), b"").unwrap();

    let primary = encode_upload(dir.path(), &[&mic, &system]).unwrap();

    assert_eq!(primary, dir.path().join("recording.flac"));
    assert!(!dir.path().join("recording.ogg").exists(), "the half-written Ogg is gone");
    assert_eq!(claxon::FlacReader::open(&primary).unwrap().streaminfo().channels, 2);
    // A voice note the same way.
    std::fs::write(opus_marker(dir.path(), "voice-note"), b"").unwrap();
    assert_eq!(encode_upload(dir.path(), &[&mic]).unwrap(), dir.path().join("voice-note.flac"));
}

#[test]
fn an_opus_encoding_that_fails_falls_back_to_flac() {
    let dir = tempfile::tempdir().unwrap();
    let (mic, system) = channel_wavs(dir.path(), 2);
    // Something in the way of the Ogg file: the encoder cannot write it.
    std::fs::create_dir(dir.path().join("recording.ogg")).unwrap();

    let primary = encode_upload(dir.path(), &[&mic, &system]).unwrap();

    assert_eq!(primary, dir.path().join("recording.flac"));
    let reader = claxon::FlacReader::open(&primary).unwrap();
    assert_eq!((reader.streaminfo().channels, reader.streaminfo().samples), (2, Some(2 * TARGET_RATE as u64)));
}

// ---- Playing it where the web view cannot ----------------------------------------------------------------------------

#[test]
fn the_apps_own_file_decodes_to_mono_of_exactly_its_length() {
    let dir = tempfile::tempdir().unwrap();
    let output = record(dir.path(), false, |_| true);
    let mono = decode_ogg_opus_mono(&std::fs::read(&output.primary).unwrap()).unwrap();
    let mic = read_mono_i16(&output.mic_wav).unwrap();
    assert_eq!(mono.len(), mic.len(), "the pre-skip and the end padding are trimmed");
    assert!(rms(&mono[2_000..15_000]) > 1_000.0, "both sides are heard");
}

#[test]
fn a_phone_style_48_khz_stereo_file_decodes_too() {
    // Made by ffmpeg's libopus at 48 kHz, as the phone (Android's encoder) and WhatsApp write them: a 330 Hz tone on the
    // left and 440 Hz on the right, 2 seconds.
    let bytes = std::fs::read(concat!(env!("CARGO_MANIFEST_DIR"), "/tests/fixtures/phone-like-48k-stereo.ogg")).unwrap();
    assert!(is_ogg_opus(&bytes));
    let mono = decode_ogg_opus_mono(&bytes).unwrap();
    assert!((mono.len() as i64 - 32_000).abs() < 200, "{} samples at 16 kHz", mono.len());
    assert!(rms(&mono[4_000..28_000]) > 1_000.0);
}

#[test]
fn the_playable_copy_is_a_flac_of_the_audio() {
    let dir = tempfile::tempdir().unwrap();
    let ogg = dir.path().join("note.ogg");
    let samples = speechlike(2, 9);
    encode_opus(&[&samples], None, &ogg).unwrap();
    let flac = dir.path().join("note.flac");
    playable_flac(&ogg, &flac).unwrap();
    let reader = claxon::FlacReader::open(&flac).unwrap();
    assert_eq!((reader.streaminfo().channels, reader.streaminfo().sample_rate), (1, 16_000));
    assert_eq!(reader.streaminfo().samples, Some(samples.len() as u64));

    // Streamed: handed over a page at a time, never as one buffer, and the same samples as decoding it whole.
    let mut pieces = 0;
    let mut streamed = Vec::new();
    let total = decode_ogg_opus_mono_into(std::fs::File::open(&ogg).unwrap(), |s| {
        pieces += 1;
        streamed.extend_from_slice(s);
        Ok(())
    })
    .unwrap();
    assert_eq!(total, samples.len() as u64);
    assert!(pieces > 1, "{pieces} piece(s)");
    assert_eq!(streamed, decode_ogg_opus_mono(&std::fs::read(&ogg).unwrap()).unwrap());
    assert!(!dir.path().join("note.decoding.wav").exists(), "the WAV between the two is removed");

    // Anything else is refused, not turned into noise.
    assert!(playable_flac(&flac, &dir.path().join("again.flac")).is_err());
    assert!(decode_ogg_opus_mono(b"OggS but nothing else").is_err());
}
