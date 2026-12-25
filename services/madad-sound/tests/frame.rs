//! The message of 100 ms: what is written is read back the same, and a cut or broken message is refused as a whole.

use madad_sound::frame::{MAX_MESSAGE, MAX_PACKET, MAX_START_MS, PACKETS, is_piece, read, read_piece, write, write_piece};
use madad_sound::{Broken, Format, Packet, Side, Sound};

/// The first byte of a 20 ms wideband packet of one channel.
const TOC: u8 = 9 << 3;

fn opus(fill: u8, len: usize) -> Packet {
    let mut bytes = vec![fill; len];
    bytes[0] = TOC;
    Packet::new(Format::Opus, &bytes).unwrap()
}

fn plain(fill: u8) -> Packet {
    Packet::new(Format::Plain, &[fill; MAX_PACKET]).unwrap()
}

fn five() -> Vec<Packet> {
    (1..=5).map(|n| opus(n, 100 + usize::from(n))).collect()
}

fn message() -> Vec<u8> {
    write(Side::Them, 61_900, &five()).unwrap().as_ref().to_vec()
}

fn why(bytes: &[u8]) -> Option<Broken> {
    read(bytes).err()
}

#[test]
fn a_message_comes_back_as_it_was_written() {
    for side in [Side::Me, Side::Them] {
        for start in [0, 1, 20, 61_900, MAX_START_MS] {
            for count in 1..=PACKETS {
                let sent: Vec<Packet> = five().into_iter().take(count).collect();
                let message = read(write(side, start, &sent).unwrap().as_ref()).unwrap();
                assert_eq!((message.format(), message.side(), message.start_ms()), (Format::Opus, side, start));
                assert_eq!(message.end_ms(), start + 20 * count as u64);
                let got: Vec<&[u8]> = message.packets().collect();
                assert_eq!(got, sent.iter().map(AsRef::as_ref).collect::<Vec<_>>());
            }
        }
    }
}

/// The bytes themselves, so that a reader in another language can be held to the same example (README.md).
#[test]
fn the_layout_is_the_one_in_the_readme() {
    let packets = [Packet::new(Format::Opus, &[TOC, 0xaa]).unwrap(), Packet::new(Format::Opus, &[TOC, 0xbb, 0xcc]).unwrap()];
    let expected = [1, 1, 0, 0, 0, 0, 0, 0, 0xf1, 0xcc, 0, 2, 0x48, 0xaa, 0, 3, 0x48, 0xbb, 0xcc];
    assert_eq!(write(Side::Them, 61_900, &packets).unwrap().as_ref(), expected);
    let readme = include_str!("../README.md");
    let hex: Vec<String> = expected.iter().map(|byte| format!("{byte:02x}")).collect();
    assert!(readme.contains(&hex.join(" ")), "the example in README.md is another message");
}

#[test]
fn plain_samples_have_their_own_version() {
    let sent = [plain(7), plain(8)];
    let written = write(Side::Me, 40, &sent).unwrap();
    assert_eq!(written.as_ref()[..2], [2, 0]);
    let message = read(written.as_ref()).unwrap();
    assert_eq!((message.format(), message.end_ms()), (Format::Plain, 80));
    assert_eq!(message.packets().map(<[u8]>::len).collect::<Vec<_>>(), [MAX_PACKET; 2]);
    let full: Vec<Packet> = (0..5).map(plain).collect();
    assert_eq!(write(Side::Me, 0, &full).unwrap().as_ref().len(), MAX_MESSAGE);
}

/// The bytes of data/piece-opus.hex, which the app's half and the relay's half are both held to.
#[test]
fn the_sound_of_an_older_line_is_never_taken_for_the_sound_that_runs() {
    let packets: Vec<Packet> = (1..=5u8).map(|n| Packet::new(Format::Opus, &[TOC, n]).unwrap()).collect();
    let older = write_piece(Side::Them, 598_200, &packets).unwrap();
    let hex: String = older.as_ref().iter().map(|byte| format!("{byte:02x}")).collect();
    assert_eq!(hex, include_str!("../data/piece-opus.hex").trim_end());
    assert_eq!(read(older.as_ref()).err(), Some(Broken::Version(0x11)));
    let message = read_piece(older.as_ref()).unwrap();
    assert_eq!((message.format(), message.side(), message.start_ms(), message.end_ms()), (Format::Opus, Side::Them, 598_200, 598_300));
    assert_eq!(message.packets().collect::<Vec<_>>(), packets.iter().map(AsRef::as_ref).collect::<Vec<_>>());

    let runs = write(Side::Them, 598_200, &packets).unwrap();
    assert_eq!(read_piece(runs.as_ref()).err(), Some(Broken::Version(1)));
    assert_eq!(runs.as_ref()[1..], older.as_ref()[1..], "only the first byte is another one");
    assert_eq!(write_piece(Side::Me, 0, &[plain(7)]).unwrap().as_ref()[0], 0x12);
    assert_eq!((is_piece(older.as_ref()), is_piece(runs.as_ref()), is_piece(&[])), (true, false, false));
    assert_eq!(read_piece(&[0x13; 40]).err(), Some(Broken::Version(0x13)));
}

/// Cut at every byte. Behind a whole packet the rest is a shorter message, every other place is refused.
#[test]
fn a_cut_message_is_refused_or_is_whole_up_to_the_cut() {
    let whole = message();
    let mut ends = vec![10];
    for packet in five() {
        ends.push(ends.last().unwrap() + 2 + packet.as_ref().len());
    }
    for cut in 0..whole.len() {
        match why(&whole[..cut]) {
            None => assert!(cut > 10 && ends.contains(&cut), "cut at {cut} was read"),
            Some(Broken::Short) => assert!(cut < 10),
            Some(Broken::Count) => assert_eq!(cut, 10),
            Some(Broken::Length) => assert!(!ends.contains(&cut)),
            Some(other) => panic!("cut at {cut}: {other}"),
        }
    }
    // A byte too many: a sixth packet begins there, or behind fewer packets one whose length is cut.
    for (packets, reason) in [(5, Broken::Count), (4, Broken::Length)] {
        let mut longer = whole[..ends[packets]].to_vec();
        assert_eq!(why(&longer), None);
        longer.push(0);
        assert_eq!(why(&longer), Some(reason));
    }
}

#[test]
fn a_broken_message_says_why() {
    let with = |at: usize, value: u8| {
        let mut bytes = message();
        bytes[at] = value;
        why(&bytes)
    };
    assert_eq!(why(&[]), Some(Broken::Short));
    assert_eq!(with(0, 0), Some(Broken::Version(0)));
    assert_eq!(with(0, 3), Some(Broken::Version(3)));
    assert_eq!(with(1, 2), Some(Broken::Side(2)));
    assert_eq!(with(2, 0xff), Some(Broken::Start));
    assert_eq!(with(3, 0x20), Some(Broken::Start)); // 2^53
    assert_eq!(with(10, 0xff), Some(Broken::Length));
    // Opus bytes under the version of plain samples are not 20 ms of samples.
    assert_eq!(with(0, 2), Some(Broken::Packet));

    let mut nothing = message();
    (nothing[10], nothing[11]) = (0, 0);
    assert_eq!(why(&nothing), Some(Broken::Length));

    let mut six = message();
    six.extend_from_slice(&[0, 1, TOC]);
    assert_eq!(why(&six), Some(Broken::Count));

    let mut large = message()[..10].to_vec();
    large.extend_from_slice(&(MAX_PACKET as u16 + 1).to_be_bytes());
    large.extend_from_slice(&[TOC; MAX_PACKET + 1]);
    assert_eq!(why(&large), Some(Broken::Length));
}

#[test]
fn only_20_ms_of_one_channel_is_a_packet() {
    let opus = |bytes: &[u8]| Packet::new(Format::Opus, bytes).err();
    // Every configuration of RFC 6716, table 2, as one frame: 20 ms is the second of four for SILK, the second of two
    // for hybrid and the last of four for CELT.
    let whole: Vec<u8> = (0..32).filter(|config| opus(&[config << 3, 0]).is_none()).collect();
    assert_eq!(whole, [1, 5, 9, 13, 15, 19, 23, 27, 31]);
    // Two frames of 10 ms are 20 ms, two of 20 ms are not; many frames say their number in the second byte.
    assert_eq!(opus(&[8 << 3 | 1, 0]), None);
    assert_eq!(opus(&[TOC | 1, 0]), Some(Broken::Packet));
    assert_eq!(opus(&[8 << 3 | 3, 2, 0]), None);
    assert_eq!(opus(&[TOC | 3, 3, 0]), Some(Broken::Packet));
    assert_eq!(opus(&[TOC | 3]), Some(Broken::Packet));
    // Two channels.
    assert_eq!(opus(&[TOC | 4, 0]), Some(Broken::Packet));
    assert_eq!(opus(&[]), Some(Broken::Length));
    assert_eq!(opus(&[TOC; MAX_PACKET + 1]), Some(Broken::Length));
    assert_eq!(Packet::new(Format::Plain, &[0; MAX_PACKET - 2]).err(), Some(Broken::Packet));
}

#[test]
fn write_refuses_what_read_would_refuse() {
    let err = |start: u64, packets: &[Packet]| write(Side::Me, start, packets).err();
    assert_eq!(err(0, &[]), Some(Broken::Count));
    assert_eq!(err(MAX_START_MS + 1, &five()), Some(Broken::Start));
    let mut six = five();
    six.push(opus(6, 10));
    assert_eq!(err(0, &six), Some(Broken::Count));
    assert_eq!(err(0, &[opus(1, 10), plain(1)]), Some(Broken::Packet));
}

/// 200,000 messages of invented bytes: none of them panics, and what is read is whole.
#[test]
fn any_bytes_are_read_or_refused() {
    let mut seed = 0x2545_f491_4f6c_dd1d_u64;
    let mut next = move || {
        seed ^= seed << 13;
        seed ^= seed >> 7;
        seed ^= seed << 17;
        seed
    };
    let good = message();
    let mut reads = 0;
    for round in 0..200_000 {
        let mut bytes = good.clone();
        if round % 2 == 0 {
            bytes = (0..next() % 64).map(|_| next() as u8).collect();
            // Half of them get a right head, so that the packets are reached.
            for (at, value) in [1, 0, 0, 0].into_iter().enumerate().take(bytes.len()) {
                bytes[at] = value;
            }
        } else {
            for _ in 0..1 + next() % 3 {
                let at = next() as usize % 32;
                bytes[at] = next() as u8;
            }
        }
        if let Ok(message) = read(&bytes) {
            reads += 1;
            let count = message.packets().count();
            assert!((1..=PACKETS).contains(&count));
            assert_eq!(message.end_ms() - message.start_ms(), 20 * count as u64);
            assert_eq!(10 + message.packets().map(|packet| 2 + packet.len()).sum::<usize>(), bytes.len());
        }
    }
    assert!(reads > 1_000, "only {reads} were read, the test no longer reaches the packets");
}

/// The relay's and the desktop's WebSocket take over a block they can send from another task.
#[test]
fn a_written_message_can_be_handed_over() {
    fn owned<T: AsRef<[u8]> + Send + 'static>(_: &T) {}
    let written: Sound = write(Side::Me, 0, &five()).unwrap();
    owned(&written);
}
