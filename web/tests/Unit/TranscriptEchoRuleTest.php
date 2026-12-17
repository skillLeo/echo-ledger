<?php

declare(strict_types=1);

use App\Stt\Data\Segment;
use App\Stt\TranscriptNormalizer;

/**
 * The cross-channel echo rule, the same as the desktop app's (stt/echo.rs): a line goes only when it was heard at the
 * same moment as a line on the other channel that covers it with one unbroken run of words (at most a fifth of its
 * words besides), and the side kept is the louder one when the channels' levels are known.
 */
const ECHO_SAID = 'Can you send me the report before Friday?';

/** Levels [microphone, system audio] (RMS 0-1) over a line. */
const ECHO_LOUD_SYSTEM = [0.02, 0.09];
const ECHO_LOUD_MIC = [0.15, 0.01];

/** @return list<string> the kept lines as "channel: text" */
function echoKept(array $segments, ?callable $levels = null): array
{
    $kept = $levels === null ? TranscriptNormalizer::dedupeBleed($segments) : TranscriptNormalizer::dedupeBleed($segments, levels: $levels);

    return array_map(fn (Segment $s): string => $s->channel.': '.$s->text, $kept);
}

describe('lines that are kept', function () {
    it('keeps a microphone line holding the echo and your own reply', function () {
        $segments = [
            new Segment(2, 'Client', 10_000, 12_500, ECHO_SAID),
            new Segment(1, 'Me', 10_050, 14_500, "can you send me the report before Friday yes sure I'll do it"),
        ];

        expect(echoKept($segments))->toHaveCount(2);
    });

    it('keeps a line that shares only scattered words with the other', function (string $mine) {
        $segments = [
            new Segment(2, 'Client', 10_000, 12_500, ECHO_SAID),
            new Segment(1, 'Me', 10_100, 13_000, $mine),
        ];

        expect(echoKept($segments))->toHaveCount(2);
    })->with([
        'a different sentence' => ['You send me the report, but not before Friday.'],
        'other words in between' => ['Can you read me the reports for Friday?'],
    ]);

    it('keeps a sentence said again 3 seconds later, even when the spans overlap', function () {
        $segments = [
            new Segment(2, 'Client', 10_000, 14_000, 'please send me the quarterly report'),
            new Segment(1, 'Me', 13_000, 15_500, 'please send me the quarterly report'),
        ];

        expect(echoKept($segments))->toHaveCount(2);
    });

    it('starts within a second and a half or not at all', function () {
        $said = new Segment(2, 'Client', 10_000, 13_000, 'please send me the quarterly report');

        expect(echoKept([$said, new Segment(1, 'Me', 11_500, 13_500, 'please send me the quarterly report')]))->toHaveCount(1)
            ->and(echoKept([$said, new Segment(1, 'Me', 11_501, 13_500, 'please send me the quarterly report')]))->toHaveCount(2);
    });

    it('keeps both lines when each was louder on its own side: two people said it', function () {
        $segments = [
            new Segment(2, 'Client', 10_000, 12_500, ECHO_SAID),
            new Segment(1, 'Me', 10_050, 12_600, 'can you send me the report before friday'),
        ];

        expect(echoKept($segments, fn (Segment $s): array => $s->channel === 1 ? ECHO_LOUD_MIC : ECHO_LOUD_SYSTEM))->toHaveCount(2);
    });
});

describe('echoes that go', function () {
    it('drops the microphone echo of a sentence heard on system audio', function () {
        $segments = [
            new Segment(2, 'Client', 10_000, 12_500, ECHO_SAID),
            new Segment(1, 'Me', 10_050, 12_600, 'can you send me the report before friday'),
        ];

        expect(echoKept($segments))->toBe(['2: '.ECHO_SAID])
            ->and(echoKept($segments, fn (): array => ECHO_LOUD_SYSTEM))->toBe(['2: '.ECHO_SAID]);
    });

    it('drops an echo that caught only part of the sentence', function () {
        $segments = [
            new Segment(2, 'Client', 10_000, 15_000, 'Can you send me the quarterly report before Friday, and copy in the finance team please?'),
            new Segment(1, 'Me', 10_100, 13_000, 'can you send me the quarterly report before friday'),
        ];

        expect(echoKept($segments))->toHaveCount(1)->and(echoKept($segments)[0])->toStartWith('2: ');
    });

    it('drops the system audio line when the microphone was louder: your sentence played back', function () {
        $segments = [
            new Segment(1, 'Me', 10_000, 12_500, 'I will send the signed contract tonight'),
            new Segment(2, 'Client', 10_200, 12_700, 'I will send the signed contract tonight'),
        ];

        expect(echoKept($segments, fn (): array => ECHO_LOUD_MIC))->toBe(['1: I will send the signed contract tonight']);
    });

    it('allows one engine spelling a word differently on the quieter side', function () {
        $segments = [
            new Segment(2, 'Client', 10_000, 12_500, ECHO_SAID),
            new Segment(1, 'Me', 10_050, 12_600, 'can you send me the reports before Friday'),
        ];

        expect(echoKept($segments))->toHaveCount(1);
    });
});

describe('coverage, as the desktop app measures it', function () {
    it('covers one sentence written two ways, or a part of it', function () {
        expect(TranscriptNormalizer::coverage("okay I'll send the invoice tomorrow", "Okay, I'll send the invoice tomorrow."))->toBe(1.0)
            ->and(TranscriptNormalizer::coverage('I will send you the invoice tomorrow morning', "I'll send you the invoice tomorrow morning."))->toBeGreaterThanOrEqual(0.8)
            ->and(TranscriptNormalizer::coverage('send me the report before Friday', 'Can you send me the report before Friday please?'))->toBe(1.0)
            ->and(TranscriptNormalizer::coverage('میں کل آپ کو رپورٹ بھیج دوں گا', 'میں کل آپ کو رپورٹ بھیج دوں گا۔'))->toBe(1.0);
    });

    it('does not cover a line with more than a fifth of other words, nor scattered words', function () {
        $both = "can you send me the report before Friday yes sure I'll do it";
        $long = 'well I think we will need to do a lot more work on that';

        expect(TranscriptNormalizer::coverage($both, ECHO_SAID))->toBeLessThan(0.8)
            ->and(TranscriptNormalizer::coverage(ECHO_SAID, $both))->toBe(1.0)
            ->and(TranscriptNormalizer::coverage('so can you send me the report before Friday', ECHO_SAID))->toBeGreaterThanOrEqual(0.8)
            ->and(TranscriptNormalizer::coverage('yes I will do that', $long))->toBeLessThan(0.5)
            ->and(TranscriptNormalizer::coverage('I need more work', $long))->toBeLessThan(0.8)
            ->and(TranscriptNormalizer::coverage('Sure, I\'ll have it ready by Thursday.', ECHO_SAID))->toBeLessThan(0.3);
    });

    it('never judges a line too short to tell apart', function () {
        expect(TranscriptNormalizer::coverage('Yes.', 'yes'))->toBe(0.0)
            ->and(TranscriptNormalizer::coverage('thank you', 'Thank you.'))->toBe(0.0)
            ->and(TranscriptNormalizer::coverage('a b c d', 'a b c d'))->toBe(0.0);
    });
});

describe('long lines and long calls', function () {
    it('keeps a long microphone line that is an echo of more than 80 words followed by your reply', function () {
        $said = implode(' ', array_map(fn (int $i): string => 'word'.$i, range(1, 85)));
        $segments = [
            new Segment(2, 'Client', 10_000, 40_000, $said),
            new Segment(1, 'Me', 10_100, 44_000, $said." yes sure I'll do it"),
        ];

        expect(echoKept($segments))->toHaveCount(2);
    });

    it('never drops a line of more than 80 words, even an 85-word echo with a 5-word reply that would score 0.89', function () {
        $said = implode(' ', array_map(fn (int $i): string => 'word'.$i, range(1, 85)));
        $mine = $said.' yes I will send it';
        $segments = [
            new Segment(2, 'Client', 10_000, 40_000, $said),
            new Segment(1, 'Me', 10_100, 43_000, $mine),
        ];

        expect(TranscriptNormalizer::coverage($mine, $said))->toBe(0.0)
            ->and(echoKept($segments))->toHaveCount(2);
    });

    it('compares a line only with the lines that start near it, so a long call finishes quickly', function () {
        $segments = [];
        for ($i = 0; $i < 3000; $i++) {
            $segments[] = new Segment($i % 2 + 1, $i % 2 === 0 ? 'Me' : 'Client', $i * 1000, $i * 1000 + 900, implode(' ', str_split(md5((string) $i), 4)));
        }

        $started = hrtime(true);
        $kept = TranscriptNormalizer::dedupeBleed($segments);
        $seconds = (hrtime(true) - $started) / 1e9;

        expect($kept)->toHaveCount(3000)->and($seconds)->toBeLessThan(0.5);
    });
});
