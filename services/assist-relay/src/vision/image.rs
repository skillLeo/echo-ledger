//! Checking a screen picture before it goes to a model: base64 that decodes, a JPEG or PNG by its own bytes, its size
//! read from its header, within the settings' limits. The decoded bytes are dropped at once; only the checked base64
//! is kept, for the one request.

use base64::Engine as _;
use base64::engine::general_purpose::STANDARD;

use super::{FrameData, ScreenHelpConfig};

/// A picture that passed the checks.
#[derive(Clone, PartialEq, Eq)]
pub struct Frame {
    pub media_type: &'static str,
    /// The base64 as sent (without a `data:` prefix or whitespace).
    pub base64: String,
    /// Decoded size.
    pub bytes: usize,
    pub width: u32,
    pub height: u32,
}

impl std::fmt::Debug for Frame {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Frame")
            .field("media_type", &self.media_type)
            .field("bytes", &self.bytes)
            .field("width", &self.width)
            .field("height", &self.height)
            .finish()
    }
}

impl Frame {
    /// About what the model reads it as: scaled to at most 1,568 px on its longest side and about 1.15 megapixels,
    /// then width x height / 750 tokens, at most `cap`.
    pub fn tokens(&self, cap: u32) -> u32 {
        let (w, h) = (f64::from(self.width), f64::from(self.height));
        let scale = (1568.0 / w.max(h)).min(1.0);
        let area = ((w * scale) * (h * scale)).min(1_150_000.0);
        let tokens = (area / 750.0).ceil();
        (tokens as u32).clamp(1, cap.max(1))
    }
}

/// Why a picture was refused: the sentence the app shows.
pub fn decode(frame: &FrameData, config: &ScreenHelpConfig) -> Result<Frame, &'static str> {
    let mut data = frame.data.trim();
    if let Some(rest) = data.strip_prefix("data:") {
        data = rest.split_once(";base64,").map(|(_, payload)| payload).ok_or("The screen picture is not base64.")?;
    }
    let compact: String = data.chars().filter(|c| !c.is_ascii_whitespace()).collect();
    // Bounded before decoding: base64 is 4 characters for 3 bytes.
    if compact.len() / 4 * 3 > config.max_frame_bytes + 3 {
        return Err("The screen picture is too large: send a smaller JPEG.");
    }
    let bytes = STANDARD.decode(compact.as_bytes()).map_err(|_| "The screen picture is not base64.")?;
    if bytes.len() > config.max_frame_bytes {
        return Err("The screen picture is too large: send a smaller JPEG.");
    }
    let (media_type, size) = if bytes.starts_with(b"\x89PNG\r\n\x1a\n") {
        ("image/png", png_size(&bytes))
    } else if bytes.starts_with(&[0xFF, 0xD8, 0xFF]) {
        ("image/jpeg", jpeg_size(&bytes))
    } else {
        return Err("The screen picture must be a JPEG or a PNG.");
    };
    let (width, height) = size.ok_or("The screen picture could not be read.")?;
    if width == 0 || height == 0 || width.max(height) > config.max_frame_edge {
        return Err("The screen picture's size is not usable: at most 8,000 pixels a side.");
    }
    Ok(Frame { media_type, base64: compact, bytes: bytes.len(), width, height })
}

/// PNG: the IHDR chunk's width and height, right after the signature.
fn png_size(bytes: &[u8]) -> Option<(u32, u32)> {
    if bytes.get(12..16)? != b"IHDR" {
        return None;
    }
    let width = u32::from_be_bytes(bytes.get(16..20)?.try_into().ok()?);
    let height = u32::from_be_bytes(bytes.get(20..24)?.try_into().ok()?);
    Some((width, height))
}

/// JPEG: the first start-of-frame marker's height and width.
fn jpeg_size(bytes: &[u8]) -> Option<(u32, u32)> {
    let mut i = 2;
    while i + 4 <= bytes.len() {
        if bytes[i] != 0xFF {
            return None;
        }
        let marker = bytes[i + 1];
        // Fill bytes, and markers without a length.
        if marker == 0xFF {
            i += 1;
            continue;
        }
        if matches!(marker, 0x01 | 0xD0..=0xD9) {
            i += 2;
            continue;
        }
        let length = usize::from(u16::from_be_bytes([bytes[i + 2], bytes[i + 3]]));
        let start_of_frame = matches!(marker, 0xC0..=0xCF) && !matches!(marker, 0xC4 | 0xC8 | 0xCC);
        if start_of_frame {
            let height = u16::from_be_bytes([*bytes.get(i + 5)?, *bytes.get(i + 6)?]);
            let width = u16::from_be_bytes([*bytes.get(i + 7)?, *bytes.get(i + 8)?]);
            return Some((u32::from(width), u32::from(height)));
        }
        if length < 2 {
            return None;
        }
        i += 2 + length;
    }
    None
}

#[cfg(test)]
mod tests {
    use super::*;

    fn fixture(name: &str) -> Vec<u8> {
        std::fs::read(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("eval/screen/frames").join(name)).expect("fixture")
    }

    fn frame(bytes: &[u8], media_type: &str) -> FrameData {
        FrameData { media_type: media_type.into(), data: STANDARD.encode(bytes), width: None, height: None, source: String::new(), screen_of: Default::default() }
    }

    #[test]
    fn pngs_and_jpegs_are_read_by_their_own_bytes() {
        let config = ScreenHelpConfig::default();
        let png = decode(&frame(&fixture("04-user-controller.png"), "image/png"), &config).unwrap();
        assert_eq!((png.media_type, png.width, png.height), ("image/png", 1100, 660));
        let jpeg = decode(&frame(&fixture("06-shared-checkout-button.jpg"), "image/png"), &config).unwrap();
        assert_eq!((jpeg.media_type, jpeg.width, jpeg.height), ("image/jpeg", 1200, 760), "the bytes win over the label");
        assert_eq!(png.tokens(4800), 968);
        let wide = Frame { width: 3136, height: 1960, ..png.clone() };
        assert_eq!(wide.tokens(4800), 1534, "scaled down first");
        let mut data_url = frame(&fixture("04-user-controller.png"), "image/png");
        data_url.data = format!("data:image/png;base64,{}", data_url.data);
        assert!(decode(&data_url, &config).is_ok());
        assert!(!format!("{png:?}").contains(&png.base64[..16]), "Debug shows the size only");
    }

    #[test]
    fn anything_else_is_refused_with_a_plain_reason() {
        let config = ScreenHelpConfig::default();
        assert_eq!(decode(&frame(b"GIF89a....", "image/gif"), &config), Err("The screen picture must be a JPEG or a PNG."));
        let mut not_base64 = frame(b"", "image/png");
        not_base64.data = "%%%".into();
        assert_eq!(decode(&not_base64, &config), Err("The screen picture is not base64."));
        let small = ScreenHelpConfig { max_frame_bytes: 1000, ..ScreenHelpConfig::default() };
        assert_eq!(decode(&frame(&fixture("04-user-controller.png"), "image/png"), &small), Err("The screen picture is too large: send a smaller JPEG."));
        let narrow = ScreenHelpConfig { max_frame_edge: 1000, ..ScreenHelpConfig::default() };
        assert!(decode(&frame(&fixture("04-user-controller.png"), "image/png"), &narrow).is_err());
        let mut truncated = fixture("04-user-controller.png");
        truncated.truncate(14);
        assert_eq!(decode(&frame(&truncated, "image/png"), &config), Err("The screen picture could not be read."));
    }
}
