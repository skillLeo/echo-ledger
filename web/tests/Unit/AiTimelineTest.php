<?php

declare(strict_types=1);

use App\Services\AiExport\AiTimeline;

/*
 * AIX-01 (docs/API.md "For AI, with screens"): which screen goes with which moment of the speech. Every time is ms from
 * the recording's start, the clock of both a segment's start_ms/end_ms and a screen's at_ms.
 */

/** @return list<array{id: int, start_ms: int, end_ms: int, speaker: string, text: string}> */
function aiSegments(): array
{
    return [
        ['id' => 1, 'start_ms' => 5_000, 'end_ms' => 9_000, 'speaker' => 'Me', 'text' => 'Let me share my screen'],
        ['id' => 2, 'start_ms' => 12_000, 'end_ms' => 20_000, 'speaker' => 'Client', 'text' => 'I see the invoice now'],
        ['id' => 3, 'start_ms' => 30_000, 'end_ms' => 33_000, 'speaker' => 'Me', 'text' => 'Click here to pay'],
    ];
}

/** @return list<string> "s1", "#2" … in the order interleave gives */
function aiOrder(array $items): array
{
    return array_map(fn (array $i): string => $i['type'] === 'segment' ? 's'.$i['segment']['id'] : '#'.$i['screen']['n'], $items);
}

describe('interleave', function () {
    it('puts a screen before the first word, after the last and between two lines', function () {
        $screens = [
            ['n' => 1, 'at_ms' => 1_000],
            ['n' => 2, 'at_ms' => 10_500],
            ['n' => 3, 'at_ms' => 40_000],
        ];
        $items = AiTimeline::interleave(aiSegments(), $screens);

        expect(aiOrder($items))->toBe(['#1', 's1', '#2', 's2', 's3', '#3']);
        $byN = array_column(array_map(fn (array $i): array => $i + ['n' => $i['screen']['n'] ?? null], array_filter($items, fn (array $i): bool => $i['type'] === 'screen')), null, 'n');
        expect([$byN[1]['segment_before'], $byN[1]['segment_after'], $byN[1]['during_segment']])->toBe([null, 1, null])
            ->and([$byN[2]['segment_before'], $byN[2]['segment_after'], $byN[2]['during_segment']])->toBe([1, 2, null])
            ->and([$byN[3]['segment_before'], $byN[3]['segment_after'], $byN[3]['during_segment']])->toBe([3, null, null]);
    });

    it('puts a screen taken mid-line right after that line and names it', function () {
        $items = AiTimeline::interleave(aiSegments(), [['n' => 1, 'at_ms' => 15_250]]);

        expect(aiOrder($items))->toBe(['s1', 's2', '#1', 's3'])
            ->and($items[2]['during_segment'])->toBe(2)
            ->and($items[2]['segment_before'])->toBe(2)
            ->and($items[2]['segment_after'])->toBe(3);
    });

    it('counts a line from its first ms up to, not including, its last', function () {
        $atStart = AiTimeline::interleave(aiSegments(), [['n' => 1, 'at_ms' => 12_000]]);
        $atEnd = AiTimeline::interleave(aiSegments(), [['n' => 1, 'at_ms' => 20_000]]);
        $justBefore = AiTimeline::interleave(aiSegments(), [['n' => 1, 'at_ms' => 11_999]]);

        expect(aiOrder($atStart))->toBe(['s1', 's2', '#1', 's3'])->and($atStart[2]['during_segment'])->toBe(2)
            ->and(aiOrder($atEnd))->toBe(['s1', 's2', '#1', 's3'])->and($atEnd[2]['during_segment'])->toBeNull()
            ->and(aiOrder($justBefore))->toBe(['s1', '#1', 's2', 's3'])->and($justBefore[1]['during_segment'])->toBeNull();
    });

    it('keeps screens at the same moment, and lines that start together, in the order given', function () {
        $segments = [
            ['id' => 1, 'start_ms' => 1_000, 'end_ms' => 5_000, 'speaker' => 'Me', 'text' => 'a'],
            ['id' => 2, 'start_ms' => 1_000, 'end_ms' => 3_000, 'speaker' => 'Client', 'text' => 'b'],
        ];
        $screens = [['n' => 2, 'at_ms' => 4_000], ['n' => 1, 'at_ms' => 4_000], ['n' => 3, 'at_ms' => 4_000]];
        $items = AiTimeline::interleave($segments, $screens);

        expect(aiOrder($items))->toBe(['s1', 's2', '#2', '#1', '#3'])
            // Line 2 ended at 3 s; line 1 runs to 5 s, so that is the one being said.
            ->and(array_column(array_slice($items, 2), 'during_segment'))->toBe([1, 1, 1]);
    });

    it('sorts lines and screens by their time whatever order they come in', function () {
        $segments = array_reverse(aiSegments());
        $screens = [['n' => 2, 'at_ms' => 31_000], ['n' => 1, 'at_ms' => 6_000]];

        expect(aiOrder(AiTimeline::interleave($segments, $screens)))->toBe(['s1', '#1', 's2', 's3', '#2']);
    });

    it('works without screens and without lines', function () {
        expect(aiOrder(AiTimeline::interleave(aiSegments(), [])))->toBe(['s1', 's2', 's3'])
            ->and(aiOrder(AiTimeline::interleave([], [['n' => 1, 'at_ms' => 0]])))->toBe(['#1'])
            ->and(AiTimeline::interleave([], []))->toBe([]);
    });
});

describe('times and names', function () {
    it('writes mm:ss under an hour and hh:mm:ss from an hour, rounded down to the second', function () {
        expect(AiTimeline::clock(0))->toBe('00:00')
            ->and(AiTimeline::clock(252_999))->toBe('04:12')
            ->and(AiTimeline::clock(3_599_999))->toBe('59:59')
            ->and(AiTimeline::clock(3_600_000))->toBe('01:00:00')
            ->and(AiTimeline::clock(3_725_500))->toBe('01:02:05')
            ->and(AiTimeline::clock(36_000_000 + 61_000))->toBe('10:01:01')
            ->and(AiTimeline::clock(-5))->toBe('00:00');
    });

    it('names a screen file by its number and time, in its own format', function () {
        expect(AiTimeline::fileName(3, 12, 252_000, 'png'))->toBe('screens/003_04m12s.png')
            ->and(AiTimeline::fileName(12, 12, 3_725_000, 'webp'))->toBe('screens/012_01h02m05s.webp')
            ->and(AiTimeline::fileName(7, 1200, 0, 'jpg'))->toBe('screens/0007_00m00s.jpg');
    });

    it('captions a screen with its number, time, app and window', function () {
        expect(AiTimeline::caption(3, 252_000, 'Chrome', 'Invoice #42'))->toBe('Screen 3 at 04:12. App: Chrome. Window: "Invoice #42"')
            ->and(AiTimeline::caption(3, 252_000, null, null))->toBe('Screen 3 at 04:12')
            ->and(AiTimeline::caption(3, 252_000, ' ', 'Orders'))->toBe('Screen 3 at 04:12. Window: "Orders"');
    });

    it('writes one time format for the whole export: hh:mm:ss everywhere when the recording is an hour or longer', function () {
        expect(AiTimeline::hours(3_599_999))->toBeFalse()
            ->and(AiTimeline::hours(3_600_000))->toBeTrue()
            ->and(AiTimeline::clock(1_500_000, hours: true))->toBe('00:25:00')
            ->and(AiTimeline::clock(3_661_000, hours: true))->toBe('01:01:01')
            ->and(AiTimeline::clock(1_500_000, hours: false))->toBe('25:00')
            ->and(AiTimeline::fileName(3, 12, 252_000, 'png', hours: true))->toBe('screens/003_00h04m12s.png')
            ->and(AiTimeline::fileName(3, 12, 252_000, 'png', hours: false))->toBe('screens/003_04m12s.png')
            ->and(AiTimeline::caption(3, 252_000, 'Chrome', null, hours: true))->toBe('Screen 3 at 00:04:12. App: Chrome');
    });

    it('isolates right-to-left words so a line keeps its time and speaker left to right', function () {
        expect(AiTimeline::isolate('I see the invoice'))->toBe('I see the invoice')
            ->and(AiTimeline::isolate('قیمت ٹھیک ہے'))->toBe("\u{2067}قیمت ٹھیک ہے\u{2069}")
            // Mostly left to right with some Urdu: its first letters decide.
            ->and(AiTimeline::isolate('Invoice total قیمت'))->toBe("\u{2068}Invoice total قیمت\u{2069}")
            ->and(AiTimeline::isolate(''))->toBe('')
            ->and(AiTimeline::hasRtl('Omar Khan'))->toBeFalse()
            ->and(AiTimeline::hasRtl('عمر'))->toBeTrue();
    });

    it('trims the text read on a screen to about 1500 characters, at a word', function () {
        $long = trim(str_repeat('invoice total ', 200));
        $cut = (string) AiTimeline::ocr($long);

        expect(AiTimeline::ocr("  \n "))->toBeNull()
            ->and(AiTimeline::ocr(null))->toBeNull()
            ->and(AiTimeline::ocr("  Invoice #42\n\n\n\nTotal 85,000  "))->toBe("Invoice #42\n\nTotal 85,000")
            ->and(mb_strlen($cut))->toBeLessThanOrEqual(AiTimeline::OCR_CHARS)
            ->and($cut)->toEndWith('…')
            ->and($cut)->not->toContain('invoice total invoic…');
    });
});

describe('said around', function () {
    it('gives what was said from 10 s before the screen to 10 s after it, speaker by speaker', function () {
        expect(AiTimeline::saidAround(21_000, aiSegments()))->toBe("Client: I see the invoice now\nMe: Click here to pay")
            ->and(AiTimeline::saidAround(19_000, aiSegments()))->toBe("Me: Let me share my screen\nClient: I see the invoice now")
            ->and(AiTimeline::saidAround(100_000, aiSegments()))->toBe('');
    });

    it('cuts at the words when the line has word times that match its text', function () {
        $segments = [[
            'id' => 1, 'start_ms' => 0, 'end_ms' => 40_000, 'speaker' => 'Me', 'text' => 'one two three four',
            'words' => [
                ['text' => 'one', 'start_ms' => 0, 'end_ms' => 1_000],
                ['text' => 'two', 'start_ms' => 9_000, 'end_ms' => 10_000],
                ['text' => 'three', 'start_ms' => 25_000, 'end_ms' => 26_000],
                ['text' => 'four', 'start_ms' => 39_000, 'end_ms' => 40_000],
            ],
        ]];

        expect(AiTimeline::saidAround(20_000, $segments))->toBe('Me: two three');
        // An edited line no longer matches its words: the whole line, never stale words.
        $segments[0]['text'] = 'one two 3 four';
        expect(AiTimeline::saidAround(20_000, $segments))->toBe('Me: one two 3 four');
    });

    it('starts at the recording start for a screen in its first 10 seconds', function () {
        expect(AiTimeline::saidAround(500, aiSegments()))->toBe('Me: Let me share my screen');
    });
});
