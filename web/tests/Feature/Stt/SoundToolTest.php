<?php

declare(strict_types=1);

use App\Services\Assist\PrepVoice;
use App\Services\ConsoleUploads;
use App\Services\SettingsRepository;
use App\Stt\Audio\AudioPrep;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/*
 * How the server starts ffmpeg. It takes as many threads as the machine has processors, and a shared host gives one account
 * only some: "Terminating thread with return code -11 (Resource temporarily unavailable)". So every start is limited, and one
 * that is refused all the same is tried once more after two seconds.
 */

const NO_ROOM = 'Terminating thread with return code -11 (Resource temporarily unavailable)';

beforeEach(function () {
    Sleep::fake();
    $this->folder = sys_get_temp_dir().'/el-sound-tool-'.bin2hex(random_bytes(6));
    mkdir($this->folder);
    /** Stands for ffmpeg: writes down how it was started, and fails as often as [$fails] says with [$reason]. */
    $this->tool = function (int $fails = 0, string $reason = NO_ROOM): AudioPrep {
        $f = $this->folder;
        file_put_contents("{$f}/ffmpeg", "#!/bin/sh\nprintf '%s\\037' \"\$@\" >> '{$f}/starts'\necho >> '{$f}/starts'\nn=\$(wc -l < '{$f}/starts')\n"
            ."if [ \$n -le {$fails} ]; then echo '[out#0/wav] {$reason}' >&2; echo 'Conversion failed!' >&2; exit 245; fi\nfor out; do :; done\n[ \"\$out\" = - ] || printf 'sound' > \"\$out\"\necho 'time=00:00:12.00' >&2\n");
        chmod("{$f}/ffmpeg", 0755);
        app(SettingsRepository::class)->set('audio.ffmpeg_path', "{$f}/ffmpeg");

        return new AudioPrep(app(SettingsRepository::class));
    };
    $this->starts = fn (): array => array_map(fn (string $line): array => explode("\x1f", rtrim($line, "\x1f")), is_file("{$this->folder}/starts") ? file("{$this->folder}/starts", FILE_IGNORE_NEW_LINES) ?: [] : []);
});

afterEach(function () {
    array_map(unlink(...), glob("{$this->folder}/*") ?: []);
    rmdir($this->folder);
});

/** Everything the server does with ffmpeg. */
function soundWork(): array
{
    return [
        'one side of a call' => fn (AudioPrep $a, string $out, string $in = 'in.bin') => $a->extractChannel($in, 2, $out),
        'a mono file' => fn (AudioPrep $a, string $out, string $in = 'in.bin') => $a->extractChannel($in, null, $out),
        'silences' => fn (AudioPrep $a, string $out, string $in = 'in.bin') => $a->silences($in),
        'how long it is' => fn (AudioPrep $a, string $out, string $in = 'in.bin') => $a->decodedSeconds($in, 60),
        'a sound that somebody sent' => fn (AudioPrep $a, string $out, string $in = 'in.bin') => $a->soundUpTo($in, 60, $out),
        'a chunk' => fn (AudioPrep $a, string $out, string $in = 'in.bin') => $a->cut($in, 1, 2, $out),
        'a voice note of a preparation' => fn (AudioPrep $a, string $out, string $in = 'in.bin') => (fn () => $this->decode($in, $out, 60))->call(new PrepVoice(audio: $a)),
    ];
}

it('starts it with two threads for reading, two for writing and one for filters', function (Closure $work) {
    $work(($this->tool)(), "{$this->folder}/out");

    expect(($this->starts)())->toHaveCount(1);
    [$args] = ($this->starts)();
    $in = (int) array_search('-i', $args, true);
    $pairs = fn (array $part): array => array_map(fn (int $at): string => $part[$at].' '.$part[$at + 1], array_keys(array_filter($part, fn (string $a): bool => in_array($a, ['-threads', '-filter_threads'], true))));
    expect($pairs(array_slice($args, 0, $in)))->toEqualCanonicalizing(['-filter_threads 1', '-threads 2'])
        // After the input and before the output, which stays the last word.
        ->and($pairs(array_slice($args, $in + 2, -1)))->toBe(['-threads 2'])
        ->and(end($args))->toBeIn(["{$this->folder}/out", '-']);
})->with(soundWork());

it('tries once more after two seconds when there was no room for a thread', function (Closure $work) {
    $work(($this->tool)(1), "{$this->folder}/out");

    [$first, $second] = [...($this->starts)(), null];
    expect(($this->starts)())->toHaveCount(2)->and($second)->toBe($first);
    Sleep::assertSequence([Sleep::for(2)->seconds()]);
})->with(soundWork());

it('fails as before when there is no room the second time either', function () {
    $tool = ($this->tool)(9);
    expect(fn () => $tool->cut('in.wav', 1, 2, "{$this->folder}/out"))->toThrow(RuntimeException::class, 'ffmpeg failed: [out#0/wav] '.NO_ROOM);
    expect(($this->starts)())->toHaveCount(2)
        ->and($tool->decodedSeconds('in.bin', 60))->toBeNull()->and(($this->starts)())->toHaveCount(4);
});

/** ffmpeg whose start the host itself refuses [$times] times, in PHP's own words. */
function refusedStart(int $times, string $why = 'Resource temporarily unavailable'): AudioPrep
{
    return new class(app(SettingsRepository::class), $times, $why) extends AudioPrep
    {
        public int $starts = 0;

        public function __construct(SettingsRepository $settings, private readonly int $times, private readonly string $why)
        {
            parent::__construct($settings);
        }

        protected function start(array $command, ?int $timeoutSeconds): array
        {
            return ++$this->starts <= $this->times ? throw new ErrorException("proc_open(): posix_spawn() failed: {$this->why}") : parent::start($command, $timeoutSeconds);
        }
    };
}

it('tries once more too when the host refuses the start itself, for this reason only', function () {
    ($this->tool)();
    $once = refusedStart(1);
    expect($once->cut('in.wav', 1, 2, "{$this->folder}/out"))->toBe("{$this->folder}/out")->and($once->starts)->toBe(2);
    Sleep::assertSequence([Sleep::for(2)->seconds()]);

    $twice = refusedStart(9);
    expect(fn () => $twice->cut('in.wav', 1, 2, "{$this->folder}/out"))->toThrow(ErrorException::class, 'posix_spawn() failed: Resource temporarily unavailable')
        ->and($twice->starts)->toBe(2);
    $other = refusedStart(9, 'Permission denied');
    expect(fn () => $other->cut('in.wav', 1, 2, "{$this->folder}/out"))->toThrow(ErrorException::class, 'Permission denied')->and($other->starts)->toBe(1);
});

it('writes one line when a second try was needed: the work and whether it helped, nothing of the file', function () {
    $lines = [];
    Log::listen(function (MessageLogged $line) use (&$lines): void {
        $lines[] = [$line->level, $line->message, $line->context];
    });
    $line = fn (string $work, bool $helped): array => ['warning', 'ffmpeg had no room for a thread and was tried once more.', ['work' => $work, 'helped' => $helped]];

    ($this->tool)()->cut('in.wav', 1, 2, "{$this->folder}/out");
    expect($lines)->toBe([]);
    @unlink("{$this->folder}/starts");
    ($this->tool)(1)->extractChannel('Call with Ahmed.bin', 1, "{$this->folder}/out");
    rescue(fn () => refusedStart(9)->decodedSeconds('Call with Ahmed.bin', 60), report: false);
    rescue(fn () => refusedStart(9)->silences('in.wav'), report: false);
    expect($lines)->toBe([$line('extractChannel', true), $line('decodedSeconds', false), $line('silences', false)]);
});

it('tries nothing again for any other reason', function (Closure $work) {
    try {
        $work(($this->tool)(9, 'Invalid data found when processing input'), "{$this->folder}/out");
    } catch (Throwable) {
    }
    expect(($this->starts)())->toHaveCount(1);
    Sleep::assertNeverSlept();
})->with(soundWork());

/*
| Red here? ffmpeg (or ffprobe) is started at a new place. Let AudioPrep::run() do it: it has the limit and the second try.
*/
it('starts it in one place only', function () {
    $places = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
        $code = (string) file_get_contents((string) $file);
        $starts = preg_match_all('/\b(?:proc_open|shell_exec|passthru|popen|(?<!curl_)(?<!->)exec)\(|new Process\(|Process::\w+\(/', $code);
        if ($starts > 0 && preg_match('/ffmpeg|ffprobe|AudioPrep/i', $code) === 1) {
            $places[str_replace(app_path().'/', '', (string) $file)] = $starts;
        }
    }
    expect($places)->toBe(['Stt/Audio/AudioPrep.php' => 2]);
});

/** The real ffmpeg, where this machine has one. */
function realSoundTool(): ?string
{
    return (new ExecutableFinder)->find('ffmpeg', null, ['/usr/bin', '/usr/local/bin', '/opt/homebrew/bin']);
}

/** What reads a file that somebody else made. */
function readsForeignFiles(): array
{
    return array_intersect_key(soundWork(), array_flip(['one side of a call', 'a mono file', 'how long it is', 'a sound that somebody sent', 'a voice note of a preparation']));
}

it('says which containers it expects in a file that somebody else made, and reads files only', function (Closure $work) {
    $work(($this->tool)(), "{$this->folder}/out");
    [$args] = ($this->starts)();
    $before = array_slice($args, 0, (int) array_search('-i', $args, true));
    $after = fn (string $word): ?string => ($at = array_search($word, $before, true)) === false ? null : $before[$at + 1];

    // A recording may be from before its first bytes were looked at, under any name: those are still read.
    $short = 'ogg,flac,wav,mp3,mov,aac,matroska,amr';
    expect($after('-format_whitelist'))->toBe(in_array($this->dataName(), ['dataset "one side of a call"', 'dataset "a mono file"'], true) ? $short.',aiff,caf,asf,avi,au,w64,mpegts,mpeg,flv,ac3' : $short)
        ->and($after('-protocol_whitelist'))->toBe('file');
})->with(readsForeignFiles());

it('reads a sound, and not a list that names another file', function (Closure $work) {
    app(SettingsRepository::class)->set('audio.ffmpeg_path', realSoundTool());
    $tool = new AudioPrep(app(SettingsRepository::class));
    // One second of silence, and a list of sounds with that one in it.
    file_put_contents("{$this->folder}/second.wav", 'RIFF'.pack('V', 32036).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', 32000).str_repeat("\0", 32000));
    file_put_contents("{$this->folder}/list.bin", "ffconcat version 1.0\nfile second.wav\n");
    $read = function (string $name) use ($work, $tool): mixed {
        try {
            return $work($tool, "{$this->folder}/out", "{$this->folder}/{$name}");
        } catch (Throwable) {
            return null;
        }
    };

    expect($read('second.wav'))->not->toBeNull();
    @unlink("{$this->folder}/out");
    expect($read('list.bin'))->toBeNull()->and(is_file("{$this->folder}/out"))->toBeFalse();
})->with(readsForeignFiles())->skip(fn (): bool => realSoundTool() === null, 'This machine has no ffmpeg.');

/** The sound of [$in] by ffmpeg alone, without a word about containers. */
function plainSound(string $in, string $filter, string $out): string
{
    (new Process([(string) realSoundTool(), '-nostdin', '-loglevel', 'error', '-y', '-i', $in, '-af', $filter, '-ac', '1', '-ar', '16000', '-c:a', 'pcm_s16le', '-f', 'wav', $out]))->mustRun();

    return (string) hash_file('sha256', $out);
}

it('still reads a recording from before the check, whatever it is called, with the same sound', function (string $format, array $codec, string $name) {
    app(SettingsRepository::class)->set('audio.ffmpeg_path', realSoundTool());
    $tool = new AudioPrep(app(SettingsRepository::class));
    $in = "{$this->folder}/{$name}";
    (new Process([(string) realSoundTool(), '-nostdin', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=2:sample_rate=44100', '-ac', '2', ...$codec, '-f', $format, $in]))->mustRun();

    expect(hash_file('sha256', $tool->extractChannel($in, null, "{$this->folder}/mix")))->toBe(plainSound($in, 'aresample=16000', "{$this->folder}/plain"))
        ->and(hash_file('sha256', $tool->extractChannel($in, 2, "{$this->folder}/right")))->toBe(plainSound($in, 'pan=mono|c0=c1,aresample=16000', "{$this->folder}/plain"))
        ->and(AudioPrep::wavSeconds("{$this->folder}/mix"))->toBeGreaterThan(1.8)
        // What comes in today is looked at first, so a voice note is none of these.
        ->and(fn () => $tool->voiceNote($in, 60, "{$this->folder}/note"))->toThrow(RuntimeException::class);
})->with(['AIFF' => ['aiff', ['-c:a', 'pcm_s16be']], 'CAF' => ['caf', ['-c:a', 'pcm_s16le']], 'WMA' => ['asf', ['-c:a', 'wmav2']], 'AVI' => ['avi', ['-c:a', 'pcm_s16le']],
    'AU' => ['au', ['-c:a', 'pcm_s16be']], 'Wave64' => ['w64', ['-c:a', 'pcm_s16le']], 'MPEG-TS' => ['mpegts', ['-c:a', 'aac']], 'MPEG' => ['mpeg', ['-c:a', 'mp2']],
    'FLV' => ['flv', ['-c:a', 'aac']], 'AC-3' => ['ac3', ['-c:a', 'ac3']]])
    ->with(['old.wav', 'old.bin'])->skip(fn (): bool => realSoundTool() === null, 'This machine has no ffmpeg.');

it('still opens every kind of file that is let in, with the same sound as without these words', function (string $format, array $codec) {
    $real = (string) realSoundTool();
    app(SettingsRepository::class)->set('audio.ffmpeg_path', $real);
    $ffmpeg = function (array $args) use ($real): void {
        (new Process([$real, '-nostdin', '-loglevel', 'error', '-y', ...$args]))->mustRun();
    };
    // Temporary files end in .bin on the server.
    $in = "{$this->folder}/in.bin";
    $format === 'amr' ? file_put_contents($in, "#!AMR\n".str_repeat("\x3C".str_repeat("\x5A", 31), 100))
        : $ffmpeg(['-f', 'lavfi', '-i', 'sine=frequency=440:duration=2:sample_rate=48000', '-ac', '2', ...$codec, '-f', $format, $in]);
    expect(ConsoleUploads::isMediaHead((string) file_get_contents($in, length: ConsoleUploads::SNIFF_BYTES)))->toBeTrue();

    $plain = fn (string $filter): string => plainSound($in, $filter, "{$this->folder}/plain");
    $tool = new AudioPrep(app(SettingsRepository::class));
    expect(hash_file('sha256', $tool->extractChannel($in, null, "{$this->folder}/mix")))->toBe($plain('aresample=16000'))
        ->and(hash_file('sha256', $tool->extractChannel($in, 1, "{$this->folder}/left")))->toBe($plain('pan=mono|c0=c0,aresample=16000'));
    $tool->voiceNote($in, 60, "{$this->folder}/note");
    expect(AudioPrep::wavSeconds("{$this->folder}/note"))->toBeGreaterThan(1.8);
})->with([
    'the phone\'s ogg' => ['ogg', ['-c:a', 'libopus']], 'the computer\'s flac' => ['flac', ['-c:a', 'flac']], 'wav' => ['wav', ['-c:a', 'pcm_s16le']],
    'mp3' => ['mp3', ['-c:a', 'libmp3lame']], 'm4a' => ['ipod', ['-c:a', 'aac']], 'mp4' => ['mp4', ['-c:a', 'aac']], 'aac' => ['adts', ['-c:a', 'aac']],
    'webm' => ['webm', ['-c:a', 'libopus']], 'amr' => ['amr', []],
])->skip(fn (): bool => realSoundTool() === null, 'This machine has no ffmpeg.');
