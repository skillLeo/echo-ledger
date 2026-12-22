//! The text on a kept screen, read on this computer (MOM-01c): Apple Vision on a Mac, Windows.Media.Ocr on Windows.
//! It is read from the stored picture when the screen goes up and sent with it as `ocr_text`, so Search and Ask find a
//! slide's words even when the server does not describe screens; the server reads the picture itself only when no
//! text came (its fallback). Nothing here ever stops a screen from going up: no text is simply none.

/// The most text sent with one screen (the server keeps 4000 characters of it).
pub const MAX_CHARS: usize = 4_000;

/// The lines read, in the order the system gives them (top to bottom), one per line: each trimmed, empty ones dropped,
/// at most [`MAX_CHARS`]; none when nothing readable was found (pure).
pub fn tidy(lines: Vec<String>) -> Option<String> {
    let text = lines.iter().map(|l| l.trim()).filter(|l| !l.is_empty()).collect::<Vec<_>>().join("\n");
    let text: String = text.chars().take(MAX_CHARS).collect();
    let text = text.trim_end().to_string();
    (!text.is_empty()).then_some(text)
}

/// Every line read, trimmed and joined as [`tidy`] does but never cut (pure): screen help's checks read the whole
/// screen. Empty when nothing readable was found.
pub fn tidy_whole(lines: Vec<String>) -> String {
    lines.iter().map(|l| l.trim()).filter(|l| !l.is_empty()).collect::<Vec<_>>().join("\n")
}

/// The system's lines on a picture; none when it can't read it.
fn read_lines(picture: &[u8]) -> Option<Vec<String>> {
    #[cfg(target_os = "macos")]
    let lines = macos::read(picture);
    #[cfg(windows)]
    let lines = windows::read(picture);
    #[cfg(not(any(target_os = "macos", windows)))]
    let lines: Option<Vec<String>> = {
        let _ = picture;
        None
    };
    lines
}

/// The text on a stored screen (`picture`: its WebP, or any PNG or JPEG); none when there is none, or the system
/// can't read it. Slow (a few hundred milliseconds): called off the async threads.
pub fn read_picture(picture: &[u8]) -> Option<String> {
    read_lines(picture).and_then(tidy)
}

/// Pixels where a capture holds them: `width` x `height` BGRA pixels, each row `stride` bytes after the one above.
#[derive(Clone, Copy, Debug)]
pub struct Pixels<'a> {
    pub bgra: &'a [u8],
    pub width: u32,
    pub height: u32,
    pub stride: usize,
}

impl<'a> Pixels<'a> {
    /// The bytes from the first pixel to the last (the last row without what pads it); none when a row is missing.
    fn rows(&self) -> Option<&'a [u8]> {
        let row = self.width as usize * 4;
        if self.width == 0 || self.height == 0 || self.stride < row {
            return None;
        }
        self.bgra.get(..(self.height as usize - 1) * self.stride + row)
    }

    /// The rows packed one after the other, `width * 4` bytes each (a copy).
    #[cfg_attr(not(any(target_os = "macos", windows)), allow(dead_code))]
    fn packed(&self) -> Option<Vec<u8>> {
        let rows = self.rows()?;
        let row = self.width as usize * 4;
        Some((0..self.height as usize).flat_map(|y| &rows[y * self.stride..y * self.stride + row]).copied().collect())
    }
}

/// The whole text on captured pixels, read where they are (no picture is encoded for it) and never cut: screen help's
/// checks before a picture goes. None when the system couldn't read it, empty when it found nothing to read. Slow:
/// called off the async threads.
pub fn read_pixels_whole(pixels: Pixels) -> Option<String> {
    pixels.rows()?;
    #[cfg(target_os = "macos")]
    let lines = macos::read_pixels(pixels);
    #[cfg(windows)]
    let lines = windows::read_pixels(pixels);
    #[cfg(not(any(target_os = "macos", windows)))]
    let lines: Option<Vec<String>> = None;
    lines.map(tidy_whole)
}

#[cfg(target_os = "macos")]
mod macos {
    use std::ffi::c_void;

    use objc2::rc::{Allocated, Retained, autoreleasepool};
    use objc2::runtime::{AnyClass, AnyObject};
    use objc2::{class, msg_send, sel};
    use objc2_core_foundation::CFData;
    use objc2_core_graphics::{CGBitmapInfo, CGColorRenderingIntent, CGColorSpace, CGDataProvider, CGImage, CGImageAlphaInfo, CGImageByteOrderInfo};
    use objc2_foundation::NSString;

    #[link(name = "Vision", kind = "framework")]
    unsafe extern "C" {}

    /// `VNRequestTextRecognitionLevelAccurate`.
    const ACCURATE: isize = 0;

    /// Vision's text recognition on the encoded picture (ImageIO decodes WebP, PNG and JPEG): its lines, top to bottom.
    pub fn read(picture: &[u8]) -> Option<Vec<String>> {
        if picture.is_empty() {
            return None;
        }
        // Vision's classes, when the framework loaded (macOS 10.15 and later); without them there is no text.
        let handler_class = AnyClass::get(c"VNImageRequestHandler")?;
        autoreleasepool(|_| unsafe {
            let data: Option<Retained<AnyObject>> = msg_send![class!(NSData), dataWithBytes: picture.as_ptr().cast::<c_void>(), length: picture.len()];
            let data = data?;
            let options: Option<Retained<AnyObject>> = msg_send![class!(NSDictionary), dictionary];
            let options = options?;
            let handler: Allocated<AnyObject> = msg_send![handler_class, alloc];
            let handler: Option<Retained<AnyObject>> = msg_send![handler, initWithData: &*data, options: &*options];
            let handler = handler?;
            recognize(&handler)
        })
    }

    /// Vision's text recognition on captured BGRA pixels, handed over as a CoreGraphics image (one copy of the
    /// pixels, nothing encoded): its lines, top to bottom.
    pub fn read_pixels(pixels: super::Pixels) -> Option<Vec<String>> {
        let handler_class = AnyClass::get(c"VNImageRequestHandler")?;
        let packed;
        let (bytes, stride) = match pixels.bgra.get(..pixels.stride * pixels.height as usize) {
            Some(bytes) => (bytes, pixels.stride),
            None => {
                packed = pixels.packed()?;
                (&packed[..], pixels.width as usize * 4)
            }
        };
        let data = CFData::from_bytes(bytes);
        let provider = CGDataProvider::with_cf_data(Some(&data))?;
        let space = CGColorSpace::new_device_rgb()?;
        // BGRA in memory: 32-bit little-endian with the (unused) alpha first.
        let info = CGBitmapInfo(CGImageByteOrderInfo::Order32Little.0 | CGImageAlphaInfo::NoneSkipFirst.0);
        // SAFETY: the provider holds width x height pixels of 4 bytes, rows `stride` apart; no decode array.
        let image = unsafe {
            CGImage::new(pixels.width as usize, pixels.height as usize, 8, 32, stride, Some(&space), info, Some(&provider), std::ptr::null(), false, CGColorRenderingIntent::RenderingIntentDefault)
        }?;
        autoreleasepool(|_| unsafe {
            let options: Option<Retained<AnyObject>> = msg_send![class!(NSDictionary), dictionary];
            let options = options?;
            let handler: Allocated<AnyObject> = msg_send![handler_class, alloc];
            let handler: Option<Retained<AnyObject>> = msg_send![handler, initWithCGImage: &*image, options: &*options];
            let handler = handler?;
            recognize(&handler)
        })
    }

    /// The accurate text request run on one image handler: the top candidate of each line.
    ///
    /// # Safety
    /// `handler` is a `VNImageRequestHandler`; called inside an autorelease pool.
    unsafe fn recognize(handler: &AnyObject) -> Option<Vec<String>> {
        let request_class = AnyClass::get(c"VNRecognizeTextRequest")?;
        unsafe {
            let request: Option<Retained<AnyObject>> = msg_send![request_class, new];
            let request = request?;
            let _: () = msg_send![&*request, setRecognitionLevel: ACCURATE];
            let _: () = msg_send![&*request, setUsesLanguageCorrection: true];
            // macOS 13 and later: the language of the slide, not only English.
            let detects: bool = msg_send![&*request, respondsToSelector: sel!(setAutomaticallyDetectsLanguage:)];
            if detects {
                let _: () = msg_send![&*request, setAutomaticallyDetectsLanguage: true];
            }
            let requests: Option<Retained<AnyObject>> = msg_send![class!(NSArray), arrayWithObject: &*request];
            let requests = requests?;
            let done: bool = msg_send![handler, performRequests: &*requests, error: std::ptr::null_mut::<*mut AnyObject>()];
            if !done {
                return None;
            }
            let results: Option<Retained<AnyObject>> = msg_send![&*request, results];
            let results = results?;
            let count: usize = msg_send![&*results, count];
            let mut lines = Vec::with_capacity(count);
            for i in 0..count {
                let observation: *mut AnyObject = msg_send![&*results, objectAtIndex: i];
                if observation.is_null() {
                    continue;
                }
                let candidates: Option<Retained<AnyObject>> = msg_send![observation, topCandidates: 1usize];
                let Some(candidates) = candidates else { continue };
                let best: *mut AnyObject = msg_send![&*candidates, firstObject];
                if best.is_null() {
                    continue;
                }
                let text: Option<Retained<NSString>> = msg_send![best, string];
                if let Some(text) = text {
                    lines.push(text.to_string());
                }
            }
            Some(lines)
        }
    }
}

#[cfg(windows)]
mod windows {
    use ::windows::Graphics::Imaging::{BitmapAlphaMode, BitmapPixelFormat, SoftwareBitmap};
    use ::windows::Media::Ocr::OcrEngine;
    use ::windows::Security::Cryptography::CryptographicBuffer;

    /// Windows OCR in the person's languages on the decoded picture (scaled down to what the engine takes): its lines.
    pub fn read(picture: &[u8]) -> Option<Vec<String>> {
        let (rgba, width, height) = decode(picture)?;
        // RGBA to BGRA, the order SoftwareBitmap takes.
        let mut bgra = rgba;
        for px in bgra.as_chunks_mut::<4>().0 {
            px.swap(0, 2);
        }
        recognize(bgra, width, height)
    }

    /// Windows OCR on captured BGRA pixels (their rows packed, nothing encoded, made opaque: the bitmap is read as
    /// premultiplied): its lines.
    pub fn read_pixels(pixels: super::Pixels) -> Option<Vec<String>> {
        let mut bgra = pixels.packed()?;
        for px in bgra.as_chunks_mut::<4>().0 {
            px[3] = 255;
        }
        recognize(bgra, pixels.width, pixels.height)
    }

    /// The engine on packed BGRA pixels, scaled down to what it takes (the channel order doesn't matter for that).
    fn recognize(bgra: Vec<u8>, width: u32, height: u32) -> Option<Vec<String>> {
        let engine = OcrEngine::TryCreateFromUserProfileLanguages().ok()?;
        let most = OcrEngine::MaxImageDimension().ok()?.max(1);
        let (bgra, width, height) = if width.max(height) > most {
            let (w, h) = super::super::encode::fit(width, height, most);
            let image = ::image::RgbaImage::from_raw(width, height, bgra)?;
            (::image::imageops::resize(&image, w, h, ::image::imageops::FilterType::Triangle).into_raw(), w, h)
        } else {
            (bgra, width, height)
        };
        let buffer = CryptographicBuffer::CreateFromByteArray(&bgra).ok()?;
        let bitmap = SoftwareBitmap::CreateCopyWithAlphaFromBuffer(&buffer, BitmapPixelFormat::Bgra8, width as i32, height as i32, BitmapAlphaMode::Premultiplied).ok()?;
        let result = engine.RecognizeAsync(&bitmap).ok()?.join().ok()?;
        let lines = result.Lines().ok()?;
        Some(lines.into_iter().filter_map(|line| line.Text().ok().map(|t| t.to_string())).collect())
    }

    /// The stored WebP (or a PNG or JPEG) as RGBA pixels.
    fn decode(picture: &[u8]) -> Option<(Vec<u8>, u32, u32)> {
        if let Some(image) = ::webp::Decoder::new(picture).decode() {
            let (w, h) = (image.width(), image.height());
            let rgba = if image.is_alpha() { image.to_vec() } else { image.as_chunks::<3>().0.iter().flat_map(|p| [p[0], p[1], p[2], 255]).collect() };
            return Some((rgba, w, h));
        }
        let image = ::image::load_from_memory(picture).ok()?.to_rgba8();
        let (w, h) = image.dimensions();
        Some((image.into_raw(), w, h))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_lines_go_up_in_order_trimmed_without_empty_ones_and_capped() {
        assert_eq!(tidy(vec!["  Q3 roadmap ".into(), "".into(), "   ".into(), "Launch in May".into()]), Some("Q3 roadmap\nLaunch in May".into()));
        assert_eq!(tidy(vec![]), None);
        assert_eq!(tidy(vec![" ".into(), "\n".into()]), None);
        let long = tidy(vec!["x".repeat(MAX_CHARS + 50)]).unwrap();
        assert_eq!(long.chars().count(), MAX_CHARS);
        // Urdu and other scripts count by character, never cut inside one.
        let urdu = tidy(vec!["سلام".repeat(MAX_CHARS)]).unwrap();
        assert_eq!(urdu.chars().count(), MAX_CHARS);
    }

    #[test]
    fn what_is_not_a_picture_has_no_text() {
        assert_eq!(read_picture(&[]), None);
        assert_eq!(read_picture(b"not a picture at all"), None);
        let none = Pixels { bgra: &[], width: 0, height: 0, stride: 0 };
        assert_eq!(read_pixels_whole(none), None, "not read: never the same as nothing to read");
        // Rows that would run past the bytes are never read.
        let short = Pixels { bgra: &[0; 64], width: 4, height: 4, stride: 16 };
        assert_eq!(read_pixels_whole(Pixels { height: 5, ..short }), None);
        assert_eq!(read_pixels_whole(Pixels { stride: 12, ..short }), None);
    }

    #[test]
    fn screen_help_s_checks_read_the_whole_screen() {
        // A key below 4,000 characters of other text: the kept screens' text stops before it, the checks' never does.
        let mut lines: Vec<String> = (0..100).map(|n| format!("filler line {n} {}", "x".repeat(40))).collect();
        lines.push(format!("DB_PASSWORD={}", "hunter2!"));
        assert!(!crate::screens::secrets::looks_secret(&tidy(lines.clone()).unwrap()), "cut at {MAX_CHARS}");
        let whole = tidy_whole(lines);
        assert!(whole.chars().count() > MAX_CHARS);
        assert!(crate::screens::secrets::looks_secret(&whole));
        assert_eq!(tidy_whole(vec![" ".into()]), "", "nothing to read");
    }

    /// A real slide read by the system on this computer: the words come back as text (Apple Vision on a Mac, Windows OCR
    /// on Windows; elsewhere there is nothing to read with).
    #[test]
    fn a_slide_s_words_are_read_on_this_computer() {
        // No A or D: drawn in this test's 5 x 7 blocks, Windows OCR reads them as R and O.
        let picture = slide_png(&["Monthly report", "Coupon time"]);
        let text = read_picture(&picture);
        if cfg!(any(target_os = "macos", windows)) {
            let text = text.expect("the slide's text");
            let folded = text.to_lowercase();
            // Both lines, in order (the test's blocky letters may cost a letter or a word here and there, never a line).
            let at = |words: &[&str]| words.iter().filter_map(|w| folded.find(w)).min();
            let (first, second) = (at(&["month", "report"]).expect(&text), at(&["coupon", "time"]).expect(&text));
            assert!(first < second, "{text}");
        } else {
            assert_eq!(text, None);
        }
    }

    /// Screen help reads a capture's own pixels: rows padded past the picture's width, and an area that starts inside
    /// a wider capture (its last row shorter than a full stride), both read with nothing encoded.
    #[test]
    fn a_capture_s_pixels_are_read_where_they_are() {
        let slide = ::image::load_from_memory(&slide_png(&["Monthly report", "Coupon time"])).unwrap().to_rgba8();
        let (w, h) = slide.dimensions();
        // A capture 40 px wider than the slide (the slide at x = 40), each row padded by 64 more bytes.
        let stride = (w as usize + 40) * 4 + 64;
        let mut bgra = vec![255u8; stride * h as usize];
        for (x, y, px) in slide.enumerate_pixels() {
            let at = y as usize * stride + (x as usize + 40) * 4;
            bgra[at..at + 4].copy_from_slice(&[px[2], px[1], px[0], 255]);
        }
        let whole = Pixels { bgra: &bgra, width: w + 40, height: h, stride };
        let inside = Pixels { bgra: &bgra[40 * 4..], width: w, height: h, stride };
        for pixels in [whole, inside] {
            let text = read_pixels_whole(pixels);
            if cfg!(any(target_os = "macos", windows)) {
                let folded = text.expect("the slide's text").to_lowercase();
                assert!(folded.contains("report") || folded.contains("month"), "{folded}");
                assert!(folded.contains("coupon") || folded.contains("time"), "{folded}");
            } else {
                assert_eq!(text, None);
            }
        }
    }

    /// A white 1280 x 720 slide with each line in large black block letters (a 5 x 7 pixel font, scaled), as a PNG.
    fn slide_png(lines: &[&str]) -> Vec<u8> {
        let (w, h) = (1280u32, 720u32);
        let mut image = ::image::RgbImage::from_pixel(w, h, ::image::Rgb([255, 255, 255]));
        let scale = 8u32;
        for (row, line) in lines.iter().enumerate() {
            let top = 120 + row as u32 * 12 * scale;
            for (col, c) in line.chars().enumerate() {
                let left = 60 + col as u32 * 6 * scale;
                for (y, bits) in glyph(c).iter().enumerate() {
                    for x in 0..5u32 {
                        if bits & (0b10000 >> x) != 0 {
                            for dy in 0..scale {
                                for dx in 0..scale {
                                    let (px, py) = (left + x * scale + dx, top + y as u32 * scale + dy);
                                    if px < w && py < h {
                                        image.put_pixel(px, py, ::image::Rgb([0, 0, 0]));
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        let mut png = Vec::new();
        image.write_to(&mut std::io::Cursor::new(&mut png), ::image::ImageFormat::Png).unwrap();
        png
    }

    /// The 5 x 7 rows of a letter (the few the test needs; others are blank).
    fn glyph(c: char) -> [u8; 7] {
        match c.to_ascii_uppercase() {
            'C' => [0x0E, 0x11, 0x10, 0x10, 0x10, 0x11, 0x0E],
            'E' => [0x1F, 0x10, 0x10, 0x1E, 0x10, 0x10, 0x1F],
            'H' => [0x11, 0x11, 0x11, 0x1F, 0x11, 0x11, 0x11],
            'I' => [0x0E, 0x04, 0x04, 0x04, 0x04, 0x04, 0x0E],
            'L' => [0x10, 0x10, 0x10, 0x10, 0x10, 0x10, 0x1F],
            'M' => [0x11, 0x1B, 0x15, 0x15, 0x11, 0x11, 0x11],
            'N' => [0x11, 0x19, 0x15, 0x13, 0x11, 0x11, 0x11],
            'O' => [0x0E, 0x11, 0x11, 0x11, 0x11, 0x11, 0x0E],
            'P' => [0x1E, 0x11, 0x11, 0x1E, 0x10, 0x10, 0x10],
            'R' => [0x1E, 0x11, 0x11, 0x1E, 0x14, 0x12, 0x11],
            'T' => [0x1F, 0x04, 0x04, 0x04, 0x04, 0x04, 0x04],
            'U' => [0x11, 0x11, 0x11, 0x11, 0x11, 0x11, 0x0E],
            'Y' => [0x11, 0x11, 0x0A, 0x04, 0x04, 0x04, 0x04],
            _ => [0; 7],
        }
    }
}
