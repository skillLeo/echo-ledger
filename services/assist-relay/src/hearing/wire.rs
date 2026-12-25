//! The connection of a captioned call: the server's half of a WebSocket that leaves no sound behind.
//!
//! The library behind `/v1/assist` hands received bytes out of a buffer it frees as it is, so pieces of a call would stay
//! in the memory of the process after the call. Here every byte is read into one buffer that is zero as soon as a message
//! has been taken out of it, and a message is refused by its length before it is read. The library still reads and writes
//! the head of each frame.

use std::io::Cursor;
use std::time::Duration;

use axum::extract::Request;
use axum::http::{HeaderMap, Method, StatusCode, header};
use axum::response::{IntoResponse, Response};
use hyper_util::rt::TokioIo;
use madad_sound::Sound;
use madad_sound::frame::MAX_MESSAGE;
use tokio::io::{AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt};
use tokio::time::timeout;
use tokio_tungstenite::tungstenite::handshake::derive_accept_key;
use tokio_tungstenite::tungstenite::protocol::frame::FrameHeader;
use tokio_tungstenite::tungstenite::protocol::frame::coding::{Control, Data, OpCode};
use zeroize::Zeroizing;

/// The longest text message, as the contract has it.
pub(super) const MAX_TEXT: usize = 64 * 1024;
/// The longest head of a frame.
const MAX_HEAD: usize = 14;
/// What a control frame may carry (RFC 6455, section 5.5).
const MAX_CONTROL: usize = 125;
/// The parts one message may come in. What is read is counted for each whole message, so its parts must have an end.
const MAX_PARTS: usize = 64;
/// The usual size of the buffer: more than the largest message of sound. It grows for a long text and shrinks again.
const BUFFER: usize = 8 * 1024;
/// An app that takes nothing for this long is gone.
const WRITE_WAIT: Duration = Duration::from_secs(5);
/// After its close frame a connection stays this long, so that the reason arrives, and takes this much at most: an app
/// that goes on sending is cut off.
const LINGER: Duration = Duration::from_secs(1);
const LINGER_BYTES: usize = 256 * 1024;

/// Something to read from and write to: the upgraded connection, or a pipe in a test.
pub trait Io: AsyncRead + AsyncWrite + Send + Unpin {}

impl<T: AsyncRead + AsyncWrite + Send + Unpin> Io for T {}

/// One message or control frame. Its bytes are zero once it is dropped, whatever they were.
pub(super) enum Frame {
    Text(Sound),
    Binary(Sound),
    Ping(Sound),
    Pong,
    /// With its code, when it has one.
    Close(Option<u16>),
}

/// Why nothing more can be read.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum Lost {
    /// The connection is gone.
    Gone,
    /// A message longer than it may be. It was not read.
    TooBig,
    /// Not a WebSocket frame of a client.
    Broken,
}

/// A connection that holds the ends of its frames and nothing older.
#[allow(missing_debug_implementations, reason = "sound is never printed")]
pub struct Wire {
    io: Box<dyn Io>,
    buffer: Zeroizing<Vec<u8>>,
    /// What was read and not yet taken: `buffer[start..end]`. Everything else in the buffer is zero.
    start: usize,
    end: usize,
    /// The parts of a message that came in pieces.
    parts: Option<Parts>,
}

struct Parts {
    text: bool,
    /// As long as the message may be, so that it never moves and leaves a copy behind.
    bytes: Zeroizing<Vec<u8>>,
    len: usize,
    count: usize,
}

impl Wire {
    pub fn new(io: Box<dyn Io>) -> Self {
        Wire {
            io,
            buffer: Zeroizing::new(vec![0; BUFFER]),
            start: 0,
            end: 0,
            parts: None,
        }
    }

    /// The next message or control frame. Nothing is lost when the wait for it is given up and started again.
    pub(super) async fn next(&mut self) -> Result<Frame, Lost> {
        loop {
            if let Some(frame) = self.take()? {
                return Ok(frame);
            }
            let read = self
                .io
                .read(&mut self.buffer[self.end..])
                .await
                .map_err(|_| Lost::Gone)?;
            if read == 0 {
                return Err(Lost::Gone);
            }
            self.end += read;
        }
    }

    /// The next frame out of the buffer. `None`: not all of it is there, and the buffer has room for more.
    fn take(&mut self) -> Result<Option<Frame>, Lost> {
        while self.start < self.end {
            let mut head = Cursor::new(&self.buffer[self.start..self.end]);
            let Some((header, len)) = FrameHeader::parse(&mut head).map_err(|_| Lost::Broken)?
            else {
                break;
            };
            let head = usize::try_from(head.position()).map_err(|_| Lost::Broken)?;
            let Some(mask) = header
                .mask
                .filter(|_| !(header.rsv1 || header.rsv2 || header.rsv3))
            else {
                return Err(Lost::Broken);
            };
            let most = match header.opcode {
                OpCode::Control(_) => MAX_CONTROL,
                OpCode::Data(Data::Text) => MAX_TEXT,
                OpCode::Data(Data::Binary) => MAX_MESSAGE,
                OpCode::Data(_) => self
                    .parts
                    .as_ref()
                    .map_or(0, |parts| parts.bytes.len() - parts.len),
            };
            let len = usize::try_from(len)
                .ok()
                .filter(|len| *len <= most)
                .ok_or(Lost::TooBig)?;
            if self.end - self.start < head + len {
                self.make_room(head + len);
                return Ok(None);
            }
            let from = self.start + head;
            let body = &mut self.buffer[from..from + len];
            for four in body.chunks_mut(mask.len()) {
                four.iter_mut()
                    .zip(mask)
                    .for_each(|(byte, mask)| *byte ^= mask);
            }
            let frame = join(&mut self.parts, &header, body);
            self.buffer[self.start..from + len].fill(0);
            self.start = from + len;
            if let Some(frame) = frame? {
                self.settle();
                return Ok(Some(frame));
            }
        }
        self.make_room(MAX_HEAD);
        Ok(None)
    }

    /// Room for a frame of `len` bytes from `start` on.
    fn make_room(&mut self, len: usize) {
        self.settle();
        if self.buffer.len() - self.start >= len {
            return;
        }
        let kept = self.end - self.start;
        if self.buffer.len() >= len {
            self.buffer.copy_within(self.start..self.end, 0);
            self.buffer[kept..self.end].fill(0);
        } else {
            let mut larger = Zeroizing::new(vec![0; len]);
            larger[..kept].copy_from_slice(&self.buffer[self.start..self.end]);
            self.buffer = larger;
        }
        (self.start, self.end) = (0, kept);
    }

    /// An empty buffer starts again at its front, in its usual size.
    fn settle(&mut self) {
        if self.start == self.end {
            (self.start, self.end) = (0, 0);
            if self.buffer.len() > BUFFER {
                self.buffer = Zeroizing::new(vec![0; BUFFER]);
            }
        }
    }

    pub(super) async fn text(&mut self, text: &str) -> Result<(), Lost> {
        self.send(OpCode::Data(Data::Text), text.as_bytes()).await
    }

    pub(super) async fn ping(&mut self) -> Result<(), Lost> {
        self.send(OpCode::Control(Control::Ping), &[]).await
    }

    pub(super) async fn pong(&mut self, payload: &Sound) -> Result<(), Lost> {
        self.send(OpCode::Control(Control::Pong), payload.as_ref())
            .await
    }

    async fn send(&mut self, opcode: OpCode, payload: &[u8]) -> Result<(), Lost> {
        let mut frame = Vec::with_capacity(MAX_HEAD + payload.len());
        let header = FrameHeader {
            is_final: true,
            opcode,
            ..FrameHeader::default()
        };
        header
            .format(payload.len() as u64, &mut frame)
            .map_err(|_| Lost::Broken)?;
        frame.extend_from_slice(payload);
        let sent = async {
            self.io.write_all(&frame).await?;
            self.io.flush().await
        };
        timeout(WRITE_WAIT, sent)
            .await
            .ok()
            .and_then(Result::ok)
            .ok_or(Lost::Gone)
    }

    /// Says why and ends the connection, while the call goes on.
    pub(super) fn close(self, code: u16, reason: &'static str) {
        tokio::spawn(self.goodbye(code, reason));
    }

    /// Says why and ends the connection. What the app still sends for a moment is read and thrown away: a connection
    /// closed with bytes unread is cut off, and the reason with it.
    pub(super) async fn goodbye(mut self, code: u16, reason: &'static str) {
        self.buffer.fill(0);
        self.parts = None;
        let payload = [&code.to_be_bytes(), reason.as_bytes()].concat();
        if self
            .send(OpCode::Control(Control::Close), &payload)
            .await
            .is_err()
        {
            return;
        }
        let _ = self.io.shutdown().await;
        let rest = async {
            let mut left = LINGER_BYTES;
            while let Ok(read @ 1..) = self.io.read(&mut self.buffer[..]).await
                && left > read
            {
                left -= read;
            }
        };
        let _ = timeout(LINGER, rest).await;
    }
}

/// The frame, or `None` when it is a part of a message whose end is still to come.
fn join(
    parts: &mut Option<Parts>,
    header: &FrameHeader,
    body: &[u8],
) -> Result<Option<Frame>, Lost> {
    let whole = |text: bool, bytes: &[u8]| {
        let bytes = Sound::from(bytes);
        if text {
            Frame::Text(bytes)
        } else {
            Frame::Binary(bytes)
        }
    };
    match (header.opcode, header.is_final) {
        (OpCode::Control(control), true) => Ok(Some(match control {
            Control::Ping => Frame::Ping(body.into()),
            Control::Pong => Frame::Pong,
            Control::Close => {
                Frame::Close(body.first_chunk().map(|code| u16::from_be_bytes(*code)))
            }
            Control::Reserved(_) => return Err(Lost::Broken),
        })),
        (OpCode::Data(Data::Continue), last) => {
            let part = parts.as_mut().ok_or(Lost::Broken)?;
            part.count += 1;
            if part.count > MAX_PARTS || (body.is_empty() && !last) {
                return Err(Lost::Broken);
            }
            part.bytes[part.len..part.len + body.len()].copy_from_slice(body);
            part.len += body.len();
            if !last {
                return Ok(None);
            }
            Ok(parts
                .take()
                .map(|part| whole(part.text, &part.bytes[..part.len])))
        }
        (OpCode::Data(kind @ (Data::Text | Data::Binary)), last) if parts.is_none() => {
            let text = kind == Data::Text;
            if last {
                return Ok(Some(whole(text, body)));
            }
            let mut bytes = Zeroizing::new(vec![0; if text { MAX_TEXT } else { MAX_MESSAGE }]);
            bytes[..body.len()].copy_from_slice(body);
            *parts = Some(Parts {
                text,
                bytes,
                len: body.len(),
                count: 1,
            });
            Ok(None)
        }
        _ => Err(Lost::Broken),
    }
}

/// Whether a request asks for a WebSocket.
pub(crate) fn is_upgrade(method: &Method, headers: &HeaderMap) -> bool {
    let names = |name, wanted: &str| {
        headers
            .get_all(name)
            .iter()
            .filter_map(|value| value.to_str().ok())
            .flat_map(|value| value.split(','))
            .any(|part| part.trim().eq_ignore_ascii_case(wanted))
    };
    method == Method::GET
        && names(header::CONNECTION, "upgrade")
        && names(header::UPGRADE, "websocket")
        && names(header::SEC_WEBSOCKET_VERSION, "13")
        && headers.contains_key(header::SEC_WEBSOCKET_KEY)
}

/// Answers a request that [`is_upgrade`], and hands its connection to `then` once the answer is out.
pub(crate) fn upgrade(mut request: Request, then: impl FnOnce(Wire) + Send + 'static) -> Response {
    let accept = request
        .headers()
        .get(header::SEC_WEBSOCKET_KEY)
        .map(|key| derive_accept_key(key.as_bytes()));
    let upgraded = hyper::upgrade::on(&mut request);
    tokio::spawn(async move {
        if let Ok(Ok(io)) = timeout(WRITE_WAIT, upgraded).await {
            then(Wire::new(Box::new(TokioIo::new(io))));
        }
    });
    let headers = [
        (header::CONNECTION, "upgrade".to_owned()),
        (header::UPGRADE, "websocket".to_owned()),
        (header::SEC_WEBSOCKET_ACCEPT, accept.unwrap_or_default()),
    ];
    (StatusCode::SWITCHING_PROTOCOLS, headers).into_response()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn frame(first: u8, payload: &[u8]) -> Vec<u8> {
        let mask = [9, 8, 7, 6];
        let mut frame = vec![first, 0x80 | 126];
        frame.extend((payload.len() as u16).to_be_bytes());
        frame.extend(mask);
        frame.extend(
            payload
                .iter()
                .zip(mask.iter().cycle())
                .map(|(byte, mask)| byte ^ mask),
        );
        frame
    }

    /// The buffer holds what is not taken yet and zeros, never a byte of a message that was taken, masked or not.
    #[tokio::test]
    async fn nothing_of_a_message_stays_in_the_buffer() {
        let (mut app, far) = tokio::io::duplex(1024 * 1024);
        let mut wire = Wire::new(Box::new(far));
        let long = vec![b'w'; 40_000];
        let mut sent = Vec::new();
        for n in 0..20 {
            sent.extend(frame(0x82, &[n + 1; 600]));
            sent.extend(frame(0x02, &[n + 1; 500]));
            sent.extend(frame(0x80, &[n + 1; 100]));
        }
        sent.extend(frame(0x81, &long));
        // The last one is not whole.
        sent.extend(&frame(0x82, &[77; 600])[..300]);
        app.write_all(&sent).await.unwrap();
        for n in 0..40 {
            let Ok(Frame::Binary(sound)) = wire.next().await else {
                panic!("sound")
            };
            assert_eq!(sound.as_ref(), [n / 2 + 1; 600]);
            let around = wire.buffer[..wire.start]
                .iter()
                .chain(&wire.buffer[wire.end..]);
            assert_eq!(around.filter(|byte| **byte != 0).count(), 0, "message {n}");
        }
        let Ok(Frame::Text(text)) = wire.next().await else {
            panic!("a text")
        };
        assert_eq!(text.as_ref(), long);
        assert_eq!(
            wire.buffer[..wire.start]
                .iter()
                .chain(&wire.buffer[wire.end..])
                .filter(|byte| **byte != 0)
                .count(),
            0
        );
        assert!(
            timeout(Duration::from_millis(50), wire.next())
                .await
                .is_err(),
            "the rest is still to come"
        );
        assert_eq!(
            (wire.end - wire.start, wire.buffer.len()),
            (300, BUFFER),
            "small again"
        );
    }

    /// A message has an end: without one, a connection would read on and on and nothing of it would be counted.
    #[tokio::test]
    async fn a_message_comes_in_64_parts_at_most_and_none_before_the_last_is_empty() {
        let read = async |parts: Vec<Vec<u8>>| {
            let (mut app, far) = tokio::io::duplex(1024 * 1024);
            app.write_all(&parts.concat()).await.unwrap();
            match Wire::new(Box::new(far)).next().await {
                Ok(Frame::Binary(sound)) => Ok(sound.as_ref().len()),
                Ok(_) => panic!("not sound"),
                Err(lost) => Err(lost),
            }
        };
        let parts = |count: usize| {
            let middle = std::iter::repeat_n(frame(0x00, b"s"), count - 2);
            std::iter::once(frame(0x02, b"s"))
                .chain(middle)
                .chain([frame(0x80, b"")])
                .collect()
        };
        assert_eq!(read(parts(64)).await, Ok(63));
        assert_eq!(read(parts(65)).await, Err(Lost::Broken));
        let empty = vec![frame(0x02, b"s"), frame(0x00, b"")];
        assert_eq!(read(empty).await, Err(Lost::Broken));
    }
}
