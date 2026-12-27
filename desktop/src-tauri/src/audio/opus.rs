//! The upload file as Ogg Opus (STO-E, docs/PLAN_STORAGE.md §2 "make storage go further"): the same recording in a
//! fraction of the space FLAC takes, read by every transcription engine the server uses and played by the phone,
//! the browsers and the app's own player (the phone has uploaded Ogg Opus since v1.0). Where the system's web view
//! cannot play Ogg (WebKit before macOS 15.4), the app decodes it for the player: [`playable_flac`].
//!
//! - Encoder: libopus 1.3.1 as pure Rust (`unsafe-libopus`), so building the app needs no C compiler or CMake.
//! - Layout: RFC 7845. A call is one coupled stereo stream (channel mapping family 0, as the phone writes it): left =
//!   the microphone ("Me"), right = the system audio ("Client"). A voice note is mono.
//! - 16 kHz input, 20 ms frames, VBR, tuned for voice: [`CALL_BITS_PER_CHANNEL`] for each channel.
//! - Streamed from the channel WAVs one frame at a time, so memory stays flat however long the recording is.

use std::fs::File;
use std::io::{BufReader, BufWriter, Read, Seek, SeekFrom, Write};
use std::path::Path;

use unsafe_libopus::{
    OPUS_APPLICATION_VOIP, OPUS_GET_LOOKAHEAD_REQUEST, OPUS_OK, OPUS_SET_BITRATE_REQUEST, OPUS_SET_COMPLEXITY_REQUEST,
    OPUS_SET_PHASE_INVERSION_DISABLED_REQUEST, OPUS_SET_SIGNAL_REQUEST, OPUS_SET_VBR_REQUEST, OPUS_SIGNAL_VOICE,
    OpusMSDecoder, OpusMSEncoder, opus_multistream_decode, opus_multistream_decoder_create, opus_multistream_decoder_destroy,
    opus_multistream_encode, opus_multistream_encoder_create, opus_multistream_encoder_ctl, opus_multistream_encoder_destroy,
};

use super::types::TARGET_RATE;

/// Opus bitrate for each channel, the phone's default too. At 32 kbit/s a side, Urdu and English scored the same as
/// lossless FLAC on the accuracy check (tools/audio-eval); 24 kbit/s lost words on calls.
pub const CALL_BITS_PER_CHANNEL: i32 = 32_000;

/// 20 ms at 16 kHz.
const FRAME: usize = TARGET_RATE as usize / 50;
/// Ogg granule positions count 48 kHz samples whatever the input rate (RFC 7845 §4).
const GRANULE_PER_SAMPLE: u64 = 48_000 / TARGET_RATE as u64;
/// The largest packet libopus is asked for (its documentation's recommendation).
const MAX_PACKET: usize = 4_000;
/// Packets per Ogg page: one second of audio, so the page headers cost well under 1 kbit/s.
const PACKETS_PER_PAGE: usize = 50;
/// The longest packet read back (an Opus packet is at most a few kB, the comment header a little more): a file whose
/// packet goes on past it is damaged, and is refused instead of filling memory.
const MAX_OGG_PACKET: usize = 256 * 1024;
const VENDOR: &str = "EchoLedger";

type Samples<'a> = Box<dyn Iterator<Item = Result<i16, String>> + 'a>;

/// Stereo Ogg Opus straight from the two channel WAVs (left = `left`), frame by frame.
pub fn encode_stereo_opus_from_wavs(left: &Path, right: &Path, out: &Path) -> Result<(), String> {
    encode_streaming(vec![wav_samples(left)?, wav_samples(right)?], CALL_BITS_PER_CHANNEL, out)
}

/// Mono Ogg Opus straight from one channel WAV.
pub fn encode_mono_opus_from_wav(wav: &Path, out: &Path) -> Result<(), String> {
    encode_streaming(vec![wav_samples(wav)?], CALL_BITS_PER_CHANNEL, out)
}

/// Ogg Opus from samples in memory, at [`CALL_BITS_PER_CHANNEL`] or the given bitrate per channel (one slice per
/// channel, 16 kHz). Used by the tests and the accuracy check.
pub fn encode_opus(channels: &[&[i16]], bits_per_channel: Option<i32>, out: &Path) -> Result<(), String> {
    let sources = channels.iter().map(|c| Box::new(c.iter().map(|&s| Ok(s))) as Samples<'_>).collect();
    encode_streaming(sources, bits_per_channel.unwrap_or(CALL_BITS_PER_CHANNEL), out)
}

fn wav_samples(path: &Path) -> Result<Samples<'static>, String> {
    let reader = hound::WavReader::open(path).map_err(|e| e.to_string())?;
    Ok(Box::new(reader.into_samples::<i16>().map(|s| s.map_err(|e| e.to_string()))))
}

/// libopus' multistream encoder, freed on drop. One stream: coupled for two channels, plain for one.
struct Encoder(*mut OpusMSEncoder);

impl Encoder {
    fn new(channels: usize, bits_per_channel: i32) -> Result<Self, String> {
        let count = i32::try_from(channels).map_err(|e| e.to_string())?;
        let mapping: [u8; 2] = [0, 1];
        let coupled = i32::from(channels == 2);
        let mut error = 0;
        // SAFETY: `mapping` holds `channels` (1 or 2) entries and outlives the call; `error` is a valid out pointer.
        let raw = unsafe {
            opus_multistream_encoder_create(TARGET_RATE as i32, count, 1, coupled, mapping.as_ptr(), OPUS_APPLICATION_VOIP, &mut error)
        };
        if raw.is_null() || error != OPUS_OK {
            return Err(format!("the Opus encoder could not start (error {error})"));
        }
        let encoder = Self(raw);
        encoder.set(OPUS_SET_BITRATE_REQUEST, bits_per_channel * count)?;
        encoder.set(OPUS_SET_VBR_REQUEST, 1)?;
        encoder.set(OPUS_SET_SIGNAL_REQUEST, OPUS_SIGNAL_VOICE)?;
        encoder.set(OPUS_SET_COMPLEXITY_REQUEST, 10)?;
        // Each side of a call is one person: phase tricks between the channels would only blur them.
        if channels == 2 {
            encoder.set(OPUS_SET_PHASE_INVERSION_DISABLED_REQUEST, 1)?;
        }
        Ok(encoder)
    }

    fn set(&self, request: i32, value: i32) -> Result<(), String> {
        // SAFETY: `self.0` is a live encoder; every request used here takes one i32 argument.
        let result = unsafe { opus_multistream_encoder_ctl!(self.0, request, value) };
        if result == OPUS_OK { Ok(()) } else { Err(format!("the Opus encoder refused setting {request} (error {result})")) }
    }

    /// Samples (at the input rate) the encoder holds back: the decoder skips them (pre-skip).
    fn lookahead(&self) -> Result<u32, String> {
        let mut value = 0i32;
        // SAFETY: `self.0` is a live encoder and `value` a valid out argument for OPUS_GET_LOOKAHEAD.
        let result = unsafe { opus_multistream_encoder_ctl!(self.0, OPUS_GET_LOOKAHEAD_REQUEST, &mut value) };
        if result != OPUS_OK || value < 0 {
            return Err(format!("the Opus encoder did not give its delay (error {result})"));
        }
        Ok(value as u32)
    }

    /// One 20 ms frame of interleaved samples in, one packet out.
    fn encode(&self, pcm: &[i16], channels: usize, packet: &mut [u8]) -> Result<usize, String> {
        debug_assert_eq!(pcm.len(), FRAME * channels);
        // SAFETY: `pcm` holds FRAME frames of `channels` samples, `packet` is writable for its whole length.
        let written = unsafe {
            opus_multistream_encode(self.0, pcm.as_ptr(), FRAME as i32, packet.as_mut_ptr(), packet.len() as i32)
        };
        usize::try_from(written).map_err(|_| format!("the Opus encoder failed (error {written})"))
    }
}

impl Drop for Encoder {
    fn drop(&mut self) {
        // SAFETY: made by opus_multistream_encoder_create and freed only here.
        unsafe { opus_multistream_encoder_destroy(self.0) }
    }
}

fn encode_streaming(mut sources: Vec<Samples<'_>>, bits_per_channel: i32, out: &Path) -> Result<(), String> {
    let channels = sources.len();
    if !(1..=2).contains(&channels) {
        return Err(format!("{channels} channels: Ogg Opus here takes one or two"));
    }
    let encoder = Encoder::new(channels, bits_per_channel)?;
    let lookahead = encoder.lookahead()?;
    let pre_skip = u16::try_from(u64::from(lookahead) * GRANULE_PER_SAMPLE).map_err(|e| e.to_string())?;

    let mut ogg = OggWriter::new(BufWriter::new(File::create(out).map_err(|e| e.to_string())?), serial_for(out));
    ogg.page(&[&opus_head(channels as u8, pre_skip)], 0, PageKind::First)?;
    ogg.page(&[&opus_tags()], 0, PageKind::Middle)?;

    let mut pcm = vec![0i16; FRAME * channels];
    let mut packet = vec![0u8; MAX_PACKET];
    let mut ended = vec![false; channels];
    // Packets waiting for their page. A page is written only when the next packet arrives, so the last packet always
    // waits for the last page, which is never empty.
    let mut pending: Vec<Vec<u8>> = Vec::with_capacity(PACKETS_PER_PAGE);
    // Input samples per channel read so far, and frames handed to the encoder.
    let (mut total, mut frames) = (0u64, 0u64);
    loop {
        let mut filled = 0;
        for frame in 0..FRAME {
            let mut any = false;
            for (n, source) in sources.iter_mut().enumerate() {
                pcm[frame * channels + n] = if ended[n] {
                    0
                } else {
                    match source.next() {
                        Some(sample) => {
                            any = true;
                            sample?
                        }
                        None => {
                            ended[n] = true;
                            0
                        }
                    }
                };
            }
            if any {
                filled = frame + 1;
            }
        }
        total += filled as u64;
        // The encoder's delay is flushed with silence: the last real sample must be inside an encoded frame.
        let flushed = frames * FRAME as u64 >= total + u64::from(lookahead);
        if filled == 0 && flushed {
            break;
        }
        let size = encoder.encode(&pcm, channels, &mut packet)?;
        let full = pending.len() == PACKETS_PER_PAGE || segments(&pending) + segments_of(size) > MAX_SEGMENTS;
        if full {
            // The page ends where its last packet does: every frame encoded so far, this one not yet.
            let refs: Vec<&[u8]> = pending.iter().map(Vec::as_slice).collect();
            ogg.page(&refs, frames * FRAME as u64 * GRANULE_PER_SAMPLE, PageKind::Middle)?;
            pending.clear();
        }
        frames += 1;
        pending.push(packet[..size].to_vec());
    }
    // The last page's granule position says where the audio ends, so the padding is not played (RFC 7845 §4).
    let end = u64::from(pre_skip) + total * GRANULE_PER_SAMPLE;
    let refs: Vec<&[u8]> = pending.iter().map(Vec::as_slice).collect();
    ogg.page(&refs, end, PageKind::Last)?;
    ogg.finish()
}

/// The identification header (RFC 7845 §5.1), channel mapping family 0.
fn opus_head(channels: u8, pre_skip: u16) -> Vec<u8> {
    let mut head = Vec::with_capacity(19);
    head.extend_from_slice(b"OpusHead");
    head.push(1);
    head.push(channels);
    head.extend_from_slice(&pre_skip.to_le_bytes());
    head.extend_from_slice(&TARGET_RATE.to_le_bytes());
    head.extend_from_slice(&0i16.to_le_bytes());
    head.push(0);
    head
}

/// The comment header (RFC 7845 §5.2): the vendor and no comments.
fn opus_tags() -> Vec<u8> {
    let mut tags = Vec::with_capacity(16 + VENDOR.len());
    tags.extend_from_slice(b"OpusTags");
    tags.extend_from_slice(&(VENDOR.len() as u32).to_le_bytes());
    tags.extend_from_slice(VENDOR.as_bytes());
    tags.extend_from_slice(&0u32.to_le_bytes());
    tags
}

/// A stream serial number from the file's whole path: any value works, this one is just stable for the same place.
fn serial_for(path: &Path) -> u32 {
    let name = path.to_string_lossy();
    name.bytes().fold(0x811c_9dc5u32, |hash, b| (hash ^ u32::from(b)).wrapping_mul(0x0100_0193))
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum PageKind {
    First,
    Middle,
    Last,
}

/// An Ogg page lists at most 255 lacing values (RFC 3533 §6).
const MAX_SEGMENTS: usize = 255;

/// Lacing values a packet of `len` bytes takes: one per 255 bytes, and one below 255 that ends it.
fn segments_of(len: usize) -> usize {
    len / 255 + 1
}

fn segments(packets: &[Vec<u8>]) -> usize {
    packets.iter().map(|p| segments_of(p.len())).sum()
}

/// Writes Ogg pages (RFC 3533) holding whole packets.
struct OggWriter<W: Write> {
    out: W,
    serial: u32,
    sequence: u32,
}

impl<W: Write> OggWriter<W> {
    fn new(out: W, serial: u32) -> Self {
        Self { out, serial, sequence: 0 }
    }

    fn page(&mut self, packets: &[&[u8]], granule: u64, kind: PageKind) -> Result<(), String> {
        let mut lacing = Vec::new();
        for packet in packets {
            lacing.extend(std::iter::repeat_n(255u8, packet.len() / 255));
            lacing.push((packet.len() % 255) as u8);
        }
        if lacing.len() > MAX_SEGMENTS {
            return Err("an Ogg page would hold more than 255 segments".into());
        }
        let mut page = Vec::with_capacity(27 + lacing.len() + packets.iter().map(|p| p.len()).sum::<usize>());
        page.extend_from_slice(b"OggS");
        page.push(0);
        page.push(match kind {
            PageKind::First => 0x02,
            PageKind::Middle => 0x00,
            PageKind::Last => 0x04,
        });
        page.extend_from_slice(&granule.to_le_bytes());
        page.extend_from_slice(&self.serial.to_le_bytes());
        page.extend_from_slice(&self.sequence.to_le_bytes());
        page.extend_from_slice(&[0; 4]);
        page.push(lacing.len() as u8);
        page.extend_from_slice(&lacing);
        for packet in packets {
            page.extend_from_slice(packet);
        }
        let crc = ogg_crc(&page);
        page[22..26].copy_from_slice(&crc.to_le_bytes());
        self.out.write_all(&page).map_err(|e| e.to_string())?;
        self.sequence += 1;
        Ok(())
    }

    fn finish(mut self) -> Result<(), String> {
        self.out.flush().map_err(|e| e.to_string())
    }
}

/// Ogg's CRC-32: polynomial 0x04c11db7, no reflection, zero start and no final XOR.
fn ogg_crc(bytes: &[u8]) -> u32 {
    let mut crc = 0u32;
    for &byte in bytes {
        crc ^= u32::from(byte) << 24;
        for _ in 0..8 {
            crc = if crc & 0x8000_0000 != 0 { (crc << 1) ^ 0x04c1_1db7 } else { crc << 1 };
        }
    }
    crc
}

// ---- Reading Ogg Opus back ---------------------------------------------------------------------------------------

/// Whether `bytes` start an Ogg Opus stream.
pub fn is_ogg_opus(bytes: &[u8]) -> bool {
    bytes.len() > 36 && &bytes[..4] == b"OggS" && &bytes[28..36] == b"OpusHead"
}

/// Decodes a whole Ogg Opus file (this app's, the phone's, a WhatsApp voice note) to 16 kHz mono, the sides of a call
/// mixed: for playing it where the system's web view cannot (WebKit before macOS 15.4 plays no Ogg). Mapping families
/// 0 and 1, packets spanning pages, the pre-skip and the end trim are handled; anything else is an error.
pub fn decode_ogg_opus_mono(bytes: &[u8]) -> Result<Vec<i16>, String> {
    let mut mono = Vec::new();
    decode_ogg_opus_mono_into(bytes, |samples| {
        mono.extend_from_slice(samples);
        Ok(())
    })?;
    Ok(mono)
}

/// [`decode_ogg_opus_mono`] as a stream: the file is read page by page and the audio handed to `sink` as it is
/// decoded, so memory stays flat however long the recording is (one page, about a second, is held back until it is
/// known whether it is the last: the end trim applies to it). Returns the samples handed over.
pub fn decode_ogg_opus_mono_into(reader: impl Read, mut sink: impl FnMut(&[i16]) -> Result<(), String>) -> Result<u64, String> {
    let mut packets = OggPackets::new(reader);
    let (head, _) = packets.next().ok_or("not an Ogg file")??;
    if head.len() < 19 || &head[..8] != b"OpusHead" {
        return Err("not an Ogg Opus file".into());
    }
    let channels = usize::from(head[9]);
    let pre_skip = u64::from(u16::from_le_bytes([head[10], head[11]])) / GRANULE_PER_SAMPLE;
    let (streams, coupled, mapping) = match head[18] {
        0 if (1..=2).contains(&channels) => (1, i32::from(channels == 2), vec![0u8, 1]),
        1 if head.len() >= 21 + channels && (1..=8).contains(&channels) => {
            (i32::from(head[19]), i32::from(head[20]), head[21..21 + channels].to_vec())
        }
        family => return Err(format!("Ogg Opus channel mapping {family} with {channels} channels is not supported")),
    };
    let decoder = Decoder::new(channels, streams, coupled, &mapping)?;
    packets.next().ok_or("the Opus comment header is missing")??;

    // 120 ms is the longest Opus packet: 1,920 samples at 16 kHz.
    let mut frame = vec![0i16; 1_920 * channels];
    // Samples decoded so far (before the pre-skip is dropped), handed over, of the page being read, and of the page
    // before it (held back until another page follows it).
    let (mut decoded, mut written) = (0u64, 0u64);
    let mut page: Vec<i16> = Vec::new();
    let mut held: Vec<i16> = Vec::new();
    let mut end: Option<u64> = None;
    for packet in packets {
        let (packet, granule) = packet?;
        let n = decoder.decode(&packet, &mut frame)?;
        for samples in frame[..n * channels].chunks_exact(channels) {
            decoded += 1;
            if decoded > pre_skip {
                let sum: i32 = samples.iter().map(|&s| i32::from(s)).sum();
                page.push((sum / channels as i32) as i16);
            }
        }
        if let Some(granule) = granule {
            end = Some(granule);
            if !held.is_empty() {
                sink(&held)?;
                written += held.len() as u64;
            }
            held = std::mem::take(&mut page);
        }
    }
    held.append(&mut page);
    // The last page's granule position says where the audio ends (RFC 7845 §4): the encoder's padding is not played.
    let last = end.map_or(u64::MAX, |g| (g / GRANULE_PER_SAMPLE).saturating_sub(pre_skip));
    let keep = usize::try_from(last.saturating_sub(written)).unwrap_or(usize::MAX).min(held.len());
    if keep > 0 {
        sink(&held[..keep])?;
    }
    Ok(written + keep as u64)
}

/// Writes a mono FLAC of an Ogg Opus file for playing it where the web view cannot play Ogg (see
/// [`decode_ogg_opus_mono`]); WebKit has played FLAC since macOS 11. Streamed both ways: decoded page by page into a
/// WAV beside `out`, then encoded block by block, so a long recording takes no more memory than a short one.
pub fn playable_flac(source: &Path, out: &Path) -> Result<(), String> {
    let mut file = File::open(source).map_err(|e| e.to_string())?;
    let mut start = Vec::with_capacity(37);
    (&mut file).take(37).read_to_end(&mut start).map_err(|e| e.to_string())?;
    if !is_ogg_opus(&start) {
        return Err("This audio is not Ogg Opus.".into());
    }
    file.seek(SeekFrom::Start(0)).map_err(|e| e.to_string())?;
    let wav = out.with_extension("decoding.wav");
    let result = (|| {
        let spec = hound::WavSpec { channels: 1, sample_rate: TARGET_RATE, bits_per_sample: 16, sample_format: hound::SampleFormat::Int };
        let mut writer = hound::WavWriter::create(&wav, spec).map_err(|e| e.to_string())?;
        decode_ogg_opus_mono_into(BufReader::new(file), |samples| {
            let mut block = writer.get_i16_writer(samples.len() as u32);
            for &s in samples {
                block.write_sample(s);
            }
            block.flush().map_err(|e| e.to_string())
        })?;
        writer.finalize().map_err(|e| e.to_string())?;
        super::writer::encode_mono_flac_from_wav(&wav, out)
    })();
    let _ = std::fs::remove_file(&wav);
    if result.is_err() {
        let _ = std::fs::remove_file(out);
    }
    result
}

/// libopus' multistream decoder at 16 kHz, freed on drop.
struct Decoder(*mut OpusMSDecoder, usize);

impl Decoder {
    fn new(channels: usize, streams: i32, coupled: i32, mapping: &[u8]) -> Result<Self, String> {
        if mapping.len() < channels {
            return Err("the Opus channel mapping is short".into());
        }
        let mut error = 0;
        // SAFETY: `mapping` holds at least `channels` entries and outlives the call; `error` is a valid out pointer.
        let raw = unsafe {
            opus_multistream_decoder_create(TARGET_RATE as i32, channels as i32, streams, coupled, mapping.as_ptr(), &mut error)
        };
        if raw.is_null() || error != OPUS_OK {
            return Err(format!("the Opus decoder could not start (error {error})"));
        }
        Ok(Self(raw, channels))
    }

    /// One packet in, the samples per channel it held out (interleaved in `pcm`).
    fn decode(&self, packet: &[u8], pcm: &mut [i16]) -> Result<usize, String> {
        let frames = pcm.len() / self.1;
        // SAFETY: `pcm` is writable for `frames` frames of `self.1` channels; `packet` is readable for its length.
        let n = unsafe { opus_multistream_decode(self.0, packet.as_ptr(), packet.len() as i32, pcm.as_mut_ptr(), frames as i32, 0) };
        usize::try_from(n).map_err(|_| format!("an Opus packet did not decode (error {n})"))
    }
}

impl Drop for Decoder {
    fn drop(&mut self) {
        // SAFETY: made by opus_multistream_decoder_create and freed only here.
        unsafe { opus_multistream_decoder_destroy(self.0) }
    }
}

/// The packets of the first logical stream of an Ogg file (RFC 3533), read page by page, each with the granule position
/// of the page it ends on when it is that page's last packet.
struct OggPackets<R: Read> {
    reader: R,
    serial: Option<u32>,
    ready: std::collections::VecDeque<(Vec<u8>, Option<u64>)>,
    partial: Vec<u8>,
}

impl<R: Read> OggPackets<R> {
    fn new(reader: R) -> Self {
        Self { reader, serial: None, ready: Default::default(), partial: Vec::new() }
    }

    /// Reads the next page into `ready`; false at the end of the file.
    fn page(&mut self) -> Result<bool, String> {
        let mut head = [0u8; 27];
        match self.reader.read(&mut head[..1]) {
            Ok(0) => return Ok(false),
            Ok(_) => {}
            Err(e) => return Err(e.to_string()),
        }
        self.reader.read_exact(&mut head[1..]).map_err(|_| "an Ogg page is cut short")?;
        if &head[..4] != b"OggS" {
            return Err("damaged Ogg page".into());
        }
        let granule = u64::from_le_bytes(head[6..14].try_into().map_err(|_| "damaged Ogg page")?);
        let serial = u32::from_le_bytes(head[14..18].try_into().map_err(|_| "damaged Ogg page")?);
        let mut lacing = vec![0u8; usize::from(head[26])];
        self.reader.read_exact(&mut lacing).map_err(|_| "an Ogg page is cut short")?;
        let mut body = vec![0u8; lacing.iter().map(|&l| usize::from(l)).sum()];
        self.reader.read_exact(&mut body).map_err(|_| "an Ogg page is cut short")?;
        if *self.serial.get_or_insert(serial) != serial {
            return Ok(true); // another logical stream: skipped
        }
        let ends: usize = lacing.iter().filter(|&&l| l < 255).count();
        let (mut ended, mut offset) = (0, 0);
        for &l in &lacing {
            self.partial.extend_from_slice(&body[offset..offset + usize::from(l)]);
            offset += usize::from(l);
            if self.partial.len() > MAX_OGG_PACKET {
                return Err("an Ogg packet is too large".into());
            }
            if l < 255 {
                ended += 1;
                let last = ended == ends;
                // A granule of all ones means no packet ends on the page.
                let granule = (last && granule != u64::MAX).then_some(granule);
                self.ready.push_back((std::mem::take(&mut self.partial), granule));
            }
        }
        Ok(true)
    }
}

impl<R: Read> Iterator for OggPackets<R> {
    type Item = Result<(Vec<u8>, Option<u64>), String>;

    fn next(&mut self) -> Option<Self::Item> {
        while self.ready.is_empty() {
            match self.page() {
                Ok(true) => {}
                Ok(false) => return None,
                Err(e) => return Some(Err(e)),
            }
        }
        self.ready.pop_front().map(Ok)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_crc_is_ogg_s_polynomial() {
        // Nothing in: zero; one byte of 1: the polynomial itself (no reflection, no final XOR).
        assert_eq!(ogg_crc(b""), 0);
        assert_eq!(ogg_crc(&[0x01]), 0x04c1_1db7);
    }

    #[test]
    fn a_packet_of_255_bytes_ends_with_a_zero_lacing_value() {
        let mut out = Vec::new();
        let mut ogg = OggWriter::new(&mut out, 1);
        ogg.page(&[&[7u8; 255]], 0, PageKind::Middle).unwrap();
        assert_eq!(out[26], 2, "two segments");
        assert_eq!(&out[27..29], &[255, 0]);
    }

    #[test]
    fn a_packet_that_never_ends_is_refused_past_its_cap_instead_of_filling_memory() {
        // Pages of 255 segments of 255 bytes that all continue one packet: a damaged or hostile file.
        let page = |sequence: u32| {
            let mut p = b"OggS".to_vec();
            p.extend_from_slice(&[0, if sequence == 0 { 0x02 } else { 0x01 }]);
            p.extend_from_slice(&u64::MAX.to_le_bytes());
            p.extend_from_slice(&9u32.to_le_bytes());
            p.extend_from_slice(&sequence.to_le_bytes());
            p.extend_from_slice(&[0; 4]);
            p.push(255);
            p.extend_from_slice(&[255; 255]);
            p.extend_from_slice(&[1; 255 * 255]);
            p
        };
        let pages = (MAX_OGG_PACKET / (255 * 255)) as u32 + 2;
        let bytes: Vec<u8> = (0..pages).flat_map(page).collect();
        let mut packets = OggPackets::new(bytes.as_slice());
        let first = packets.next().expect("an answer, not the end of the file");
        assert!(first.is_err(), "refused");
        // Just under the cap is still read (the next page ends it).
        let mut whole: Vec<u8> = (0..(MAX_OGG_PACKET / (255 * 255)) as u32).flat_map(page).collect();
        let mut end = b"OggS".to_vec();
        end.extend_from_slice(&[0, 0x05]);
        end.extend_from_slice(&960u64.to_le_bytes());
        end.extend_from_slice(&9u32.to_le_bytes());
        end.extend_from_slice(&99u32.to_le_bytes());
        end.extend_from_slice(&[0; 4]);
        end.extend_from_slice(&[1, 3]);
        end.extend_from_slice(&[1; 3]);
        whole.extend(end);
        let read: Vec<_> = OggPackets::new(whole.as_slice()).map(Result::unwrap).collect();
        assert_eq!(read.len(), 1);
        assert!(read[0].0.len() <= MAX_OGG_PACKET);
    }

    #[test]
    fn a_packet_spanning_two_pages_is_read_whole() {
        let page = |flags: u8, granule: u64, sequence: u32, lacing: &[u8], body: &[u8]| {
            let mut p = b"OggS".to_vec();
            p.extend_from_slice(&[0, flags]);
            p.extend_from_slice(&granule.to_le_bytes());
            p.extend_from_slice(&9u32.to_le_bytes());
            p.extend_from_slice(&sequence.to_le_bytes());
            p.extend_from_slice(&[0; 4]);
            p.push(lacing.len() as u8);
            p.extend_from_slice(lacing);
            p.extend_from_slice(body);
            p
        };
        // A 300-byte packet: 255 bytes on the first page (no packet ends there: granule all ones), 45 on the second.
        let mut bytes = page(0x02, u64::MAX, 0, &[255], &[1; 255]);
        bytes.extend(page(0x01, 960, 1, &[45, 3], &[[1u8; 45].as_slice(), &[2; 3]].concat()));
        let packets: Vec<_> = OggPackets::new(bytes.as_slice()).map(Result::unwrap).collect();
        assert_eq!(packets.len(), 2);
        assert_eq!((packets[0].0.len(), packets[0].1), (300, None));
        assert_eq!((packets[1].0.clone(), packets[1].1), (vec![2, 2, 2], Some(960)));
    }
}
