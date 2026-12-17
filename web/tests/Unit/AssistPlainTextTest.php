<?php

declare(strict_types=1);

use App\Services\Assist\Http\PlainText;

/*
 * The natural style's promise in HTTP mode (services/assist-relay/src/plain.rs): a model's list, bold or heading made
 * one plain paragraph as the words stream, and an answer that followed the instruction left as it is.
 */

/** $text in every split into two chunks, and word by word, gives the same as all at once. */
function plainOf(string $text): string
{
    $whole = PlainText::text($text);
    $chars = mb_str_split($text);
    for ($at = 1; $at < count($chars); $at++) {
        $filter = new PlainText;
        $out = $filter->feed(implode('', array_slice($chars, 0, $at))).$filter->feed(implode('', array_slice($chars, $at))).$filter->finish();
        expect($out)->toBe($whole, "split at {$at} of {$text}");
    }
    $filter = new PlainText;
    $out = '';
    foreach (preg_split('/(?<=\s)/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $chunk) {
        $out .= $filter->feed($chunk);
    }
    expect($out.$filter->finish())->toBe($whole, "word by word: {$text}");

    return $whole;
}

it('leaves a paragraph that followed the instruction as it is', function (string $text) {
    $filter = new PlainText;
    expect($filter->feed($text).$filter->finish())->toBe($text)
        ->and($filter->changed())->toBeFalse()
        ->and(plainOf($text))->toBe($text);
})->with([
    "Hmm, yeah, so I'd say four years. Most of it on the payments service at Bazaar, about 15,000 orders a day.",
    "Right, I'd say one month. I could start on the first of March.",
    'SKIP',
    'So the short answer is 2024, when we moved to queues - it halved the wait.',
    'Um, 3 things really: speed, cost and the team.',
    "Sure, I can do that.\nUrdu: وہ پوچھ رہی ہیں کہ آپ کب شروع کر سکتے ہیں۔",
    "Roughly 12 weeks, I'd say.\nRoman Urdu: Woh pooch rahi hain ke kitna waqt lagega.",
    '-based pricing works for us.',
    '2025 was the year we shipped it.',
    '12.5 percent, as I said.',
    'Says next week is fine.',
]);

it('turns bullets, bold, headings and the Say next label into sentences of one paragraph, as the relay does', function (string $text, string $plain) {
    expect(plainOf($text))->toBe($plain);
    $filter = new PlainText;
    $filter->feed($text);
    $filter->finish();
    expect($filter->changed())->toBeTrue();
    // The relay's own cases, so both transports show the same.
    $relay = (string) file_get_contents(dirname(__DIR__, 3).'/services/assist-relay/src/plain.rs');
    expect($relay)->toContain(json_encode($plain, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
})->with([
    ["Yes, I've built payments.\n- **Stripe** and local wallets\n- cut failures by **30%**\nSay next: what does your stack look like?", "Yes, I've built payments. Stripe and local wallets. Cut failures by 30%. What does your stack look like?"],
    ["## My answer\n1. Four years of Laravel\n2) the payments service at Bazaar", 'My answer. Four years of Laravel. The payments service at Bazaar'],
    ["* one month\n* negotiable", 'One month. Negotiable'],
    ["I'd say:\n\n• speed\n• cost", "I'd say: speed. Cost"],
    ["Four years.\n\nMostly `Rust`.", 'Four years. Mostly Rust.'],
    ["- **One month** notice\n- can start in March\nUrdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔", "One month notice. Can start in March\nUrdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔"],
]);

it('applies to the natural style and the Humanize rewrite only', function () {
    expect(PlainText::applies('answer', 'natural'))->toBeTrue()
        ->and(PlainText::applies('help_now', 'natural'))->toBeTrue()
        ->and(PlainText::applies('regenerate', 'natural'))->toBeTrue()
        ->and(PlainText::applies('humanize', 'full'))->toBeTrue()
        ->and(PlainText::applies('detailed', 'natural'))->toBeFalse()
        ->and(PlainText::applies('translate', 'natural'))->toBeFalse();
    foreach (['keywords', 'outline', 'full'] as $level) {
        expect(PlainText::applies('answer', $level))->toBeFalse();
    }
});
