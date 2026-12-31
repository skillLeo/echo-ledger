<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Support;

/**
 * Small sound and video files, built byte by byte: the boxes of MP4, M4A and 3GP, the elements of WebM and Matroska,
 * the pages of Ogg, the tags and frames of MP3 and AAC. The parts that say what a file holds are as each format writes
 * them; the sound and the pictures themselves are random bytes.
 */
final class MediaBytes
{
    // ---- Whole files -----------------------------------------------------------------------------------------------

    /** An M4A with a cover picture, which is a tag there and no track. */
    public static function m4a(): string
    {
        return self::ftyp().self::moov(['soun'], self::cover()).self::mdat();
    }

    /** A video as a phone or a meeting app saves it: pictures and their sound. */
    public static function video(): string
    {
        return self::ftyp('isom').self::moov(['vide', 'soun']).self::mdat(900);
    }

    /**
     * An MP4 in fragments, as a browser's recorder writes it: the tracks first, then pieces of samples.
     *
     * @param  list<string>  $kinds  one track of each
     */
    public static function fragmented(array $kinds): string
    {
        $piece = self::box('moof', self::box('mfhd', str_repeat("\0", 8)).self::box('traf', self::box('tfhd', str_repeat("\0", 8)))).self::mdat();

        return self::ftyp('iso5').self::moov($kinds, self::box('mvex', self::box('trex', str_repeat("\0", 24)))).$piece.$piece.self::box('mfra');
    }

    /** A WebM of these tracks: as a recorder writes it live (no sizes, no index), or as a program saves it. */
    public static function webm(string $tracks, bool $live = true): string
    {
        $tracks = self::segmentInfo().self::element('1654ae6b', $tracks);

        return self::ebml().($live
            ? self::openElement('18538067', $tracks.self::cluster(live: true).self::cluster(live: true))
            : self::element('18538067', self::element('114d9b74', str_repeat("\0", 20)).self::element('ec', str_repeat("\0", 60)).$tracks
                .self::cluster().self::cluster().self::element('1c53bb6b', str_repeat("\0", 30))));
    }

    /** An Ogg Opus recording: the page that names it, its tags, then the sound. */
    public static function opus(int $stream = 7): string
    {
        return self::page(self::opusHead(), 2, $stream).self::page('OpusTags'.str_repeat('x', 40), 0, $stream).self::page(random_bytes(300), 0, $stream)
            .self::page(random_bytes(700), 0, $stream).self::page(random_bytes(100), 4, $stream);
    }

    public static function flac(): string
    {
        return "fLaC\0\0\0\x22".random_bytes(900);
    }

    public static function wav(): string
    {
        return 'RIFF'.pack('V', 116).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', 80).random_bytes(80);
    }

    // ---- MP4, M4A, 3GP, QuickTime ----------------------------------------------------------------------------------

    /** One box; a wide one writes its size in 64 bits. */
    public static function box(string $type, string $payload = '', bool $wide = false): string
    {
        return $wide ? pack('N', 1).$type.pack('J', 16 + strlen($payload)).$payload : pack('N', 8 + strlen($payload)).$type.$payload;
    }

    public static function ftyp(string $brand = 'M4A '): string
    {
        return self::box('ftyp', $brand.pack('N', 0).$brand.'isomiso2');
    }

    /** The samples of every track. */
    public static function mdat(int $length = 400): string
    {
        return self::box('mdat', random_bytes($length));
    }

    /** @param  list<string>  $kinds  one track of each: soun, vide ... */
    public static function moov(array $kinds, string $more = ''): string
    {
        return self::box('moov', self::box('mvhd', str_repeat("\0", 100)).implode('', array_map(fn (string $kind): string => self::trak($kind), $kinds)).$more);
    }

    /** A track; [$inside] stands behind the tables of its samples. */
    public static function trak(string $kind, string $inside = ''): string
    {
        return self::box('trak', self::box('tkhd', str_repeat("\0", 84)).self::box('edts', self::box('elst', str_repeat("\0", 20)))
            .self::box('mdia', self::box('mdhd', str_repeat("\0", 24)).self::hdlr($kind)
                .self::box('minf', self::box('stbl', self::box('stsd', str_repeat("\0", 60))).$inside)));
    }

    /** The box that says what a track is. */
    public static function hdlr(string $kind): string
    {
        return self::box('hdlr', str_repeat("\0", 8).$kind.str_repeat("\0", 12)."Handler\0");
    }

    public static function cover(): string
    {
        $picture = self::box('covr', self::box('data', pack('NN', 13, 0)."\xFF\xD8\xFF".random_bytes(3000)));

        return self::box('udta', self::box('meta', "\0\0\0\0".self::hdlr('mdir').self::box('ilst', $picture)));
    }

    // ---- WebM, Matroska --------------------------------------------------------------------------------------------

    /** One element: its id, how long it is, what it holds. */
    public static function element(string $id, string $payload = ''): string
    {
        return hex2bin($id).self::number(strlen($payload)).$payload;
    }

    /** One that does not say how long it is: a size of ones, over [$bytes] bytes. */
    public static function openElement(string $id, string $payload = '', int $bytes = 8): string
    {
        return hex2bin($id).substr(pack('J', (1 << 7 * $bytes + 1) - 1), -$bytes).$payload;
    }

    /** A size in as few bytes as it takes; the zeros in front of its first one say how many. */
    public static function number(int $value): string
    {
        $bytes = 1;
        while ($value >= (1 << 7 * $bytes) - 1) {
            $bytes++;
        }

        return substr(pack('J', $value | 1 << 7 * $bytes), -$bytes);
    }

    public static function ebml(string $kind = 'webm'): string
    {
        return self::element('1a45dfa3', self::element('4286', "\x01").self::element('4282', $kind));
    }

    /** A track: type 1 is video, 2 is audio. */
    public static function track(int $type, string $more = ''): string
    {
        $settings = $type === 2 ? self::element('e1', self::element('b5', pack('G', 48000.0)).self::element('9f', "\x01")) : '';

        return self::element('ae', self::element('d7', "\x01").self::element('73c5', "\x01").self::element('83', chr($type))
            .self::element('86', $type === 2 ? 'A_OPUS' : 'V_VP8').$settings.$more);
    }

    /** How large a track's pictures are. */
    public static function pictureSize(): string
    {
        return self::element('e0', self::element('b0', "\x02\x80").self::element('ba', "\x01\xE0"));
    }

    public static function cluster(string $more = '', bool $live = false): string
    {
        $blocks = self::element('e7', "\0\x01").self::element('a3', "\x81\0\0\x80".random_bytes(40)).self::element('a3', "\x81\0\x14\x80".random_bytes(40)).$more;

        return $live ? self::openElement('1f43b675', $blocks) : self::element('1f43b675', $blocks);
    }

    private static function segmentInfo(): string
    {
        return self::element('1549a966', self::element('2ad7b1', "\x0F\x42\x40").self::element('4d80', 'x'));
    }

    // ---- Ogg -------------------------------------------------------------------------------------------------------

    /** One page; flag 2 says that it starts a stream, 4 that it ends one. */
    public static function page(string $payload, int $flags = 0, int $stream = 7): string
    {
        $lengths = str_repeat("\xFF", intdiv(strlen($payload), 255)).chr(strlen($payload) % 255);

        return "OggS\0".chr($flags).pack('P', 0).pack('V', $stream).pack('V', 0).pack('V', 0).chr(strlen($lengths)).$lengths.$payload;
    }

    public static function opusHead(): string
    {
        return "OpusHead\x01\x01".pack('v', 312).pack('V', 48000).pack('v', 0)."\0";
    }

    public static function theoraHead(): string
    {
        return "\x80theora\x03\x02\x01".random_bytes(34);
    }

    // ---- MP3, AAC --------------------------------------------------------------------------------------------------

    /** Frames of MP3 or MP2: the second and third byte say the kind, the bit rate and the sample rate, so also the length. */
    public static function mp3(int $frames = 6, int $kind = 0xFB, int $rate = 0x90, int $length = 417): string
    {
        return str_repeat("\xFF".chr($kind).chr($rate)."\0".str_repeat("\xAA", $length - 4), $frames);
    }

    /** Frames of AAC, each with its length in its head. */
    public static function aac(int $frames = 6, int $length = 200, int $kind = 0xF1): string
    {
        $head = "\xFF".chr($kind)."\x4C".chr(0x80 | $length >> 11).chr($length >> 3 & 255).chr(($length & 7) << 5 | 0x1F)."\xFC";

        return str_repeat($head.str_repeat("\x11", $length - 7), $frames);
    }

    /** An ID3 tag of [$length] bytes behind its head; with a foot when [$flags] say so. */
    public static function id3(int $length, int $flags = 0, int $version = 3): string
    {
        $size = chr($length >> 21 & 127).chr($length >> 14 & 127).chr($length >> 7 & 127).chr($length & 127);

        return 'ID3'.chr($version)."\0".chr($flags).$size.str_repeat('P', $length).(($flags & 0x10) !== 0 ? str_repeat('3', 10) : '');
    }
}
