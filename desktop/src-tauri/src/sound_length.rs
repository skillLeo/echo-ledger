//! How long the sound of a film or a compressed sound file is, read from what its container says, without decoding it:
//! the window tells from it when an imported file will be ready. Of an MP4 or M4A the movie header, of an Ogg (Opus,
//! Vorbis) its last page, of an MP3 its frame count or its even bitrate, of a WebM its segment's info. Anything odd, or
//! a file that doesn't say, is unknown: a few small reads, never a guess. (WAV and FLAC: `net::uploader`.)

use std::fs::File;
use std::io::{Read, Seek, SeekFrom};
use std::path::Path;

/// Longer than a day isn't a recording: the number was something else.
const LONGEST_MS: u64 = 24 * 3_600_000;
/// So many boxes or elements are stepped over before giving up.
const STEPS: usize = 4_096;

/// The length in milliseconds, or `None` when the file doesn't say.
pub fn of(path: &Path) -> Option<u64> {
    let ext = path.extension()?.to_str()?.to_ascii_lowercase();
    let mut file = Source::open(path)?;
    let ms = match ext.as_str() {
        "mp4" | "m4a" => mp4(&mut file),
        "opus" | "ogg" | "oga" => ogg(&mut file),
        "mp3" => mp3(&mut file),
        "webm" => webm(&mut file),
        _ => None,
    }?;
    (1..=LONGEST_MS).contains(&ms).then_some(ms)
}

/// `count` of them at `rate` a second, in milliseconds.
fn ms(count: u64, rate: u64) -> Option<u64> {
    count.checked_mul(1_000)?.checked_div(rate)
}

fn be(bytes: &[u8]) -> u64 {
    bytes.iter().fold(0, |n, b| (n << 8) | u64::from(*b))
}

fn le(bytes: &[u8]) -> u64 {
    bytes.iter().rev().fold(0, |n, b| (n << 8) | u64::from(*b))
}

/// The file, read a few bytes at a time from anywhere in it.
struct Source {
    file: File,
    len: u64,
}

impl Source {
    fn open(path: &Path) -> Option<Self> {
        let file = File::open(path).ok()?;
        let len = file.metadata().ok()?.len();
        Some(Self { file, len })
    }

    /// Up to `most` bytes from `at`: fewer at the end of the file.
    fn read(&mut self, at: u64, most: usize) -> Option<Vec<u8>> {
        self.file.seek(SeekFrom::Start(at)).ok()?;
        let mut bytes = Vec::with_capacity(most);
        self.file.by_ref().take(most as u64).read_to_end(&mut bytes).ok()?;
        Some(bytes)
    }
}

/// Where the content of the first box `name` between `from` and `to` lies.
fn mp4_box(file: &mut Source, from: u64, to: u64, name: &[u8; 4]) -> Option<(u64, u64)> {
    let mut at = from;
    for _ in 0..STEPS {
        let head = file.read(at, 16)?;
        let (size, header) = match be(head.get(..4)?) {
            0 => (to.checked_sub(at)?, 8),
            1 => (be(head.get(8..16)?), 16),
            size => (size, 8),
        };
        if size < header {
            return None;
        }
        let end = at.checked_add(size)?.min(to);
        if head.get(4..8)? == name {
            return Some((at + header, end));
        }
        if end >= to {
            return None;
        }
        at = end;
    }
    None
}

fn mp4(file: &mut Source) -> Option<u64> {
    let len = file.len;
    let (from, to) = mp4_box(file, 0, len, b"moov")?;
    let (at, _) = mp4_box(file, from, to, b"mvhd")?;
    let head = file.read(at, 32)?;
    // Version 1 has its times in 64 bits.
    let (rate, length, unknown) = match head.first()? {
        0 => (be(head.get(12..16)?), be(head.get(16..20)?), u64::from(u32::MAX)),
        1 => (be(head.get(20..24)?), be(head.get(24..32)?), u64::MAX),
        _ => return None,
    };
    (length != unknown).then(|| ms(length, rate)).flatten()
}

fn ogg(file: &mut Source) -> Option<u64> {
    const PAGE: &[u8; 4] = b"OggS";
    let first = file.read(0, 512)?;
    if first.get(..4)? != PAGE {
        return None;
    }
    let stream = first.get(14..18)?.to_vec();
    let codec = first.get(27 + usize::from(*first.get(26)?)..)?;
    // An Opus stream counts at 48 kHz, its first samples only warm the decoder up.
    let (rate, skipped) = if codec.starts_with(b"OpusHead") {
        (48_000, le(codec.get(10..12)?))
    } else if codec.starts_with(b"\x01vorbis") {
        (le(codec.get(12..16)?), 0)
    } else {
        return None;
    };
    // A page is at most 65,307 bytes, so the last one lies whole in these.
    const TAIL: usize = 128 * 1024;
    let tail = file.read(file.len.saturating_sub(TAIL as u64), TAIL)?;
    let last = (0..tail.len().saturating_sub(18)).rev().find(|&at| tail[at..].starts_with(PAGE) && tail[at + 14..at + 18] == stream[..] && tail[at + 6..at + 14] != [0xff; 8])?;
    ms(le(&tail[last + 6..last + 14]).checked_sub(skipped)?, rate)
}

/// One MP3 frame: its bytes, its samples, its rate, its bitrate in kbit/s, and where a frame count would stand in it.
struct Frame {
    bytes: u64,
    samples: u64,
    rate: u64,
    kbits: u64,
    count_at: usize,
}

/// The layer III frame this header opens.
fn mp3_frame(head: &[u8]) -> Option<Frame> {
    let h = be(head.get(..4)?);
    if h >> 21 != 0x7ff || (h >> 17) & 3 != 1 {
        return None;
    }
    let (mpeg1, divide) = match (h >> 19) & 3 {
        3 => (true, 1),
        2 => (false, 2),
        0 => (false, 4),
        _ => return None,
    };
    const MPEG1: [u64; 15] = [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320];
    const MPEG2: [u64; 15] = [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];
    let kbits = *(if mpeg1 { MPEG1 } else { MPEG2 }).get(((h >> 12) & 15) as usize)?;
    let rate = [44_100, 48_000, 32_000].get(((h >> 10) & 3) as usize)? / divide;
    if kbits == 0 {
        return None;
    }
    let samples = if mpeg1 { 1_152 } else { 576 };
    let mono = (h >> 6) & 3 == 3;
    let count_at = 4 + match (mpeg1, mono) {
        (true, false) => 32,
        (true, true) | (false, false) => 17,
        (false, true) => 9,
    };
    Some(Frame { bytes: samples / 8 * kbits * 1_000 / rate + ((h >> 9) & 1), samples, rate, kbits, count_at })
}

fn mp3(file: &mut Source) -> Option<u64> {
    let head = file.read(0, 10)?;
    // A tag before the sound (a name, a picture) says its own size, seven bits a byte.
    let from = if head.starts_with(b"ID3") { 10 + head.get(6..10)?.iter().fold(0, |n, b| (n << 7) | u64::from(b & 0x7f)) } else { 0 };
    let bytes = file.read(from, 64 * 1024)?;
    // The first frame that the next one follows: a sound's own bytes can look like a header.
    let (at, first) = (0..bytes.len().saturating_sub(4)).find_map(|at| {
        let frame = mp3_frame(&bytes[at..])?;
        let next = at + usize::try_from(frame.bytes).ok()?;
        (next + 4 > bytes.len() || mp3_frame(&bytes[next..]).is_some()).then_some((at, frame))
    })?;
    let info = bytes.get(at + first.count_at..)?;
    if (info.starts_with(b"Xing") || info.starts_with(b"Info")) && be(info.get(4..8)?) & 1 == 1 {
        return ms(be(info.get(8..12)?).checked_mul(first.samples)?, first.rate);
    }
    let vbri = bytes.get(at + 36..)?;
    if vbri.starts_with(b"VBRI") {
        return ms(be(vbri.get(14..18)?).checked_mul(first.samples)?, first.rate);
    }
    // No count: its size says it only where every frame has the same bitrate.
    let mut next = at;
    while let Some(frame) = bytes.get(next..).and_then(mp3_frame) {
        if frame.kbits != first.kbits {
            return None;
        }
        next += usize::try_from(frame.bytes).ok()?;
    }
    file.len.checked_sub(from + at as u64)?.checked_mul(8)?.checked_div(first.kbits)
}

/// A number of EBML: as many bytes as the zeros before its first bit say. An id keeps that bit. With its length in bytes.
fn ebml(bytes: &[u8], id: bool) -> Option<(u64, usize)> {
    let first = *bytes.first()?;
    let len = first.leading_zeros() as usize + 1;
    if len > 8 {
        return None;
    }
    let all = be(bytes.get(..len)?);
    Some((if id { all } else { all & !(1 << (7 * len)) }, len))
}

/// The id, the content's place and its end of the element at `at`; one of unknown size goes on to `to`.
fn element(file: &mut Source, at: u64, to: u64) -> Option<(u64, u64, u64)> {
    let head = file.read(at, 12)?;
    let (id, a) = ebml(&head, true)?;
    let (size, b) = ebml(head.get(a..)?, false)?;
    let from = at + (a + b) as u64;
    let unknown = size == (1 << (7 * b)) - 1;
    Some((id, from, if unknown { to } else { from.checked_add(size)?.min(to) }))
}

/// The bytes of a number between these two places: eight at most, and none where a cut file ends before it begins.
fn number(from: u64, end: u64) -> usize {
    end.saturating_sub(from).min(8) as usize
}

fn webm(file: &mut Source) -> Option<u64> {
    const SEGMENT: u64 = 0x1853_8067;
    const INFO: u64 = 0x1549_a966;
    const SCALE: u64 = 0x002a_d7b1;
    const DURATION: u64 = 0x4489;
    let (mut at, mut to) = (0, file.len);
    // Nanoseconds to one of its units, a million unless it says so; and how many of them.
    let (mut scale, mut length) = (1_000_000.0, None);
    for _ in 0..STEPS {
        if at >= to {
            break;
        }
        let (id, from, end) = element(file, at, to)?;
        match id {
            SEGMENT | INFO => {
                // Into it: what comes after the info says nothing of the length.
                to = end;
                at = from;
                continue;
            }
            SCALE => scale = be(&file.read(from, number(from, end))?) as f64,
            DURATION => {
                let bytes = file.read(from, number(from, end))?;
                length = match bytes.len() {
                    4 => Some(f64::from(f32::from_be_bytes(bytes.try_into().ok()?))),
                    8 => Some(f64::from_be_bytes(bytes.try_into().ok()?)),
                    _ => None,
                };
            }
            _ => {}
        }
        at = end;
    }
    let ms = length? * scale / 1_000_000.0;
    (ms.is_finite() && ms >= 1.0).then_some(ms as u64)
}

#[cfg(test)]
mod tests {
    use super::*;

    /// What is read of a file with these bytes.
    fn read(name: &str, bytes: &[u8]) -> Option<u64> {
        let dir = std::env::temp_dir().join(format!("echoledger-sound-length-{}-{}", std::process::id(), name.replace('.', "-")));
        std::fs::create_dir_all(&dir).unwrap();
        let path = dir.join(name);
        std::fs::write(&path, bytes).unwrap();
        let ms = of(&path);
        std::fs::remove_dir_all(&dir).unwrap();
        ms
    }

    fn mp4_part(name: &[u8; 4], content: &[u8]) -> Vec<u8> {
        [&(content.len() as u32 + 8).to_be_bytes()[..], name, content].concat()
    }

    fn mvhd(rate: u32, length: u32) -> Vec<u8> {
        mp4_part(b"mvhd", &[&[0; 12][..], &rate.to_be_bytes(), &length.to_be_bytes(), &[0; 80]].concat())
    }

    #[test]
    fn a_film_says_it_in_its_movie_header_before_or_after_its_sound() {
        let moov = mp4_part(b"moov", &mvhd(600, 600 * 252));
        let (kind, sound) = (mp4_part(b"ftyp", b"isom"), mp4_part(b"mdat", &[7; 5_000]));
        assert_eq!(read("before.mp4", &[kind.clone(), moov.clone(), sound.clone()].concat()), Some(252_000));
        assert_eq!(read("after.M4A", &[kind, sound, moov].concat()), Some(252_000));
    }

    #[test]
    fn a_long_film_has_its_numbers_in_64_bits_and_a_big_box_its_size_too() {
        let long = mp4_part(b"mvhd", &[&[1, 0, 0, 0][..], &[0; 16], &1_000u32.to_be_bytes(), &7_200_000u64.to_be_bytes(), &[0; 80]].concat());
        let big = [&1u32.to_be_bytes()[..], b"mdat", &(16u64 + 900).to_be_bytes(), &[7; 900]].concat();
        assert_eq!(read("long.mp4", &[big, mp4_part(b"moov", &long)].concat()), Some(7_200_000));
    }

    #[test]
    fn a_film_that_doesnt_say_is_unknown() {
        assert_eq!(read("live.mp4", &mp4_part(b"moov", &mvhd(1_000, 0))), None, "written as it was recorded");
        assert_eq!(read("none.mp4", &mp4_part(b"moov", &mvhd(1_000, u32::MAX))), None);
        assert_eq!(read("no-rate.mp4", &mp4_part(b"moov", &mvhd(0, 5_000))), None);
        assert_eq!(read("days.mp4", &mp4_part(b"moov", &mvhd(1, 90_000))), None, "no recording is longer than a day");
        assert_eq!(read("cut.mp4", &mp4_part(b"mdat", &[7; 900])[..400]), None);
    }

    fn page(stream: u32, at: u64, content: &[u8]) -> Vec<u8> {
        [&b"OggS\0\0"[..], &at.to_le_bytes(), &stream.to_le_bytes(), &[0; 8], &[1, content.len() as u8], content].concat()
    }

    #[test]
    fn a_voice_note_says_it_on_its_last_page_less_what_the_decoder_skips() {
        let head = page(9, 0, &[&b"OpusHead\x01\x01"[..], &312u16.to_le_bytes(), &[0; 7]].concat());
        let note = [head, page(9, 48_000 * 30, &[1; 200]), page(9, 48_000 * 61 + 312, &[1; 90]), page(4, 48_000 * 500, &[1; 20])].concat();
        assert_eq!(read("note.opus", &note), Some(61_000), "another stream's page says nothing of it");
        let music = [page(3, 0, &[&b"\x01vorbis"[..], &[0; 5], &44_100u32.to_le_bytes(), &[0; 14]].concat()), page(3, 44_100 * 12, &[1; 50])].concat();
        assert_eq!(read("music.ogg", &music), Some(12_000));
        assert_eq!(read("speex.oga", &page(3, 0, b"Speex   1.2")), None);
    }

    /// Frames of 128 kbit/s at 44.1 kHz, stereo: 417 bytes each.
    fn frames(n: usize) -> Vec<u8> {
        [&[0xff, 0xfb, 0x90, 0x00][..], &[0; 413]].concat().repeat(n)
    }

    #[test]
    fn a_song_says_it_by_its_count_of_frames_or_by_its_even_bitrate() {
        let mut counted = frames(40);
        counted[36..48].copy_from_slice(&[&b"Xing"[..], &1u32.to_be_bytes(), &2_297u32.to_be_bytes()].concat());
        assert_eq!(read("counted.mp3", &counted), Some(2_297 * 1_152 * 1_000 / 44_100));
        let tag = [&b"ID3\x04\0\0"[..], &[0, 0, 1, 0], &[0xff; 128]].concat();
        assert_eq!(read("even.mp3", &[tag, frames(2_000)].concat()), Some(2_000 * 417 * 8 / 128));
        let mut uneven = frames(40);
        uneven.extend([&[0xff, 0xfb, 0xa0, 0x00][..], &[0; 518]].concat().repeat(40));
        assert_eq!(read("uneven.mp3", &uneven), None);
    }

    fn part(id: &[u8], content: &[u8]) -> Vec<u8> {
        [id, &(content.len() as u64 | 1 << 56).to_be_bytes(), content].concat()
    }

    #[test]
    fn a_web_film_says_it_in_its_info_one_recorded_by_a_page_may_not() {
        let scale = part(&[0x2a, 0xd7, 0xb1], &1_000_000u32.to_be_bytes());
        let info = |more: &[u8]| part(&[0x15, 0x49, 0xa9, 0x66], &[&scale[..], more].concat());
        let film = |info: &[u8]| [&part(&[0x1a, 0x45, 0xdf, 0xa3], &[0; 20])[..], &[0x18, 0x53, 0x80, 0x67, 0x01, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff], &part(&[0xec], &[0; 60]), info, &part(&[0x1f, 0x43, 0xb6, 0x75], &[7; 300])].concat();
        assert_eq!(read("film.webm", &film(&info(&part(&[0x44, 0x89], &91_500f64.to_be_bytes())))), Some(91_500));
        assert_eq!(read("short.webm", &film(&info(&part(&[0x44, 0x89], &4_000f32.to_be_bytes())))), Some(4_000));
        assert_eq!(read("page.webm", &film(&info(&[]))), None);
        // Its info ends in the middle of the number's own head.
        let cut = [&[0x1a, 0x45, 0xdf, 0xa3, 0x80, 0x15, 0x49, 0xa9, 0x66, 0x82, 0x44, 0x89][..], &[0x88, 0, 0, 0, 0, 0, 0, 0, 0, 0]].concat();
        assert_eq!(read("cut.webm", &cut), None);
    }

    #[test]
    fn whatever_else_a_file_holds_is_unknown_and_never_a_panic() {
        for ext in ["mp4", "m4a", "opus", "ogg", "oga", "mp3", "webm", "aac", "amr", "txt"] {
            assert_eq!(read(&format!("empty.{ext}"), b""), None, "{ext}");
            // The same numbers each time, as a die would give them, behind each kind's own first bytes.
            let mut die = 7u64;
            for (round, start) in [&b"OggS"[..], b"\0\0\0\x08moov", b"ID3\x04\0\0\x7f\x7f\x7f\x7f", b"\x1a\x45\xdf\xa3", b"\xff\xfb\x90\0", b""].iter().enumerate() {
                let noise: Vec<u8> = (0..3_000).map(|_| { die = die.wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407); (die >> 33) as u8 }).collect();
                let _ = read(&format!("noise-{round}.{ext}"), &[start, &noise[..]].concat());
            }
        }
        assert_eq!(of(Path::new("/nowhere/at-all.mp4")), None);
        assert_eq!(of(Path::new("no-extension")), None);
    }
}
