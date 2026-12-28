<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\TranscriptKind;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\TranscriptLineRecords;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * What stood on the screen of a captioned call, kept with its recording (docs/MADAD_API.md, MA-12b): the last record of
 * every line, as docs/MADAD_CONTRACT.md writes it. Private like the transcript it hangs on, and gone with it. of() is for
 * what comes after the call and for the person's own export, and for nothing else.
 */
final class CallLines
{
    public const MAX_LINES = 10_000;

    public const MAX_BYTES = 8 * 1024 * 1024;

    /** Most characters of one text, as in a transcript, and of a short word such as a state or a unit. */
    private const MAX_TEXT = 20_000;

    private const MAX_WORD = 200;

    private const VALUE = ['min' => 'whole', 'half' => 'word', 'day' => 'whole', 'month' => 'whole or word', 'year' => 'whole'];

    /**
     * The fields of a line, by their contract; `*` marks one that must be there. A field that stands nowhere here is left
     * out: also `meta`, which holds engine names and costs for measurements only. An unknown word in a known field stays,
     * as a newer app may write it and every reader knows what to do with it.
     */
    private const LINE = [
        'id*' => 'line id', 'side*' => 'word', 'n*' => 'whole', 'rev*' => 'whole', 'state*' => 'word', 'start_ms*' => 'whole', 'end_ms' => 'whole',
        'lang' => 'word', 'side_lang' => 'word', 'dialect' => 'word', 'speaker' => 'word', 'echo' => 'yes or no', 'cut' => 'yes or no', 'sound' => 'word',
        'ears*' => 'whole',
        'ear2' => ['ms*' => 'whole', 'agrees*' => 'yes or no', 'text' => 'text'],
        'heard' => ['text*' => 'text', 'conf' => 'number'],
        'shown*' => ['text*' => 'text', 'from*' => 'word', 'names' => 'yes or no', 'corrected' => 'yes or no', 'stable' => 'whole'],
        'translation' => ['lang*' => 'word', 'text*' => 'text', 'state*' => 'word', 'stable' => 'whole', 'doubt' => [['at*' => 'place', 'fact_id' => 'word']], 'was' => 'text'],
        'facts*' => [[
            'id*' => 'word', 'kind*' => 'word', 'value' => 'value', 'unit' => 'word', 'per' => 'word', 'range' => ['with*' => 'word', 'end*' => 'word'],
            'soft' => 'yes or no', 'two_meanings' => ['word'], 'also' => [['kind*' => 'word', 'value*' => 'value', 'unit' => 'word']], 'ref' => 'word',
            'in_heard' => 'place', 'in_shown' => 'place', 'in_translation' => 'place', 'missing' => ['word'], 'sound' => 'place', 'state*' => 'word',
            'ears' => 'whole', 'readings' => [['kind' => 'word', 'value' => 'value', 'unit' => 'word', 'text*' => 'text', 'ears*' => 'whole']], 'tries' => 'whole',
            'question' => ['lang*' => 'word', 'text*' => 'text', 'meaning' => ['lang*' => 'word', 'text*' => 'text']],
        ]],
    ];

    /**
     * Keeps the lines in [$body] with the live transcript of [$recording]. The first ones count: later ones change nothing.
     *
     * @return array{kept: bool, lines: int, contract: string} `kept` is false when they were there already
     */
    public function keep(CaptureSession $recording, string $body): array
    {
        if (! $recording->transcribe) {
            throw new ApiError(409, 'audio_only', 'This recording is kept as audio only.');
        }
        $transcript = self::liveTranscript($recording) ?? throw self::tooEarly();
        $there = self::row($transcript);
        if ($there === null) {
            [$contract, $lines] = self::read($body);
            $packed = (string) gzencode((string) json_encode($lines, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
            $there = self::write($transcript, $contract, count($lines), $packed);
        }

        return ['kept' => $there->wasRecentlyCreated, 'lines' => $there->line_count, 'contract' => $there->contract];
    }

    /**
     * The lines kept with [$recording], in the order they were spoken; none when there are none.
     *
     * @return list<array<string, mixed>>
     */
    public function of(CaptureSession $recording): array
    {
        $transcript = self::liveTranscript($recording);
        $packed = $transcript === null ? null : TranscriptLineRecords::query()->where('transcript_id', $transcript->id)->first()?->records;

        return $packed === null ? [] : array_values((array) json_decode((string) gzdecode($packed), true, flags: JSON_THROW_ON_ERROR));
    }

    /** Whether captions were kept with [$recording]; nothing of them is opened for it. */
    public function has(CaptureSession $recording): bool
    {
        $transcript = self::liveTranscript($recording);

        return $transcript !== null && self::row($transcript) !== null;
    }

    /** Only its id: the words of the transcript itself are not needed here. */
    private static function liveTranscript(CaptureSession $recording): ?Transcript
    {
        return $recording->transcripts()->where('kind', TranscriptKind::Live)->first(['id', 'capture_session_id', 'kind']);
    }

    private static function tooEarly(): ApiError
    {
        return new ApiError(409, 'no_captions_yet', 'The live captions of this recording are not here yet.');
    }

    private static function row(Transcript $transcript): ?TranscriptLineRecords
    {
        return TranscriptLineRecords::query()->where('transcript_id', $transcript->id)->first(['id', 'transcript_id', 'contract', 'line_count']);
    }

    /** One row for a transcript, whoever comes first; and none for a transcript that was deleted a moment ago. */
    private static function write(Transcript $transcript, string $contract, int $count, string $packed): TranscriptLineRecords
    {
        try {
            return DB::transaction(function () use ($transcript, $contract, $count, $packed): TranscriptLineRecords {
                // The lock comes first: nobody deletes the transcript in between, and a second upload waits here.
                Transcript::query()->whereKey($transcript->id)->lockForUpdate()->first(['id']) ?? throw self::tooEarly();

                return self::row($transcript)
                    ?? TranscriptLineRecords::query()->create(['transcript_id' => $transcript->id, 'contract' => $contract, 'line_count' => $count, 'records' => $packed]);
            }, 3);
        } catch (QueryException $e) {
            // Its text would carry the whole row into the log.
            throw new RuntimeException('The lines of a call could not be kept (database error '.$e->getCode().').');
        }
    }

    /**
     * The contract's version and the lines in [$body], read as they were sent. Laravel's own reading takes the spaces round
     * a text away and turns an empty one into null; the places in a line count every character.
     *
     * @return array{0: string, 1: list<array<string, mixed>>}
     */
    private static function read(string $body): array
    {
        if (strlen($body) > self::MAX_BYTES) {
            throw new ApiError(413, 'too_large', 'The lines of one call are at most 8 MB.');
        }
        $sent = json_decode($body, true, 64);
        if (! is_array($sent)) {
            self::wrong('lines', 'must be a list, in a body that is JSON');
        }
        // Another main version may mean other things by the same names, so nothing is kept half understood.
        if (! is_string($sent['contract'] ?? null) || preg_match('/^1\.\d{1,4}\.\d{1,4}$/D', $sent['contract']) !== 1) {
            self::wrong('contract', 'must be a version 1 of the contract, like 1.3.0');
        }
        $lines = $sent['lines'] ?? null;
        if (! is_array($lines) || ! array_is_list($lines) || $lines === []) {
            self::wrong('lines', 'must be a list with at least one line');
        }
        if (count($lines) > self::MAX_LINES) {
            self::wrong('lines', 'must have at most '.self::MAX_LINES.' lines');
        }
        $contract = $sent['contract'];
        unset($sent);
        $last = [];
        foreach ($lines as $i => $line) {
            $line = self::known($line, self::LINE, "lines.{$i}");
            unset($lines[$i]);
            // The same line twice: the higher `rev` is the newer record, as for every reader of the contract.
            if (! isset($last[$line['id']]) || $line['rev'] > $last[$line['id']]['rev']) {
                $last[$line['id']] = $line;
            }
        }
        $lines = array_values($last);
        usort($lines, static fn (array $a, array $b): int => [$a['start_ms'], $a['side'], $a['n']] <=> [$b['start_ms'], $b['side'], $b['n']]);

        return [$contract, $lines];
    }

    /**
     * [$value] with only the fields that [$shape] knows, in the order they came. A shape is the name of a kind of value, a
     * list with the shape of each thing in it, or the fields of an object. What is wrong is named by its place alone, never
     * by what stands there.
     *
     * @param  string|array<int|string, mixed>  $shape
     */
    private static function known(mixed $value, string|array $shape, string $at): mixed
    {
        if (is_string($shape)) {
            return self::fits($value, $shape) ? ($shape === 'value' && is_array($value) ? self::known($value, self::VALUE, $at) : $value) : self::wrong($at, "must be a {$shape}");
        }
        if (array_is_list($shape)) {
            if (! is_array($value) || ! array_is_list($value)) {
                self::wrong($at, 'must be a list');
            }
            foreach ($value as $i => $one) {
                $value[$i] = self::known($one, $shape[0], "{$at}.{$i}");
            }

            return $value;
        }
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            self::wrong($at, 'must be an object');
        }
        $kept = [];
        foreach ($value as $field => $one) {
            $of = str_ends_with((string) $field, '*') ? null : $shape[$field] ?? $shape["{$field}*"] ?? null;
            if ($of !== null) {
                $kept[$field] = self::known($one, $of, "{$at}.{$field}");
            }
        }
        foreach ($shape as $field => $_) {
            if (str_ends_with($field, '*') && ! array_key_exists(substr($field, 0, -1), $kept)) {
                self::wrong($at.'.'.substr($field, 0, -1), 'is missing');
            }
        }

        return $kept;
    }

    private static function fits(mixed $value, string $kind): bool
    {
        return match ($kind) {
            'text' => is_string($value) && mb_strlen($value) <= self::MAX_TEXT,
            'word' => is_string($value) && mb_strlen($value) <= self::MAX_WORD,
            'line id' => is_string($value) && preg_match('/^(me|them|both)-[1-9]\d{0,8}$/D', $value) === 1,
            'whole' => is_int($value) && $value >= 0,
            'whole or word' => self::fits($value, 'whole') || self::fits($value, 'word'),
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'yes or no' => is_bool($value),
            // [from, to) in a text, or from and to in the recording.
            'place' => is_array($value) && array_is_list($value) && count($value) === 2 && self::fits($value[0], 'whole') && self::fits($value[1], 'whole'),
            // null: never said, or this ear did not hear it.
            'value' => $value === null || self::fits($value, 'number') || self::fits($value, 'text') || (is_array($value) && $value !== [] && ! array_is_list($value)),
            default => false,
        };
    }

    private static function wrong(string $at, string $what): never
    {
        throw ValidationException::withMessages([$at => "The {$at} field {$what}."]);
    }
}
