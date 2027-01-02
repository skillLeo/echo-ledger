<?php

declare(strict_types=1);

use App\Services\Assist\PrepVoice;
use App\Services\SettingsRepository;
use App\Stt\Audio\AudioPrep;
use Illuminate\Support\Sleep;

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
        'one side of a call' => fn (AudioPrep $a, string $out) => $a->extractChannel('in.bin', 2, $out),
        'a mono file' => fn (AudioPrep $a, string $out) => $a->extractChannel('in.bin', null, $out),
        'silences' => fn (AudioPrep $a, string $out) => $a->silences('in.wav'),
        'how long it is' => fn (AudioPrep $a, string $out) => $a->decodedSeconds('in.bin', 60),
        'a sound that somebody sent' => fn (AudioPrep $a, string $out) => $a->soundUpTo('in.bin', 60, $out),
        'a chunk' => fn (AudioPrep $a, string $out) => $a->cut('in.wav', 1, 2, $out),
        'a voice note of a preparation' => fn (AudioPrep $a, string $out) => (fn () => $this->decode('in.bin', $out, 60))->call(new PrepVoice(audio: $a)),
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
