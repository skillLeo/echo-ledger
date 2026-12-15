//! Encodes channel WAVs (16 kHz, 16-bit mono each; left first) into the upload file exactly as the recorder does, for
//! the accuracy check in tools/audio-eval:
//!
//! ```text
//! cargo run --release --example encode_upload -- <out.ogg> <bits per channel | default> <left.wav> [right.wav]
//! ```

use std::path::Path;

use desktop_lib::audio::opus::encode_opus;
use desktop_lib::audio::writer::read_mono_i16;

fn main() -> Result<(), String> {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let [out, bits, wavs @ ..] = args.as_slice() else {
        return Err("usage: encode_upload <out.ogg> <bits per channel | default> <left.wav> [right.wav]".into());
    };
    let bits = if bits == "default" { None } else { Some(bits.parse::<i32>().map_err(|e| e.to_string())?) };
    let channels = wavs.iter().map(|w| read_mono_i16(Path::new(w))).collect::<Result<Vec<_>, _>>()?;
    let mut channels: Vec<Vec<i16>> = channels;
    // A call's two sides are evened out as the recorder does.
    let longest = channels.iter().map(Vec::len).max().unwrap_or(0);
    for channel in &mut channels {
        channel.resize(longest, 0);
    }
    let slices: Vec<&[i16]> = channels.iter().map(Vec::as_slice).collect();
    let started = std::time::Instant::now();
    encode_opus(&slices, bits, Path::new(out))?;
    eprintln!("encoded {:.1} s of audio in {:.2} s", longest as f64 / 16_000.0, started.elapsed().as_secs_f64());
    Ok(())
}
