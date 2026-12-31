<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Models\Recording;
use App\Services\Storage\RecordingFiles;
use Generator;
use Illuminate\Support\Facades\Cache;
use SplFileObject;
use Throwable;
use UnexpectedValueException;

/**
 * Whether a recording's file holds sound and nothing else: only such a file goes out through a share link. The bytes
 * of the file say so, never its name or its stored type.
 *
 * Every track of an MP4, M4A, 3GP, WebM or Matroska file and every stream of an Ogg file must be sound; FLAC, WAV, AMR,
 * MP3 and AAC hold nothing else and are known by how they start. A cover picture is a tag there, not a track. What is
 * cut off, strange or unknown is not sound only (an Ogg recording may have a gap or a torn end, as a phone that was
 * switched off leaves it). The parts that say what is inside are read, the sound itself is stepped over or looked
 * through in blocks: the file is never whole in memory.
 */
final class SoundOnly
{
    /** Part of the name every answer is kept under: raised with the rules below, no answer of older rules is used. */
    private const RULES = 1;

    /** How long an answer is kept: the file behind it never changes. */
    private const KEPT_DAYS = 30;

    /** How long a file that could not be opened or decrypted is left alone before it is tried again. */
    private const FAULT_MINUTES = 5;

    /** Kinds that hold sound only, by their first bytes: FLAC, WAV (RF64 past 4 GB), AMR. */
    private const SOUND = '/^(?:fLaC[\x00\x80]\x00\x00\x22|(?:RIFF|RF64).{4}WAVE|#!AMR(?:-WB)?(?:_MC1\.0)?\n)/s';

    /** How a stream of sound starts in an Ogg file: Opus, Vorbis, FLAC, Speex. */
    private const OGG_SOUND = '/^(?:OpusHead|\x01vorbis|\x7FFLAC|Speex {3})/';

    /** What every Ogg page starts with: its flags, its stream's number, how many lengths follow. */
    private const OGG_HEAD = 27;

    /** The longest way to the name of a stream: a page's head, 255 lengths, and the eight bytes of the name. */
    private const OGG_PAGE = self::OGG_HEAD + 255 + 8;

    private const MOST_OGG_STREAMS = 1000;

    /** MP4: the boxes that lead to what a track is. Each must hold the next at least once, and every one is looked at. */
    private const MP4_WAY = ['' => 'moov', 'moov' => 'trak', 'trak' => 'mdia', 'mdia' => 'hdlr'];

    /** MP4: boxes with tracks in them (packed ones too), which stand nowhere else than on that way. */
    private const MP4_TRACKS = ['moov', 'trak', 'cmov', 'hoov'];

    /** MP4: what a track of pictures, a still picture and its transparency say they are. */
    private const MP4_PICTURES = ['vide', 'pict', 'auxv'];

    /** WebM and Matroska: the elements that matter here, by their ids. */
    private const SEGMENT = '18538067';

    private const CLUSTER = '1f43b675';

    private const TRACKS = '1654ae6b';

    private const TRACK = 'ae';

    private const TRACK_TYPE = '83';

    private const TRACK_VIDEO = 'e0';

    /** MP3 and MP2: kbit/s by version (1, or 2 and 2.5) and layer. */
    private const KBITS = [
        '1.2' => [0, 32, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 384, 0],
        '1.3' => [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0],
        '2' => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160, 0],
    ];

    /** Bytes read at once: while stepping from part to part, and while looking through the whole file. */
    private const WINDOW = 8 * 1024;

    private const BLOCK = 1024 * 1024;

    /**
     * Boxes, elements and pages one file may have. The longest recording there is (a day, 50 pages a second) has
     * 4,320,000; more would only keep the server busy.
     */
    private const MOST_PARTS = 5_000_000;

    private int $parts = 0;

    /** The bytes read last and where they stand: small parts that follow each other are read together. */
    private string $window = '';

    private int $windowAt = 0;

    private function __construct(private readonly SplFileObject $file, private readonly int $size) {}

    /**
     * The answer for a ready recording. It is kept, so the first visit reads the file and no other does (a player asks
     * for many ranges of it). The name it is kept under says which file was read: a recording whose file is replaced is
     * looked at again, and no answer is another recording's.
     */
    public static function of(Recording $recording): bool
    {
        $kept = 'share-sound:'.hash('sha256', implode('|', [self::RULES, $recording->id, $recording->fileRecordingId(), $recording->stored_path,
            $recording->sha256, $recording->declared_size_bytes]));
        try {
            return Cache::remember($kept, now()->addDays(self::KEPT_DAYS), fn (): string => self::read($recording) ? 'yes' : 'no') === 'yes';
        } catch (Throwable $e) {
            // The file does not decrypt, or the storage does not answer: it is not given out, and tried again in a while
            // instead of at every visit.
            report($e);
            Cache::put($kept, 'no', now()->addMinutes(self::FAULT_MINUTES));

            return false;
        }
    }

    /** Whether [$file] holds sound only, read from its start to its end. */
    public static function in(SplFileObject $file): bool
    {
        try {
            return (new self($file, (int) $file->fstat()['size']))->holdsSoundOnly();
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    /** Decrypts the recording to a private temp file for as long as it is read, as playing it does. */
    private static function read(Recording $recording): bool
    {
        $plain = RecordingFiles::tempPath('sound');
        try {
            app(RecordingFiles::class)->decryptToFile((string) $recording->stored_path, $plain, $recording->fileRecordingId());

            return self::in(new SplFileObject($plain, 'rb'));
        } finally {
            @unlink($plain);
        }
    }

    /**
     * FLAC, WAV, AMR, MP3 and AAC are known by how they start and not read to their end: no program writes pictures
     * behind such a start, and an MP3 with a damaged frame or a second tag further on is as much sound as any other.
     */
    private function holdsSoundOnly(): bool
    {
        $start = $this->behindTags();
        $head = $this->bytes($start, min(16, $this->size - $start));

        return match (true) {
            preg_match(self::SOUND, $head) === 1 => true,
            $start === 0 && substr($head, 4, 4) === 'ftyp' => $this->mp4('', 0, $this->size) && ! $this->mp4NamesPictures(),
            $start === 0 && str_starts_with($head, "\x1A\x45\xDF\xA3") => $this->matroska(),
            $start === 0 && str_starts_with($head, "OggS\0") => $this->ogg(),
            default => $this->mpegSound($start),
        };
    }

    // ---- MP4, M4A, 3GP ---------------------------------------------------------------------------------------------

    /**
     * The boxes from [$at] to [$end], inside a [$parent] ('' for the file itself): those on the way to a track's handler
     * are opened, and each handler must say sound; the others are stepped over by their size. So a moov at the end, a
     * second one and any number of tracks are all looked at, and a file in fragments (moof) is one like any other.
     */
    private function mp4(string $parent, int $at, int $end): bool
    {
        $next = self::MP4_WAY[$parent];
        $found = false;
        while ($at < $end) {
            $this->count();
            $head = $this->bytes($at, 8);
            [$size, $type, $from] = [(int) unpack('N', $head)[1], substr($head, 4), $at + 8];
            if ($size === 1) {
                // A size past 32 bits follows the type.
                $size = (int) unpack('J', $this->bytes($from, 8))[1];
                $from += 8;
            } elseif ($size === 0 && $parent === '') {
                // The file's last box may leave its size open.
                $size = $end - $at;
            }
            if ($size < $from - $at || $size > $end - $at) {
                return false;
            }
            if ($type === $next) {
                $found = $type === 'hdlr' ? $at + $size >= $from + 12 && $this->bytes($from + 8, 4) === 'soun' : $this->mp4($type, $from, $at + $size);
            }
            if ($type === $next ? ! $found : in_array($type, self::MP4_TRACKS, true)) {
                return false;
            }
            $at += $size;
        }

        return $found;
    }

    /** Whether pictures are named anywhere in the file, also inside a box that is stepped over. */
    private function mp4NamesPictures(): bool
    {
        foreach ($this->places('hdlr', 16) as $handler) {
            if (in_array(substr($handler, 12), self::MP4_PICTURES, true)) {
                return true;
            }
        }

        return false;
    }

    // ---- WebM, Matroska --------------------------------------------------------------------------------------------

    /**
     * Every list of tracks in the file must hold sound tracks only. The segment and its clusters are read on inside (a
     * recording made live does not say how long they are); everything else is stepped over by its size.
     */
    private function matroska(): bool
    {
        [$at, $ends, $found] = [0, [$this->size], false];
        while ($at < $this->size) {
            while ($at === end($ends)) {
                array_pop($ends);
            }
            [$id, $from, $to] = $this->element($at, (int) end($ends));
            if ($id === self::SEGMENT || $id === self::CLUSTER) {
                $at = $from;
                if ($to !== null) {
                    $ends[] = $to;
                }

                continue;
            }
            if ($to === null || ($id === self::TRACKS && ! $this->tracksAreSound($from, $to))) {
                return false;
            }
            $found = $found || $id === self::TRACKS;
            $at = $to;
        }

        return $found;
    }

    private function tracksAreSound(int $at, int $end): bool
    {
        $found = false;
        foreach ($this->elements($at, $end) as [$id, $from, $to]) {
            if ($id === self::TRACK && ! ($found = $this->trackIsSound($from, $to))) {
                return false;
            }
        }

        return $found;
    }

    /** A track of sound says type 2 (as often as it says a type) and nothing about a picture. */
    private function trackIsSound(int $at, int $end): bool
    {
        $found = false;
        foreach ($this->elements($at, $end) as [$id, $from, $to]) {
            if ($id === self::TRACK_VIDEO) {
                return false;
            }
            if ($id === self::TRACK_TYPE && ! ($found = $to - $from <= 8 && ltrim($this->bytes($from, $to - $from), "\0") === "\x02")) {
                return false;
            }
        }

        return $found;
    }

    /**
     * The elements from [$at] to [$end], one after the other; each must say where it ends.
     *
     * @return Generator<int, array{string, int, int}> its id, where what it holds starts, where it ends
     */
    private function elements(int $at, int $end): Generator
    {
        while ($at < $end) {
            [$id, $from, $to] = $this->element($at, $end);
            $at = $to ?? throw new UnexpectedValueException('An element does not say where it ends.');
            yield [$id, $from, $at];
        }
    }

    /**
     * The element at [$at], which ends at [$end] at the latest. Its id and its size are numbers whose first byte says how
     * long they are, by the zeros it starts with.
     *
     * @return array{string, int, int|null} its id, where what it holds starts, where it ends (null: it does not say)
     */
    private function element(int $at, int $end): array
    {
        $this->count();
        $head = str_pad($this->bytes($at, min(12, $this->size - $at)), 13, "\0");
        $length = static fn (string $byte): int => (int) strpos(sprintf('%08b1', ord($byte)), '1') + 1;
        $idLength = $length($head[0]);
        $sizeLength = $idLength <= 4 ? $length($head[$idLength]) : 9;
        $from = $at + $idLength + $sizeLength;
        if ($sizeLength > 8 || $from > $end) {
            throw new UnexpectedValueException('No element starts here.');
        }
        // A size of ones only says that it is not known.
        $open = (1 << 7 * $sizeLength) - 1;
        $size = (int) unpack('J', str_pad(substr($head, $idLength, $sizeLength), 8, "\0", STR_PAD_LEFT))[1] & $open;
        if ($size !== $open && $size > $end - $from) {
            throw new UnexpectedValueException('An element ends outside of the one that holds it.');
        }

        return [bin2hex(substr($head, 0, $idLength)), $from, $size === $open ? null : $from + $size];
    }

    // ---- Ogg -------------------------------------------------------------------------------------------------------

    /**
     * Every stream in the file must start with the name of a kind of sound: the page that says it starts one, and the
     * first page with a number not met before. Pages are looked for everywhere, so a gap in a recording or a torn last
     * page does no harm, and a second stream further on is met as well.
     */
    private function ogg(): bool
    {
        $streams = [];
        foreach ($this->places("OggS\0", self::OGG_PAGE) as $page) {
            if (strlen($page) < self::OGG_HEAD) {
                // The file ends inside this page's head: no player can read anything of it.
                break;
            }
            $number = bin2hex(substr($page, 14, 4));
            if ((ord($page[5]) & 2) === 0 && isset($streams[$number])) {
                continue;
            }
            if (preg_match(self::OGG_SOUND, substr($page, self::OGG_HEAD + ord($page[26]), 8)) !== 1 || count($streams) >= self::MOST_OGG_STREAMS) {
                return false;
            }
            $streams[$number] = true;
        }

        return $streams !== [];
    }

    // ---- MP3, MP2, AAC ---------------------------------------------------------------------------------------------

    /** Where the file starts behind the ID3 tags (title, cover) in front of it. */
    private function behindTags(): int
    {
        $at = 0;
        while (str_starts_with($tag = $this->bytes($at, 10), 'ID3')) {
            $this->count();
            // Its size is four times seven bits, and counts neither the ten bytes in front nor the ten of a foot.
            [$a, $b, $c, $d] = array_map(ord(...), str_split(substr($tag, 6)));
            $at += 10 + (($a & 127) << 21 | ($b & 127) << 14 | ($c & 127) << 7 | $d & 127) + ((ord($tag[5]) & 0x10) !== 0 ? 10 : 0);
        }

        return $at;
    }

    /** Whether frames of sound follow each other from [$at] on: three of them, or all there are. */
    private function mpegSound(int $at): bool
    {
        // Some programs leave zeros between the tag and the sound.
        $at += strspn($this->bytes($at, min(4096, $this->size - $at)), "\0");
        for ($frame = 0; $frame < 3 && ($frame === 0 || $at < $this->size); $frame++) {
            $length = self::frameLength($this->bytes($at, 6));
            if ($length === 0 || $length > $this->size - $at) {
                return false;
            }
            $at += $length;
        }

        return true;
    }

    /** How long the frame is whose first six bytes these are; 0 when they start none. */
    private static function frameLength(string $head): int
    {
        [$sync, $kind, $rate, $c, $d, $e] = array_map(ord(...), str_split($head));
        if ($sync !== 0xFF || $kind < 0xE0) {
            return 0;
        }
        if (($kind & 0xF6) === 0xF0) {
            // AAC writes the length down.
            $length = ($c & 3) << 11 | $d << 3 | $e >> 5;

            return ($rate >> 2 & 15) <= 12 && $length >= 7 ? $length : 0;
        }
        $version = [2.5, 0, 2, 1][$kind >> 3 & 3];
        $layer = 4 - ($kind >> 1 & 3);
        $hertz = [44100, 48000, 32000, 0][$rate >> 2 & 3];
        $kbits = self::KBITS[$version === 1 ? '1.'.$layer : '2'][$rate >> 4] ?? 0;
        if ($version === 0 || $layer < 2 || $layer > 3 || $hertz === 0 || $kbits === 0) {
            return 0;
        }

        return intdiv(($version === 1 || $layer === 2 ? 144_000 : 72_000) * $kbits, intdiv($hertz, $version === 2.5 ? 4 : $version)) + ($rate >> 1 & 1);
    }

    // ---- The file --------------------------------------------------------------------------------------------------

    /** The [$length] bytes from [$at] on; a file that ends before is cut off. */
    private function bytes(int $at, int $length): string
    {
        if ($at < $this->windowAt || $at + $length > $this->windowAt + strlen($this->window)) {
            $this->window = $this->file->fseek($at) === 0 ? (string) $this->file->fread(max($length, self::WINDOW)) : '';
            $this->windowAt = $at;
        }
        $bytes = substr($this->window, $at - $this->windowAt, $length);
        if ($bytes === '' || strlen($bytes) !== $length) {
            throw new UnexpectedValueException('The file ends too early.');
        }

        return $bytes;
    }

    /**
     * Every place in the file where [$mark] stands: the [$length] bytes from there on, fewer at the file's end.
     *
     * @return Generator<int, string>
     */
    private function places(string $mark, int $length): Generator
    {
        for ($at = 0; $at < $this->size; $at += self::BLOCK) {
            // Long enough for a place at the block's last byte; those behind it are the next block's.
            $block = $this->bytes($at, min(self::BLOCK + $length - 1, $this->size - $at));
            for ($place = strpos($block, $mark); $place !== false && $place < self::BLOCK; $place = strpos($block, $mark, $place + 1)) {
                $this->count();
                yield substr($block, $place, $length);
            }
        }
    }

    private function count(): void
    {
        if (++$this->parts > self::MOST_PARTS) {
            throw new UnexpectedValueException('The file has too many parts.');
        }
    }
}
