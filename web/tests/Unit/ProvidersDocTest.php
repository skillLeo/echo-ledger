<?php

declare(strict_types=1);

use App\Stt\LanguageRouter;

/*
 * GT-05: the engine order the docs give is the order in the code (LanguageRouter::DEFAULT_FINAL_ROUTES), so the docs
 * cannot go out of date again when the Accuracy Lab moves a language to another engine.
 */

/** @var array<string, string> a doc's engine name (its first word or words) => the engine's key */
const PROVIDERS_DOC_ENGINES = [
    'Groq Whisper' => 'groq',
    'Whisper large-v3 on Groq' => 'groq',
    'Soniox' => 'soniox',
    'AssemblyAI' => 'assemblyai',
    'ElevenLabs' => 'elevenlabs',
    'Gemini' => 'gemini',
    'Azure' => 'azure_mai',
];

/** @var array<string, string> a doc's language words => the routing key */
const PROVIDERS_DOC_LANGUAGES = [
    'English' => 'en',
    'Urdu' => 'ur',
    'Arabic' => 'ar',
    'Other' => LanguageRouter::OTHER,
    'other languages' => LanguageRouter::OTHER,
    'Auto' => LanguageRouter::AUTO,
];

it('gives the engine per language in docs/PROVIDERS.md in the order of the code', function () {
    $doc = (string) file_get_contents(dirname(__DIR__, 3).'/docs/PROVIDERS.md');
    $engine = function (string $cell): string {
        foreach (PROVIDERS_DOC_ENGINES as $name => $key) {
            if (str_starts_with(trim($cell), $name)) {
                return $key;
            }
        }
        throw new RuntimeException("No engine known for \"{$cell}\" in docs/PROVIDERS.md");
    };

    // The table right after "Engine per language": | Language | 1st | 2nd | 3rd | …, one row per routing key.
    $start = strpos($doc, '**Engine per language.**');
    expect($start)->not->toBeFalse();
    preg_match('/\| Language \| 1st \| 2nd \| 3rd \|(?: 4th \|)?\n\|[-|]+\|\n((?:\|.*\|\n)+)/', substr($doc, (int) $start), $table);
    expect($table)->not->toBeEmpty();

    $rows = [];
    foreach (explode("\n", trim($table[1])) as $line) {
        $cells = array_map('trim', explode('|', trim($line, '|')));
        $language = array_shift($cells);
        expect(PROVIDERS_DOC_LANGUAGES)->toHaveKey($language);
        $rows[PROVIDERS_DOC_LANGUAGES[$language]] = array_map($engine, $cells);
    }

    expect($rows)->toBe(LanguageRouter::DEFAULT_FINAL_ROUTES);
});

it('names in docs/research/provider-privacy.md the languages each engine is first for, as the code does', function () {
    $doc = (string) file_get_contents(dirname(__DIR__, 3).'/docs/research/provider-privacy.md');
    $firstFor = [];
    foreach (LanguageRouter::DEFAULT_FINAL_ROUTES as $key => $list) {
        $firstFor[$list[0]][] = $key;
    }

    $seen = [];
    foreach (explode("\n", $doc) as $line) {
        $cells = array_map('trim', explode('|', trim($line, '| ')));
        if (count($cells) < 2 || ! str_contains($cells[1], 'Final transcripts')) {
            continue;
        }
        $key = null;
        foreach (PROVIDERS_DOC_ENGINES as $name => $engine) {
            if (str_starts_with($cells[0], $name)) {
                $key = $engine;
                break;
            }
        }
        // Only the engines of the default lists (Azure's row says "optional": in no list).
        if ($key === null || ! in_array($key, array_merge(...array_values(LanguageRouter::DEFAULT_FINAL_ROUTES)), true)) {
            continue;
        }
        $seen[] = $key;
        // "Final transcripts (first for English, Urdu, other languages and Auto)": exactly the keys whose list it heads.
        preg_match('/first for ([^)]*)\)/', $cells[1], $named);
        $languages = $named === [] ? [] : array_map(fn (string $words): string => PROVIDERS_DOC_LANGUAGES[trim($words)]
            ?? throw new RuntimeException("Unknown language \"{$words}\" for {$key}"), preg_split('/, | and /', $named[1]) ?: []);
        sort($languages);
        $expected = $firstFor[$key] ?? [];
        sort($expected);
        expect($languages)->toBe($expected, "{$key}: {$cells[1]}");
        if ($expected === []) {
            expect($cells[1])->toContain('a later choice for every language');
        }
    }

    // Every engine of the default lists has its row.
    $all = array_values(array_unique(array_merge(...array_values(LanguageRouter::DEFAULT_FINAL_ROUTES))));
    sort($all);
    $seen = array_values(array_unique($seen));
    sort($seen);
    expect($seen)->toBe($all);
});
