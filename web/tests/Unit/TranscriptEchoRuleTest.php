<?php

declare(strict_types=1);

use App\Stt\Data\Segment;
use App\Stt\Data\Word;
use App\Stt\TranscriptNormalizer;

/**
 * The cross-channel echo rule, the same as the desktop app's (services/madad-ear, echo.rs): a line goes only when it was heard at the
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

/** $count words no two of which are alike, even one letter apart (eight hex digits each). */
function echoDistinctWords(int $count): string
{
    return implode(' ', array_map(fn (int $i): string => substr(md5('echo'.$i), 0, 8), range(1, $count)));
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

describe('the end of a long line', function () {
    /** 29 words over 12 s; "about the budget…" is its last 9, from word 20 (8.3 s in). */
    $long = 'so what I wanted to go over today is the plan for the next quarter and then we can talk about the budget for the new office in March';
    $tail = 'about the budget for the new office in March';

    /** The words of $long with their own times: the first 20 in 2 s, a pause, then the last 9 from 17 s. */
    $timed = function () use ($tail): Segment {
        $words = [];
        foreach (explode(' ', 'so what I wanted to go over today is the plan for the next quarter and then we can talk') as $n => $w) {
            $words[] = new Word($w, 10_000 + $n * 100, 10_000 + $n * 100 + 90);
        }
        foreach (explode(' ', $tail) as $n => $w) {
            $words[] = new Word($w, 17_000 + $n * 550, 17_000 + $n * 550 + 500);
        }

        return new Segment(2, 'Client', 10_000, 22_000, implode(' ', array_map(fn (Word $w): string => $w->text, $words)), $words);
    };

    it('drops the microphone echo of only the end of a long system audio line when the levels say so', function () use ($long, $tail) {
        $segments = [new Segment(2, 'Client', 10_000, 22_000, $long), new Segment(1, 'Me', 18_300, 22_100, $tail)];

        expect(echoKept($segments, fn (): array => ECHO_LOUD_SYSTEM))->toBe(['2: '.$long])
            ->and(echoKept(array_reverse($segments), fn (): array => ECHO_LOUD_SYSTEM))->toBe(['2: '.$long]);
    });

    it('keeps it without levels, or with one of them not known: the old rule alone', function () use ($long, $tail) {
        $segments = [new Segment(2, 'Client', 10_000, 22_000, $long), new Segment(1, 'Me', 18_300, 22_100, $tail)];

        expect(echoKept($segments))->toHaveCount(2)
            ->and(echoKept($segments, fn (Segment $s): array => $s->channel === 1 ? [0.02, null] : ECHO_LOUD_SYSTEM))->toHaveCount(2);
    });

    it('drops the end of your long sentence played back on system audio', function () use ($long, $tail) {
        $segments = [new Segment(1, 'Me', 10_000, 22_000, $long), new Segment(2, 'Client', 18_400, 22_200, $tail)];

        expect(echoKept($segments, fn (): array => ECHO_LOUD_MIC))->toBe(['1: '.$long]);
    });

    it('with word times, wants the echo to start and end with the words it shares', function () use ($tail, $timed) {
        $said = $timed();
        $loud = fn (): array => ECHO_LOUD_SYSTEM;

        expect(TranscriptNormalizer::saidAt($said, 20, 29))->toBe(17_000)
            ->and(echoKept([$said, new Segment(1, 'Me', 17_300, 22_100, $tail)], $loud))->toHaveCount(1)
            ->and(echoKept([$said, new Segment(1, 'Me', 17_700, 22_100, $tail)], $loud))->toHaveCount(2)
            ->and(echoKept([$said, new Segment(1, 'Me', 17_300, 23_000, $tail)], $loud))->toHaveCount(2);
    });

    it('keeps a tail that ends well before the line kept', function () use ($long, $tail) {
        expect(echoKept([new Segment(2, 'Client', 10_000, 22_000, $long), new Segment(1, 'Me', 18_300, 20_400, $tail)], fn (): array => ECHO_LOUD_SYSTEM))->toHaveCount(2);
    });

    it('keeps the same words said again after the line, and its first words said later', function () use ($long, $tail) {
        $said = new Segment(2, 'Client', 10_000, 22_000, $long);
        $loud = fn (): array => ECHO_LOUD_SYSTEM;

        expect(echoKept([$said, new Segment(1, 'Me', 22_400, 25_000, $tail)], $loud))->toHaveCount(2)
            ->and(echoKept([$said, new Segment(1, 'Me', 14_000, 16_000, 'so what I wanted to go over today')], $loud))->toHaveCount(2);
    });

    it('finds where the shared words lie in the line kept, every run of the best score', function () {
        expect(TranscriptNormalizer::matched('budget for the new office', 'talk about the budget for the new office'))->toBe([1.0, [[3, 7]], 8])
            ->and(TranscriptNormalizer::matched('send the blue report today', 'send the blue report today and then send the blue report today again')[1])->toBe([[0, 4], [7, 11]])
            ->and(TranscriptNormalizer::saidAt(new Segment(2, 'x', 10_000, 22_000, 'x'), 21, 30))->toBe(18_400);
    });

    it('on a tie judges by the run said closest', function () {
        $said = new Segment(2, 'Client', 10_000, 22_000, 'send the blue report today and then send the blue report today again');

        expect(echoKept([$said, new Segment(1, 'Me', 17_200, 20_800, 'send the blue report today')], fn (): array => ECHO_LOUD_SYSTEM))->toHaveCount(1);
    });
});

describe('your read-back of a phrase in their line', function () {
    // The phrase is words 6-9 of 15 over 8 s (about 13.2 s in); you say it back 1.2 s after.
    $lines = [
        'English' => ['okay so the delivery address is forty two Baker Street and please ring the bell', 'forty two Baker Street'],
        'Urdu' => ['ٹھیک ہے تو ڈلیوری کا پتہ بیالیس بیکر اسٹریٹ ہے اور براہ کرم گھنٹی بجائیں', 'بیالیس بیکر اسٹریٹ'],
    ];

    it('is kept without levels, as every server engine has it', function (string $long, string $phrase) {
        $segments = [new Segment(2, 'Client', 10_000, 18_000, $long), new Segment(1, 'Me', 14_400, 16_200, $phrase)];

        expect(TranscriptNormalizer::coverage($phrase, $long))->toBeGreaterThanOrEqual(0.8)
            ->and(echoKept($segments))->toHaveCount(2);
    })->with($lines);

    it('is kept when it was louder in the microphone', function (string $long, string $phrase) {
        $segments = [new Segment(2, 'Client', 10_000, 18_000, $long), new Segment(1, 'Me', 14_400, 16_200, $phrase)];

        expect(echoKept($segments, fn (Segment $s): array => $s->channel === 1 ? ECHO_LOUD_MIC : ECHO_LOUD_SYSTEM))->toHaveCount(2);
    })->with($lines);

    it('is kept when the levels point to system audio and the line has no word times: a phrase from the middle', function (string $long, string $phrase) {
        $segments = [new Segment(2, 'Client', 10_000, 18_000, $long), new Segment(1, 'Me', 14_400, 16_200, $phrase)];

        expect(echoKept($segments, fn (): array => ECHO_LOUD_SYSTEM))->toHaveCount(2)
            ->and(echoKept($segments, fn (): array => [0.09, 0.08]))->toHaveCount(2);
    })->with($lines);

    it('is kept with word times even when the levels point to system audio: it starts after the phrase', function () {
        $words = [];
        foreach (explode(' ', 'okay so the delivery address is forty two Baker Street and please ring the bell') as $n => $w) {
            $words[] = new Word($w, 10_000 + $n * 530, 10_000 + $n * 530 + 480);
        }
        $said = new Segment(2, 'Client', 10_000, 18_000, implode(' ', array_map(fn (Word $w): string => $w->text, $words)), $words);

        expect(echoKept([$said, new Segment(1, 'Me', 14_380, 16_200, 'forty two Baker Street')], fn (): array => ECHO_LOUD_SYSTEM))->toHaveCount(2);
    });
});

describe('your confirmation after their line', function () {
    it('is kept, said back after the line ended', function (?array $levels) {
        $loud = $levels === null ? null : fn (): array => $levels;
        $end = [new Segment(2, 'Client', 10_000, 12_400, 'the total is five thousand dollars'), new Segment(1, 'Me', 12_600, 13_600, 'five thousand dollars')];
        $whole = [new Segment(2, 'Client', 10_000, 11_000, 'five thousand dollars'), new Segment(1, 'Me', 11_200, 12_000, 'five thousand dollars')];

        expect(echoKept($end, $loud))->toHaveCount(2)
            ->and(echoKept($whole, $loud))->toHaveCount(2);
    })->with(['levels pointing to system audio' => [ECHO_LOUD_SYSTEM], 'no levels' => [null]]);

    it('judges a line with no length (an engine gave no end) by its start alone', function () {
        $said = 'please send me the quarterly report';

        expect(echoKept([new Segment(2, 'Client', 10_000, 10_000, $said), new Segment(1, 'Me', 10_200, 12_000, $said)]))->toHaveCount(1)
            ->and(echoKept([new Segment(2, 'Client', 10_000, 12_000, $said), new Segment(1, 'Me', 10_200, 10_200, $said)]))->toHaveCount(1)
            ->and(echoKept([new Segment(2, 'Client', 10_000, 10_000, $said), new Segment(1, 'Me', 11_600, 12_000, $said)]))->toHaveCount(2);
    });

    it('goes when heard while the line was still said', function () {
        expect(echoKept([new Segment(2, 'Client', 10_000, 11_000, 'five thousand dollars'), new Segment(1, 'Me', 10_900, 11_200, 'five thousand dollars')]))->toHaveCount(1);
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

describe('a long passage that is cut at its full stops', function () {
    $said = ['ہم اگلے ہفتے نئی ویب سائٹ کا کام شروع کریں گے اور پہلے ہوم پیج بنائیں گے۔', 'اس کے بعد بلاگ اور رابطے کا صفحہ تیار ہو گا جس میں تین دن لگیں گے۔',
        'پھر ہم سب صفحے موبائل پر دیکھ کر چھوٹی غلطیاں ٹھیک کریں گے۔', 'آخر میں آپ کو لنک بھیج دیں گے تاکہ آپ آرام سے دیکھ لیں۔'];
    /** What a side says, one word every $each ms and $pause ms after a full stop, as the engine gives it. */
    $words = function (string $text, int $from = 10_000, int $each = 450, int $pause = 0): array {
        $words = [];
        foreach (explode(' ', $text) as $word) {
            $words[] = new Word($word, $from, $from + $each - 50);
            $from += $each + (str_ends_with($word, '۔') ? $pause : 0);
        }

        return $words;
    };
    $lines = fn (int $channel, array $words): array => TranscriptNormalizer::segmentWords($words, $channel, $channel === 1 ? 'Me' : 'Client');
    $texts = fn (array $kept): array => array_map(fn (Segment $s): array => [$s->channel, $s->text], $kept);

    it('is one passage heard twice, also when the echo lacks a full stop and is cut elsewhere', function (bool $known) use ($said, $words, $lines, $texts) {
        $theirs = $lines(2, $words(implode(' ', $said)));
        $echo = $lines(1, $words(implode(' ', [$said[0], rtrim($said[1], '۔'), $said[2], $said[3]]), 10_250));
        expect($theirs)->toHaveCount(2)->and($echo)->toHaveCount(2)->and($echo[0]->endMs)->toBeGreaterThan($theirs[0]->endMs + 2_000);

        $kept = TranscriptNormalizer::dedupeBleed(TranscriptNormalizer::sortByStart([...$theirs, ...$echo]), levels: $known ? fn (Segment $s): array => ECHO_LOUD_SYSTEM : null);

        expect($texts($kept))->toBe([[2, $said[0].' '.$said[1]], [2, $said[2].' '.$said[3]]]);
    })->with(['the levels not known' => [false], 'the other side was louder' => [true]]);

    it('goes without your own reply behind it', function (string $echoEnd, string $reply) use ($said, $words, $lines, $texts) {
        $theirs = implode(' ', array_slice($said, 0, 3));
        $echo = $lines(1, $words($said[0].' '.$said[1].' '.$echoEnd.$reply, 10_250));
        expect($echo)->toHaveCount(2)->and($echo[1]->text)->toBe($echoEnd.$reply);

        $kept = TranscriptNormalizer::dedupeBleed([...$lines(2, $words($theirs)), ...$echo]);

        expect($texts($kept))->toBe([...$texts($lines(2, $words($theirs))), [1, $echoEnd.$reply]]);
    })->with([
        'a sentence of its own' => ['', 'جی بالکل کل صبح سے شروع کریں۔'],
        'on one line with the end of the echo' => [rtrim($said[2], '۔').' ', 'جی بالکل کل صبح سے شروع۔'],
    ]);

    it('goes without your read-back of its last words, said after them', function (string $theirEnd, string $readBack, int $pause) use ($said, $words, $lines, $texts) {
        $theirs = rtrim($said[0], '۔').' '.rtrim($said[1], '۔').' '.rtrim($said[2], '۔').' '.$theirEnd;
        $echo = $lines(1, $words($theirs.' '.$readBack, 10_250, 300, $pause));
        expect($echo)->toHaveCount(2)->and($echo[1]->text)->toBe($readBack);

        $kept = TranscriptNormalizer::dedupeBleed([...$lines(2, $words($theirs, each: 300)), ...$echo]);

        expect($texts($kept))->toBe([[2, $theirs], [1, $readBack]]);
    })->with([
        'five words' => ['اس میں پورے تین دن لگیں گے۔', 'پورے تین دن لگیں گے۔', 50],
        'a price, at once' => ['اس کی قیمت پانچ ہزار ریال۔', 'پانچ ہزار ریال۔', 200],
        'a price, a little later' => ['اس کی قیمت پانچ ہزار ریال۔', 'پانچ ہزار ریال۔', 400],
        'a "not"' => ['اس سے پہلے ممکن نہیں ہے۔', 'ممکن نہیں ہے۔', 200],
    ]);

    it('ends at a silence: two of them are two, however long both are together', function () use ($said, $words, $lines) {
        $without = fn (string $text, int $stop): string => (string) preg_replace_callback('/۔/u', function () use (&$stop): string {
            return $stop-- === 0 ? '' : '۔';
        }, $text);
        [$first, $second] = [implode(' ', $said), implode(' ', [$said[2], $said[0], $said[3], $said[1]])];
        $theirs = $lines(2, [...$words($first), ...$words($second, 42_000)]);
        $echo = $lines(1, [...$words($without($first, 1), 10_250), ...$words($without($second, 1), 42_250)]);

        expect(TranscriptNormalizer::dedupeBleed(TranscriptNormalizer::sortByStart([...$theirs, ...$echo])))->toEqual($theirs);
    });

    it('goes on in its next line only after an Urdu or Arabic full stop, as what they say does', function (string $stop, bool $goesOn) use ($said, $words, $lines) {
        $text = str_replace('۔', $stop, implode(' ', $said));
        $cut = $lines(2, [...$words($text), ...$words($text, 60_000)]);

        expect(array_map(fn (Segment $s): bool => $s->goesOn, $cut))->toBe([$goesOn, false, $goesOn, false])
            ->and($cut[0]->withLanguage('ur')->goesOn)->toBe($goesOn)
            ->and($cut[0]->toArray())->not->toHaveKey('goes_on');
    })->with([['۔', true], ['؟', true], ['.', false]]);

    it('is never made of lines that an engine wrote as its own, one a sentence', function (array $segments) {
        expect(TranscriptNormalizer::dedupeBleed($segments))->toBe($segments);
    })->with([
        'your question before their answer' => [[new Segment(1, 'Me', 0, 1_100, 'پانچ ہزار ریال؟'), new Segment(2, 'Client', 1_300, 1_900, 'جی ہاں۔'), new Segment(2, 'Client', 2_000, 3_100, 'پانچ ہزار ریال۔')]],
        'your read-back while they ask on' => [[new Segment(2, 'Client', 0, 1_200, 'پانچ ہزار ڈالر۔'), new Segment(2, 'Client', 1_300, 2_600, 'کیا یہ ٹھیک ہے؟'), new Segment(1, 'Me', 1_350, 2_500, 'پانچ ہزار ڈالر۔')]],
        'you say it first' => [[new Segment(1, 'Me', 100, 1_300, 'ہم کل صبح ملتے ہیں۔'), new Segment(2, 'Client', 200, 1_000, 'جی بالکل۔'), new Segment(2, 'Client', 1_200, 2_900, 'ایک منٹ رکیے۔'), new Segment(2, 'Client', 3_000, 4_200, 'ہم کل صبح ملتے ہیں۔')]],
    ]);
});

describe('long lines and long calls', function () {
    it('keeps a long microphone line that is an echo of more than 80 words followed by your reply', function () {
        $said = echoDistinctWords(85);
        $segments = [
            new Segment(2, 'Client', 10_000, 40_000, $said),
            new Segment(1, 'Me', 10_100, 44_000, $said." yes sure I'll do it"),
        ];

        expect(echoKept($segments))->toHaveCount(2);
    });

    it('never drops a line of more than 80 words, even an 85-word echo with a 5-word reply that would score 0.89', function () {
        $said = echoDistinctWords(85);
        $mine = $said.' yes I will send it';
        $segments = [
            new Segment(2, 'Client', 10_000, 40_000, $said),
            new Segment(1, 'Me', 10_100, 43_000, $mine),
        ];

        expect(TranscriptNormalizer::coverage($mine, $said))->toBe(0.0)
            ->and(echoKept($segments))->toHaveCount(2);
    });

    it('still aligns lines of up to 80 distinct words', function () {
        $said = echoDistinctWords(85);
        $first80 = implode(' ', array_slice(explode(' ', $said), 0, 80));
        $reversed = implode(' ', array_reverse(explode(' ', $first80)));

        expect(TranscriptNormalizer::coverage($first80, $said))->toBe(1.0)
            ->and(TranscriptNormalizer::coverage($reversed, $said))->toBeLessThan(0.1)
            ->and(echoKept([new Segment(2, 'Client', 10_000, 40_000, $said), new Segment(1, 'Me', 10_100, 38_000, $first80)]))->toHaveCount(1);
    });

    it('compares a line only with the lines that start near it, so a long call stays far from n squared', function () {
        $segments = [];
        for ($i = 0; $i < 3000; $i++) {
            $segments[] = new Segment($i % 2 + 1, $i % 2 === 0 ? 'Me' : 'Client', $i * 1000, $i * 1000 + 900, implode(' ', str_split(md5('line'.$i), 8)));
        }

        $pairs = TranscriptNormalizer::nearbyPairs($segments);

        expect(count($pairs))->toBeLessThan(20 * 3000)->toBeGreaterThan(0)
            ->and(TranscriptNormalizer::dedupeBleed($segments))->toHaveCount(3000);
        foreach ($pairs as [$mine, $theirs]) {
            expect($segments[$mine]->channel)->toBe(1)->and($segments[$theirs]->channel)->toBe(2)
                ->and(TranscriptNormalizer::sameMoment($segments[$mine], $segments[$theirs]))->toBeTrue();
        }
    });

    it('finds every pair heard at the same moment, whatever the order and length of the lines', function () {
        $segments = [];
        mt_srand(7);
        for ($i = 0; $i < 300; $i++) {
            $segments[] = new Segment(mt_rand(1, 2), 'x', $start = mt_rand(0, 120_000), $start + mt_rand(300, $i % 10 === 0 ? 15_000 : 3000), 'line '.$i);
        }
        $expected = [];
        foreach ($segments as $i => $a) {
            foreach ($segments as $j => $b) {
                if ($a->channel === 1 && $b->channel === 2 && $a->startMs <= $b->endMs + 500 && $b->startMs <= $a->endMs + 500) {
                    $expected[] = [$i, $j];
                }
            }
        }

        $found = TranscriptNormalizer::nearbyPairs($segments);
        sort($found);

        expect($found)->toBe($expected);
    });

    it('drops a real echo when the lines come unsorted, and keeps the rest in the order given', function () {
        $segments = [
            new Segment(1, 'Me', 30_000, 32_000, 'Sure, I will have it ready by Thursday.'),
            new Segment(1, 'Me', 10_050, 12_600, 'can you send me the report before friday'),
            new Segment(2, 'Client', 33_000, 35_000, 'Great, thank you so much for that.'),
            new Segment(2, 'Client', 10_000, 12_500, ECHO_SAID),
        ];

        expect(echoKept($segments))->toBe([
            '1: Sure, I will have it ready by Thursday.',
            '2: Great, thank you so much for that.',
            '2: '.ECHO_SAID,
        ]);
    });
});
