//! What a call holds in memory and what it leaves behind: the allocator of this test sees every block that is freed,
//! with what is still in it. One test only, so that nothing else frees blocks at the same time.

mod common;

use std::alloc::{GlobalAlloc, Layout, System};
use std::sync::Mutex;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering::SeqCst};

use common::voice;
use madad_sound::frame::{read, write};
use madad_sound::line::{Line, Piece};
use madad_sound::{Encoder, Format, Ring, Side};

struct Watching;

static HELD: AtomicUsize = AtomicUsize::new(0);
static LOOKING: AtomicBool = AtomicBool::new(false);
static FOUND: AtomicUsize = AtomicUsize::new(0);
static FOUND_LARGE: AtomicUsize = AtomicUsize::new(0);
/// The largest block of 16-bit samples the Opus library works with: a packet and the 20 ms before it. It frees such
/// blocks without zeros (README, "Rules the code keeps"). A clip, a WAV and a decoder's state are all larger.
const LIBRARY: usize = 2 * 2 * 320;
/// Pieces of sound to look for, 16 bytes each.
static MARKS: Mutex<[[u8; 16]; 4]> = Mutex::new([[0; 16]; 4]);

// SAFETY: everything is passed on to the system's allocator as it came. A block is only read, before it is given back.
unsafe impl GlobalAlloc for Watching {
    unsafe fn alloc(&self, layout: Layout) -> *mut u8 {
        HELD.fetch_add(layout.size(), SeqCst);
        // SAFETY: the caller's promise, passed on.
        unsafe { System.alloc(layout) }
    }

    unsafe fn dealloc(&self, block: *mut u8, layout: Layout) {
        HELD.fetch_sub(layout.size(), SeqCst);
        if LOOKING.load(SeqCst) {
            // SAFETY: the block is still ours until the line below, `layout.size()` bytes long.
            let bytes: &[u8] = unsafe { std::slice::from_raw_parts(block, layout.size()) };
            let marks = MARKS.lock().unwrap();
            if bytes.windows(16).any(|part| marks.iter().any(|mark| part == mark)) {
                FOUND.fetch_add(1, SeqCst);
                FOUND_LARGE.fetch_add(usize::from(layout.size() > LIBRARY), SeqCst);
            }
        }
        // SAFETY: the caller's promise, passed on.
        unsafe { System.dealloc(block, layout) }
    }
}

#[global_allocator]
static WATCHING: Watching = Watching;

/// How many blocks still held one of `marks` when they were freed.
fn left_behind(marks: [[u8; 16]; 4], work: impl FnOnce()) -> usize {
    *MARKS.lock().unwrap() = marks;
    FOUND.store(0, SeqCst);
    FOUND_LARGE.store(0, SeqCst);
    LOOKING.store(true, SeqCst);
    work();
    LOOKING.store(false, SeqCst);
    FOUND.load(SeqCst)
}

fn bytes_of(samples: &[i16]) -> [u8; 16] {
    let mut mark = [0; 16];
    for (to, sample) in mark.as_chunks_mut().0.iter_mut().zip(samples) {
        *to = sample.to_le_bytes();
    }
    mark
}

#[test]
fn a_call_is_small_in_memory_and_leaves_no_sound_behind() {
    // Both sides talk for 100 seconds without a pause: more than any real call.
    let said = [voice(20, 100_000), voice(21, 100_000)];
    let before = HELD.load(SeqCst);
    let mut ring = Ring::new();
    let mut encoders = [Side::Me, Side::Them].map(|side| (side, Encoder::new(Format::Opus).unwrap()));
    for start_ms in (0..100_000).step_by(100) {
        for ((side, encoder), said) in encoders.iter_mut().zip(&said) {
            let piece = &said[start_ms * 16..(start_ms + 100) * 16];
            let packets: Vec<_> = piece.as_chunks().0.iter().map(|part| encoder.encode(part).unwrap()).collect();
            ring.push(read(write(*side, start_ms as u64, &packets).unwrap().as_ref()).unwrap()).unwrap();
        }
    }
    drop(encoders);
    let held = HELD.load(SeqCst) - before;
    println!("both sides, 90 s: {} kB in memory, {} kB of it packets", held / 1_000, ring.bytes() / 1_000);
    assert!(held <= 1_300_000, "{held} bytes");

    // The first and the last 0.5 ms of a clip and two places inside it, as they come out of the decoder.
    let clip = ring.cut(Side::Me, 50_000, 54_000, 300, 300).unwrap();
    let samples = clip.samples();
    let places = [0, 20_000, 40_000, samples.len() - 8].map(|at| bytes_of(&samples[at..at + 8]));
    let wav = clip.wav();
    let careless: Vec<i16> = samples.to_vec();
    assert_eq!(left_behind(places, || drop(careless)), 1, "the search itself: a plain vector is found");
    assert_eq!(left_behind(places, || drop(wav)), 0, "the WAV");
    assert_eq!(left_behind(places, || drop(clip)), 0, "the clip");
    let all = left_behind(places, || drop(ring.cut(Side::Me, 50_000, 54_000, 300, 300).unwrap().wav()));
    let large = FOUND_LARGE.load(SeqCst);
    println!("cutting a clip: {large} blocks of ours and {} working copies of the library freed with sound in them", all - large);
    assert_eq!(large, 0, "the decoder, or a clip on its way");

    // The app's side. A new encoder packs the same samples into the same bytes, so what to look for is known before.
    let part: [i16; 320] = said[0][48_000..48_320].try_into().unwrap();
    let mut packed = [0; 16];
    packed.copy_from_slice(&Encoder::new(Format::Opus).unwrap().encode(&part).unwrap().as_ref()[20..36]);
    let input = bytes_of(&part[100..108]);
    let forget: [fn(Ring); 3] = [|mut ring| ring.clear(), |mut ring| ring.tick(200_000), drop];
    for forget in forget {
        let found = left_behind([packed, packed, input, input], || {
            let mut encoder = Encoder::new(Format::Opus).unwrap();
            let packet = encoder.encode(&part).unwrap();
            assert!(packet.as_ref()[20..36] == packed);
            let mut ring = Ring::new();
            ring.push(read(write(Side::Me, 0, &[packet]).unwrap().as_ref()).unwrap()).unwrap();
            forget(ring);
        });
        assert_eq!(found, 0, "the encoder, the packet, the message or the ring");
    }

    // What an app keeps before it goes: whole packets, and the 7.5 ms that wait for the rest of theirs. Plain packets, so
    // the same bytes stand in the packet and in the message too.
    let part = &said[1][16_000..19_000];
    let places = [100, 500, 1_500, 2_900].map(|at| bytes_of(&part[at..at + 8]));
    let gone: [fn(Line); 4] = [|mut line| line.forget(), |mut line| drop(line.take(false)), |mut line| while line.take(true).is_some() {}, drop];
    for (n, gone) in gone.into_iter().enumerate() {
        let found = left_behind(places, || {
            let mut line = Line::new(Side::Them, Format::Plain);
            let mut start = 0;
            for samples in part.chunks(441) {
                line.push(Piece { start, silence: 0, broken: false, samples });
                start += samples.len() as u64;
            }
            assert_eq!(line.waiting_ms(), 180);
            gone(line);
        });
        assert_eq!(found, 0, "what waits in a line, way {n}");
    }
}
