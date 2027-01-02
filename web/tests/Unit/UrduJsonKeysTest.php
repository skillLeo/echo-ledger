<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Str;

// W-213 review: json_decode keeps the last of two equal keys without a word, so lang/ur.json is read as text: every
// key once, and nothing in the file that is not a key and its line.

/**
 * The keys of a flat JSON object as they are written, in order (duplicates kept).
 *
 * @return list<string>
 */
function urduJsonKeys(string $raw): array
{
    preg_match_all('/^\s*("(?:[^"\\\\]|\\\\.)*")\s*:\s*"(?:[^"\\\\]|\\\\.)*"\s*,?\s*$/mu', $raw, $m);

    return array_map(fn (string $key): string => (string) json_decode($key), $m[1]);
}

it('has every key of lang/ur.json once', function () {
    $raw = (string) file_get_contents(__DIR__.'/../../lang/ur.json');
    $keys = urduJsonKeys($raw);
    $twice = array_keys(array_filter(array_count_values($keys), fn (int $n): bool => $n > 1));

    expect($twice)->toBe([], 'twice in lang/ur.json: '.implode(', ', $twice))
        ->and(count($keys))->toBe(count((array) json_decode($raw, true)), 'a line of lang/ur.json is not one "key": "value"');
});

it('finds a key written twice', function () {
    expect(urduJsonKeys("{\n    \"Open\": \"a\",\n    \"Open\": \"b\"\n}\n"))->toBe(['Open', 'Open']);
});

it('has one Urdu word for one thing, the one that stands on the button, and its quotation marks the right way round', function () {
    // MX-213: words that may not stand in an Urdu text, each with the one that stands on its button: a setting, the free trial, an amount
    // to check. The computer (catalogueKeys.test.ts) and the phone (V2WordsTest) hold the same list: a new one goes into all three.
    $notThese = ['سیٹنگ' => 'ترتیبات', 'ٹرائل' => 'آزمائش', 'عدد چیک' => 'رقم چیک'];
    $lines = (array) json_decode((string) file_get_contents(__DIR__.'/../../lang/ur.json'), true);
    $turned = fn (string $line): bool => preg_match('/[“”]/u', (string) preg_replace('/“[^“”]*”/u', '', $line)) === 1;

    expect(array_filter($notThese, fn (string $word): bool => ! str_contains(implode("\n", $lines), $word)))->toBe([])
        ->and(array_keys(array_filter($lines, fn (string $line): bool => Str::contains($line, array_keys($notThese)) || $turned($line))))->toBe([])
        ->and(array_map($turned, ['”نہیں“', '“نہیں”، “ہاں”', 'نہیں']))->toBe([true, false, false]);
});

it('keeps a size and its unit on one line in Urdu', function () {
    // A no-break space between "5" and "MB": a plain one lets the number end one line and the unit start the next.
    $split = array_filter((array) json_decode((string) file_get_contents(__DIR__.'/../../lang/ur.json'), true), fn (string $line): bool => preg_match('/\d (MB|GB|KB)\b/u', $line) === 1);

    expect(array_keys($split))->toBe([]);
});

/** Whether a line laid out by its first strong letter would run left to right though its words are Urdu. */
function urduRunsLeftToRight(string $line): bool
{
    // What does not decide the side: a plural's condition, a value in its own direction, and a value's mark. The product's name is Latin.
    $seen = (string) preg_replace(['/^(\{\d+\}|\[\d+,(\d+|\*)\])/', '/\x{2068}[^\x{2069}]*\x{2069}/u', '/:brand\b/', '/:[a-zA-Z_]+|\{\w+\}/'], ['', '', 'EchoLedger', ''], $line);

    return preg_match('/\p{Arabic}/u', $seen) === 1 && preg_match('/^[^\p{L}\x{200F}]*(?=\p{L})\p{Latin}/u', $seen) === 1;
}

it('starts an Urdu line whose first word is Latin with the right-to-left mark', function () {
    // The console and dir="auto" take a line's side from its first strong letter: without U+200F "Google سے سائن اِن" reads from the wrong end.
    $wrong = [];
    foreach ((array) json_decode((string) file_get_contents(__DIR__.'/../../lang/ur.json'), true) as $key => $line) {
        foreach (str_contains((string) $key, '|') ? explode('|', $line) : [$line] as $one) {
            if (urduRunsLeftToRight($one)) {
                $wrong[] = $key;
            }
        }
    }
    foreach ((array) glob(__DIR__.'/../../lang/ur/*.php') as $file) {
        foreach (Arr::dot((array) require (string) $file) as $key => $line) {
            if (is_string($line) && urduRunsLeftToRight($line)) {
                $wrong[] = basename((string) $file).': '.$key;
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('tells which Urdu lines would run left to right', function () {
    expect(array_map(urduRunsLeftToRight(...), ['Google سے سائن اِن', ':brand پر جائیں', '(Mac یا Windows)', '{1} PDF لگائیں', "\u{200F}Google سے سائن اِن", ':count منٹ', ':used · کوئی حد نہیں', "\u{2068}.edu\u{2069} چلتا ہے", 'آپ کی Groq کلید', 'WhatsApp']))
        ->toBe([true, true, true, true, false, false, false, false, false, false]);
});
