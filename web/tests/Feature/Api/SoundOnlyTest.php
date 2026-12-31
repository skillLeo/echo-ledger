<?php

declare(strict_types=1);

use App\Services\Sharing\SoundOnly;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\MediaBytes as Media;

/*
 * SoundOnly: whether a file holds sound and nothing else, read from its bytes (what goes out through a share link is
 * ShareSoundOnlyTest's). Every file here is built in the test (Support/MediaBytes). A test puts many of them side by
 * side under names, so a red one says which file got another answer.
 */

function holdsSoundOnly(string $bytes): bool
{
    $file = new SplTempFileObject(-1);
    if ($bytes !== '') {
        $file->fwrite($bytes);
    }

    return SoundOnly::in($file);
}

/**
 * @param  array<string, string>  $files
 * @return list<string> the names of those that hold sound only
 */
function soundAmong(array $files): array
{
    return array_keys(array_filter($files, holdsSoundOnly(...)));
}

/** @return list<int> the lengths at which the start of this file, cut off there, holds sound only */
function soundWhenCutAt(string $bytes): array
{
    return array_values(array_filter(range(0, strlen($bytes) - 1), fn (int $length): bool => holdsSoundOnly(substr($bytes, 0, $length))));
}

/** A file on disk for as long as [$look] looks at it. */
function soundFileOnDisk(Closure $write, Closure $look): void
{
    $path = (string) tempnam(sys_get_temp_dir(), 'el-sound');
    try {
        $write($path);
        $look(new SplFileObject($path, 'rb'));
    } finally {
        @unlink($path);
    }
}

describe('a file of sound', function () {
    it('passes: what the apps and a browser record', function () {
        $files = [
            'Ogg Opus, from the phone and the computer' => Media::opus(),
            'Ogg Opus, its first page and sound' => Fixtures::audio(4000),
            'FLAC, from the computer' => Media::flac(),
            'M4A, from the phone: tracks at the end, tags in a meta box' => Media::ftyp('mp42').Media::mdat()
                .Media::moov(['soun'], Media::box('meta', Media::hdlr('mdta').Media::box('keys', str_repeat("\0", 8)))),
            'WebM, the sound the phone takes out of a video' => Media::webm(Media::track(2), live: false),
            'WebM, from a browser' => Media::webm(Media::track(2)),
            'MP4 in fragments, from a browser' => Media::fragmented(['soun']),
            'AAC, from a browser' => Media::aac(),
            'WAV, a voice note' => Media::wav(),
        ];

        expect(soundAmong($files))->toBe(array_keys($files));
    });

    it('passes: what people import, with a title and a cover too', function () {
        $files = [
            'M4A with a cover' => Media::m4a(),
            'M4A with a cover, tracks at the end' => Media::ftyp().Media::mdat().Media::moov(['soun'], Media::cover()),
            'M4A with a size of 64 bits' => Media::ftyp().Media::box('mdat', random_bytes(300), wide: true).Media::moov(['soun']),
            'M4A whose last box has no size' => Media::ftyp().Media::moov(['soun']).pack('N', 0).'mdat'.random_bytes(333),
            'M4A with two tracks of sound' => Media::ftyp().Media::moov(['soun', 'soun']).Media::mdat(),
            'M4A with boxes only its maker knows' => Media::ftyp().Media::box('beam', random_bytes(20)).Media::box('uuid', random_bytes(40)).Media::moov(['soun'])
                .Media::box('free', str_repeat("\0", 90)).Media::mdat(),
            '3GP' => Media::ftyp('3gp4').Media::moov(['soun']).Media::mdat(),
            'QuickTime' => Media::ftyp('qt  ').Media::box('wide').Media::box('moov', Media::trak('soun', Media::hdlr('alis'))).Media::mdat(),
            'Matroska' => Media::ebml('matroska').Media::element('18538067', Media::element('1654ae6b', Media::track(2).Media::track(2)).Media::cluster()),
            'WebM, only the clusters say their size' => Media::ebml().Media::openElement('18538067', Media::element('1654ae6b', Media::track(2)).Media::cluster()),
            'WebM, open sizes of one byte' => Media::ebml().Media::openElement('18538067', Media::element('1654ae6b', Media::track(2))
                .Media::openElement('1f43b675', Media::element('e7', "\0"), 1), 1),
            'WebM, the type in two bytes' => Media::webm(Media::element('ae', Media::element('83', "\0\x02"))),
            'Ogg Vorbis' => Media::page("\x01vorbis".str_repeat("\0", 23), 2).Media::page(random_bytes(80)),
            'Ogg FLAC' => Media::page("\x7FFLAC\x01\0".str_repeat("\0", 40), 2).Media::page(random_bytes(80)),
            'Ogg Speex' => Media::page('Speex   '.str_repeat("\0", 72), 2).Media::page(random_bytes(80)),
            'Ogg, two recordings one behind the other' => Media::opus(7).Media::opus(9),
            'FLAC without tags' => "fLaC\x80\0\0\x22".random_bytes(900),
            'FLAC behind a tag' => Media::id3(500).Media::flac(),
            'WAV past 4 GB' => 'RF64'.pack('V', 0xFFFFFFFF).'WAVEds64'.random_bytes(80),
            'AMR' => "#!AMR\n".random_bytes(80),
            'AMR, wide band' => "#!AMR-WB\n".random_bytes(80),
            'MP3' => Media::mp3(),
            'MP3 behind a tag' => Media::id3(2000).Media::mp3(),
            'MP3 behind a tag with a foot' => Media::id3(300, 0x10, 4).Media::mp3(),
            'MP3 behind two tags' => Media::id3(20).Media::id3(700).Media::mp3(),
            'MP3 behind a tag and zeros' => Media::id3(20).str_repeat("\0", 700).Media::mp3(),
            'MP3 in front of a tag' => Media::mp3().'TAG'.str_repeat("\0", 125),
            'MP3 with a damaged frame further on' => Media::mp3().random_bytes(90).Media::mp3(),
            'MP3, two files joined, each behind a tag' => Media::id3(20).Media::mp3().Media::id3(30).Media::mp3(),
            'MP3 of one frame' => Media::mp3(1),
            'MP3, a frame one byte longer' => Media::mp3(1, 0xFB, 0x92, 418).Media::mp3(),
            'MP3, 64 kbit/s at 48 kHz' => Media::mp3(5, 0xFB, 0x54, 192),
            'MP3, 64 kbit/s at 24 kHz' => Media::mp3(5, 0xF3, 0x84, 192),
            'MP3, 8 kbit/s at 8 kHz' => Media::mp3(5, 0xE3, 0x18, 72),
            'MP2' => Media::mp3(5, 0xFD, 0x84, 384),
            'AAC behind a tag' => Media::id3(73).Media::aac(),
            'AAC, the older kind' => Media::aac(6, 371, 0xF9),
        ];

        expect(soundAmong($files))->toBe(array_keys($files));
    });

    it('passes with a gap or a torn end, as a phone that was switched off leaves an Ogg recording', function () {
        $opus = Media::opus();
        $files = [
            'a gap' => substr($opus, 0, 150).random_bytes(60).substr($opus, 260),
            'torn inside its last page' => substr($opus, 0, -30),
            'torn inside the head of a page' => $opus.substr(Media::page('x'), 0, 9),
        ];

        expect(soundAmong($files))->toBe(array_keys($files));
    });
});

describe('a file with pictures', function () {
    it('does not pass, whichever track of an MP4 has them and wherever the tracks are named', function () {
        $files = [
            'pictures first' => Media::video(),
            'sound first' => Media::ftyp('isom').Media::moov(['soun', 'vide']).Media::mdat(),
            'pictures alone' => Media::ftyp('isom').Media::moov(['vide']).Media::mdat(),
            'tracks at the end' => Media::ftyp('isom').Media::mdat().Media::moov(['soun', 'vide']),
            'samples with a size of 64 bits' => Media::ftyp('isom').Media::box('mdat', random_bytes(300), wide: true).Media::moov(['soun', 'vide']),
            'tracks with a size of 64 bits' => Media::ftyp('isom').Media::mdat().Media::box('moov', Media::trak('soun').Media::trak('vide'), wide: true),
            'the last of 51 tracks' => Media::ftyp('isom').Media::moov([...array_fill(0, 50, 'soun'), 'vide']).Media::mdat(),
            'in fragments' => Media::fragmented(['soun', 'vide']),
            'a second list of tracks' => Media::ftyp().Media::moov(['soun']).Media::mdat().Media::moov(['vide']),
            'a second list of tracks, sound' => Media::ftyp().Media::moov(['vide']).Media::mdat().Media::moov(['soun']),
            'tracks behind samples without a size' => Media::ftyp().pack('N', 0).'mdat'.random_bytes(30).Media::moov(['soun', 'vide']),
            'tracks inside a free box' => Media::ftyp().Media::moov(['soun']).Media::box('free', Media::moov(['vide'])).Media::mdat(),
            'tracks inside a box only its maker knows' => Media::ftyp().Media::moov(['soun']).Media::box('uuid', random_bytes(16).Media::moov(['vide'])).Media::mdat(),
            'a track among the tags' => Media::ftyp().Media::moov(['soun'], Media::box('udta', Media::trak('vide'))).Media::mdat(),
            'a track outside of the list' => Media::ftyp().Media::moov(['soun']).Media::trak('vide').Media::mdat(),
            'a track named twice' => Media::ftyp().Media::box('moov', Media::box('trak', Media::box('mdia', Media::hdlr('soun').Media::hdlr('vide')))).Media::mdat(),
            'QuickTime' => Media::ftyp('qt  ').Media::box('wide').Media::moov(['soun', 'vide']).Media::mdat(),
            '3GP' => Media::ftyp('3gp4').Media::moov(['vide', 'soun']).Media::mdat(),
            'a still picture' => Media::ftyp('heic').Media::box('meta', "\0\0\0\0".Media::hdlr('pict')).Media::mdat(),
            'a still picture beside sound' => Media::ftyp('heic').Media::box('meta', "\0\0\0\0".Media::hdlr('pict')).Media::moov(['soun']).Media::mdat(),
        ];

        expect(soundAmong($files))->toBe([]);
    });

    it('does not pass, whichever track of a WebM or Matroska file has them', function () {
        $segment = '18538067';
        $tracks = '1654ae6b';
        $sound = Media::element($tracks, Media::track(2));
        $pictures = Media::element($tracks, Media::track(1, Media::pictureSize()));
        $files = [
            'pictures first' => Media::webm(Media::track(1, Media::pictureSize()).Media::track(2)),
            'sound first' => Media::webm(Media::track(2).Media::track(1)),
            'pictures alone' => Media::webm(Media::track(1)),
            'saved by a program' => Media::webm(Media::track(2).Media::track(1), live: false),
            'the last of 51 tracks' => Media::webm(str_repeat(Media::track(2), 50).Media::track(1)),
            'Matroska' => Media::ebml('matroska').Media::element($segment, Media::element($tracks, Media::track(1).Media::track(2)).Media::cluster()),
            'a second list of tracks behind the sound' => Media::ebml().Media::openElement($segment, $sound.Media::cluster(live: true).$pictures.Media::cluster(live: true)),
            'a second list of tracks inside the sound' => Media::ebml().Media::openElement($segment, $sound.Media::cluster($pictures, live: true)),
            'a second list of tracks inside sound with a size' => Media::ebml().Media::element($segment, $sound.Media::cluster($pictures)),
            'a second segment' => Media::webm(Media::track(2), live: false).Media::element($segment, $pictures),
            'a track of sound with a picture size' => Media::webm(Media::track(2, Media::pictureSize())),
            'a track that says both types' => Media::webm(Media::track(2, Media::element('83', "\x01"))),
            'a track that says both types, sound last' => Media::webm(Media::element('ae', Media::element('83', "\x01").Media::element('83', "\x02"))),
        ];

        expect(soundAmong($files))->toBe([]);
    });

    it('does not pass, whichever stream of an Ogg file has them', function () {
        $files = [
            'Theora first' => Media::page(Media::theoraHead(), 2, 1).Media::page("\x01vorbis".random_bytes(23), 2, 2).Media::page(random_bytes(60), 0, 1),
            'Theora second' => Media::page(Media::opusHead(), 2, 1).Media::page(Media::theoraHead(), 2, 2).Media::page(random_bytes(60), 0, 1),
            'Theora behind the sound' => Media::opus().Media::page(Media::theoraHead(), 2, 9),
            'Theora behind the sound, not marked as a start' => Media::opus().Media::page(Media::theoraHead(), 0, 9),
            'Theora under the number of the sound' => Media::opus().Media::page(Media::theoraHead(), 2),
            'OGM' => Media::page("\x01video\0\0\0".random_bytes(40), 2, 1).Media::page(Media::opusHead(), 2, 2),
            'VP8' => Media::page("OVP80\x01".random_bytes(20), 2),
        ];

        expect(soundAmong($files))->toBe([]);
    });

    it('does not pass, whatever stands in front of it', function () {
        $files = [
            'MP4 behind a tag' => Media::id3(200).Media::video(),
            'WebM behind a tag' => Media::id3(200).Media::webm(Media::track(1).Media::track(2)),
            'Ogg behind a tag' => Media::id3(200).Media::page(Media::theoraHead(), 2),
            'MP4 behind a tag, with frames of sound inside' => Media::id3(20).Media::ftyp().Media::box('free', Media::mp3(4)).Media::moov(['vide']),
            'MP4 behind one frame of sound' => Media::mp3(1).Media::video(),
        ];

        expect(soundAmong($files))->toBe([]);
    });

    it('does not pass when it is cut off, at any byte', function () {
        $files = [
            'MP4' => Media::video(),
            'MP4, tracks at the end' => Media::ftyp('isom').Media::mdat(60).Media::moov(['soun', 'vide']),
            'MP4 in fragments' => Media::fragmented(['soun', 'vide']),
            'WebM' => Media::webm(Media::track(2).Media::track(1)),
            'WebM, saved by a program' => Media::webm(Media::track(2).Media::track(1), live: false),
            'Ogg' => Media::page(Media::theoraHead(), 2, 1).Media::page(Media::opusHead(), 2, 2),
        ];

        expect(array_filter(array_map(soundWhenCutAt(...), $files)))->toBe([]);
    });
});

describe('any other file', function () {
    it('does not pass: an empty one, a piece of one, another kind', function () {
        $files = [
            'empty' => '',
            'one byte' => 'a',
            'text' => str_repeat('hello there ', 50),
            'zeros' => str_repeat("\0", 5000),
            'random' => "\x01".random_bytes(5000),
            'JPEG' => "\xFF\xD8\xFF\xE0".random_bytes(500),
            'AVI' => 'RIFF'.pack('V', 100).'AVI LIST'.random_bytes(80),
            'WebP' => 'RIFF'.pack('V', 100).'WEBPVP8 '.random_bytes(80),
            'MPEG programme stream' => "\0\0\x01\xBA".random_bytes(500),
            'MPEG video' => "\0\0\x01\xB3".random_bytes(500),
            'MPEG transport stream' => str_repeat('G'.random_bytes(187), 9),
            'FLV' => 'FLV'.random_bytes(90),
            'WMA and WMV' => hex2bin('3026b2758e66cf11').random_bytes(90),
            'RIFF alone' => 'RIFF',
            'WAV cut inside its name' => 'RIFF'.pack('V', 9).'WAV',
            'AMR cut inside its name' => '#!AM',
            'a tag alone' => Media::id3(300),
            'a tag longer than the file' => substr(Media::id3(3000), 0, 500),
            'one head of a frame, then none' => "\xFF\xFB\x90\0".str_repeat("\x22", 2000),
            'one head of a frame, then a transport stream' => "\xFF\xFB\x90\0".str_repeat('G'.random_bytes(187), 20),
        ];

        expect(soundAmong($files))->toBe([]);
    });

    it('does not pass when an MP4 leaves open what its tracks are', function () {
        $sound = Media::moov(['soun']);
        $files = [
            'no tracks' => Media::ftyp().Media::mdat(),
            'an empty list of tracks' => Media::ftyp().Media::moov([]).Media::mdat(),
            'a track without a name' => Media::ftyp().Media::box('moov', Media::trak('soun').Media::box('trak', Media::box('mdia', Media::box('minf')))).Media::mdat(),
            'a track without a name, first' => Media::ftyp().Media::box('moov', Media::box('trak', Media::box('mdia', Media::box('minf'))).Media::trak('soun')).Media::mdat(),
            'a track without media' => Media::ftyp().Media::box('moov', Media::trak('soun').Media::box('trak', Media::box('tkhd'))).Media::mdat(),
            'a name cut short' => Media::ftyp().Media::box('moov', Media::box('trak', Media::box('mdia', Media::box('hdlr', str_repeat("\0", 8))))).Media::mdat(),
            'an empty name' => Media::ftyp().Media::box('moov', Media::box('trak', Media::box('mdia', Media::box('hdlr')))).Media::mdat(),
            'a track of time codes' => Media::ftyp('qt  ').Media::moov(['soun', 'tmcd']).Media::mdat(),
            'a track of time codes, first' => Media::ftyp('qt  ').Media::moov(['tmcd', 'soun']).Media::mdat(),
            'a track of places' => Media::ftyp('qt  ').Media::moov(['soun', 'meta']).Media::mdat(),
            'a track of places, first' => Media::ftyp('qt  ').Media::moov(['meta', 'soun']).Media::mdat(),
            'a track of a kind nobody knows, first' => Media::ftyp().Media::moov(['zzzz', 'soun', 'soun']).Media::mdat(),
            'a packed list of tracks' => Media::ftyp('qt  ').Media::box('moov', Media::box('cmov', random_bytes(60))).Media::mdat(),
            'a packed list beside sound' => Media::ftyp('qt  ').Media::moov(['soun'], Media::box('cmov', random_bytes(60))).Media::mdat(),
            'a list inside a list' => Media::ftyp().Media::moov(['soun'], $sound).Media::mdat(),
            'a size smaller than its own box' => Media::ftyp().$sound.pack('N', 7).'free'.random_bytes(30),
            'a size of 64 bits below zero' => Media::ftyp().$sound.pack('N', 1).'mdat'.pack('J', -1).random_bytes(30),
            'a size of 64 bits smaller than its own box' => Media::ftyp().$sound.pack('N', 1).'mdat'.pack('J', 15).random_bytes(30),
            'a box longer than the one around it' => Media::ftyp().Media::box('moov', Media::trak('soun').pack('N', 9000).'free').Media::mdat(9500),
            'an open size inside the list' => Media::ftyp().Media::box('moov', Media::trak('soun').pack('N', 0).'free').Media::mdat(),
            'bytes behind the last box' => Media::m4a().'TAG',
            'no kind in front' => $sound.Media::mdat(),
        ];

        expect(soundAmong($files))->toBe([]);
    });

    it('does not pass when a WebM or an Ogg file leaves open what its tracks are', function () {
        $sound = Media::element('1654ae6b', Media::track(2));
        $files = [
            'no tracks' => Media::ebml().Media::openElement('18538067', Media::cluster()),
            'an empty list of tracks' => Media::webm(''),
            'a track of sound and pictures in one' => Media::webm(Media::track(3)),
            'a track of subtitles' => Media::webm(Media::track(17).Media::track(2)),
            'a track without a type' => Media::webm(Media::element('ae', Media::element('d7', "\x01"))),
            'a track with an empty type' => Media::webm(Media::element('ae', Media::element('83'))),
            'a track with a type of two' => Media::webm(Media::element('ae', Media::element('83', "\x01\x02"))),
            'a track with a type of nine bytes' => Media::webm(Media::element('ae', Media::element('83', str_repeat("\0", 8)."\x02"))),
            'a list of tracks without a size' => Media::ebml().Media::openElement('18538067', Media::openElement('1654ae6b', Media::track(2)).Media::cluster()),
            'a track without a size' => Media::webm(Media::openElement('ae', Media::element('83', "\x02"))),
            'an element longer than its cluster' => Media::ebml().Media::openElement('18538067', $sound.hex2bin('1f43b675').Media::number(6)
                .Media::element('a3', random_bytes(50)).Media::element('1654ae6b', Media::track(1))),
            'an id of five bytes' => Media::ebml().Media::openElement('18538067', $sound."\x08\x81\0"),
            'a size of nine bytes' => Media::ebml().Media::openElement('18538067', $sound."\xEC\0\0"),
            'Ogg with a stream of its index' => Media::page("fishead\0".random_bytes(56), 2, 1).Media::page(Media::opusHead(), 2, 2),
            'Ogg without a stream' => 'OggS'.str_repeat("\0", 2000),
            'Ogg of another version' => "OggS\x01\x02".str_repeat("\0", 200),
        ];

        expect(soundAmong($files))->toBe([]);
    });

    it('does not pass when it is sound that was cut off, at any byte', function () {
        expect(soundWhenCutAt(Media::ftyp().Media::mdat(60).Media::moov(['soun'])))->toBe([])
            ->and(soundWhenCutAt(Media::webm(Media::track(2), live: false)))->toBe([]);
    });
});

describe('a large file', function () {
    it('is looked through at every place, also where two of the blocks it is read in meet', function () {
        $wrong = [];
        $start = Media::page(Media::opusHead(), 2);
        $tracks = Media::ftyp().Media::moov(['soun']);
        foreach (range(1024 * 1024 - 310, 1024 * 1024 + 3) as $place) {
            $ogg = $start.str_repeat('U', $place - strlen($start));
            if (holdsSoundOnly($ogg.Media::page(Media::theoraHead(), 0, 9))) {
                $wrong[] = "Theora at {$place}";
            }
            if (! holdsSoundOnly($ogg.Media::page(Media::opusHead(), 2, 9))) {
                $wrong[] = "Opus at {$place}";
            }
            $free = str_repeat('U', $place - strlen($tracks) - 8);
            if (holdsSoundOnly($tracks.Media::box('free', $free.Media::hdlr('vide')).Media::mdat())) {
                $wrong[] = "pictures at {$place}";
            }
        }

        expect($wrong)->toBe([]);
    });

    it('is never whole in memory', function (string $kind, bool $sound) {
        $size = 300 * 1024 * 1024;
        soundFileOnDisk(function (string $path) use ($size, $kind) {
            // The samples are stepped over, never written: the file is long and takes no room on the disk.
            $out = fopen($path, 'wb');
            fwrite($out, Media::ftyp().pack('N', 1).'mdat'.pack('J', 16 + $size));
            fseek($out, $size, SEEK_CUR);
            fwrite($out, Media::moov(['soun', $kind]));
            fclose($out);
        }, function (SplFileObject $file) use ($size, $sound) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();

            expect(SoundOnly::in($file))->toBe($sound)
                ->and($file->getSize())->toBeGreaterThan($size)
                ->and(memory_get_peak_usage() - $before)->toBeLessThan(8 * 1024 * 1024);
        });
    })->with(['sound' => ['soun', true], 'a video' => ['vide', false]]);
});
