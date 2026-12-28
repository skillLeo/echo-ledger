<?php

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\ShortAnswers;
use App\Services\Madad\KeyFacts\Text;

/** @return list<array{lang: string, want: string, text: string}> every answer of the shared table */
function shortAnswerRows(): array
{
    $rows = [];
    foreach (['en', 'ar', 'ur', 'ur-Latn'] as $lang) {
        foreach (['yes', 'no', 'ask'] as $want) {
            foreach (Book::table('short_answers')['answers'][$lang][$want] as $text) {
                $rows[] = ['lang' => $lang, 'want' => $want, 'text' => $text];
            }
        }
    }

    return $rows;
}

function shortAnswerOf(string $text, string $lang): ?string
{
    $toks = Text::tokens($text, $lang);

    return ShortAnswers::read($toks, mb_substr($text, $toks === [] ? 0 : $toks[count($toks) - 1]->end, null, 'UTF-8'), $lang)[0] ?? null;
}

it('reads every short answer as the shared table has it', function () {
    $wrong = [];
    foreach (shortAnswerRows() as ['lang' => $lang, 'want' => $want, 'text' => $text]) {
        $got = KeyFacts::answer($text, $lang);
        if ($got !== ($want === 'ask' ? 'not yet' : $want) || ($want === 'ask') !== (shortAnswerOf($text, $lang) === ShortAnswers::ASK)) {
            $wrong[] = "{$lang}: {$text} is ".($got ?? 'nothing').", not {$want}";
        }
    }
    expect($wrong)->toBe([])->and(count(shortAnswerRows()))->toBeGreaterThan(240);
});

it('takes no no and no open answer for a yes, whichever language the line is called', function () {
    $wrong = [];
    foreach (shortAnswerRows() as $row) {
        foreach ($row['want'] === 'yes' ? [] : ['en', 'ar', 'ur', 'ur-Latn', 'ar-AE', 'xx', null] as $lang) {
            if (KeyFacts::answer($row['text'], $lang) === 'yes') {
                $wrong[] = "{$lang}: {$row['text']}";
            }
        }
    }
    expect($wrong)->toBe([]);
});

it('takes no yes in front of a no for a yes, whatever the two are', function () {
    $wrong = [];
    foreach (['en', 'ar', 'ur', 'ur-Latn'] as $lang) {
        $of = static fn (string $want): array => array_map(static fn (string $text): string => preg_replace('/[.۔]+$/u', '', $text), Book::table('short_answers')['answers'][$lang][$want]);
        foreach ($of('yes') as $yes) {
            foreach ($of('no') as $no) {
                foreach (["{$yes}, {$no}.", "{$yes}. {$no}."] as $text) {
                    if (KeyFacts::answer($text, $lang) === 'yes' || in_array(shortAnswerOf($text, $lang), [ShortAnswers::YES, ShortAnswers::WHY_NOT], true)) {
                        $wrong[] = "{$lang}: {$text}";
                    }
                }
            }
        }
    }
    expect($wrong)->toBe([]);
});

it('takes a "why not" for a yes only behind a question that asks for one', function () {
    foreach (Book::table('short_answers')['after']['cases'] as $case) {
        $want = $case['answer'] === 'ask' ? 'not yet' : $case['answer'];
        expect(KeyFacts::answer($case['text'], $case['lang'], $case['before']))->toBe($want, json_encode($case, JSON_UNESCAPED_UNICODE))
            ->and(KeyFacts::answer($case['text'], $case['lang']))->not->toBe('yes');
    }
});

it('leaves a "not" of another sentence alone', function () {
    foreach (Book::table('short_answers')['no_answer']['cases'] as $case) {
        $got = shortAnswerOf($case['text'], $case['lang']);
        expect($got === ShortAnswers::WHY_NOT ? 'ask' : $got)->not->toBe($case['never'], $case['text']);
        if (isset($case['line'])) {
            expect(KeyFacts::answer($case['text'], $case['lang']))->not->toBe('yes', $case['text']);
        }
    }
});
