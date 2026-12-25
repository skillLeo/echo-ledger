<?php

declare(strict_types=1);

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Reading\Corrected;
use App\Services\Madad\Reading\NamedTopic;

/*
| What a fact still says after a person corrected words of its line (App\Services\Madad\Reading\Corrected), with the real gates
| and without a model. All prices are invented.
*/

/** @return array<string, NamedTopic> the things of the file, by id */
function correctedTopics(): array
{
    $topics = [];
    foreach (['website' => ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ'], 'app' => ['en' => 'App', 'ar' => 'التطبيق', 'ur' => 'ایپ'], 'logo' => ['en' => 'Logo'], 'hosting' => ['en' => 'Hosting']] as $id => $names) {
        $topics[$id] = NamedTopic::known(['id' => $id, 'slug' => $id, 'kind' => 'price', 'names' => $names, 'words' => [], 'holds' => [], 'made_by' => 'ai', 'made_at' => now(), 'confirmed_at' => null, 'asked_at' => null]);
    }

    return $topics;
}

/** @return string|null "website 5000", with "-" for no thing; null when the line says it no more */
function correctedSays(string $topic, string $quote, string $before, string $after, string $lang): ?string
{
    $line = static fn (string $text): Line => new Line(ref: 'L1', text: $text, side: 'me', speaker: 'Me', language: $lang, index: 0, startMs: 0, endMs: 4000);
    $gates = static function (Claim $claim, Line $line): ?array {
        $found = Gates::run('call', [$line], [$claim])->facts[0] ?? null;

        return $found === null ? null : [...$found->columns(), 'topic_id' => $claim->topic];
    };
    $topics = correctedTopics();
    $was = $gates(new Claim('L1', $quote, 'price', 'offered', topic: $topic, topicWords: $topics[$topic]->all()), $line($before)) ?? throw new LogicException("The gates refuse: {$before}");
    $fact = [...$was, 'answer' => null, 'source' => ['line' => 0, 'quote_start' => $was['quote_start']]];
    $now = (new Corrected($topics))->read($fact, $line($after), fn (Claim $claim): ?array => $gates($claim, $line($after)));

    return $now === null ? null : ($now['topic_id'] ?? '-').' '.$now['value']['value'];
}

it('reads a corrected line as a person would, and never gives a price to a thing on a guess', function (string $topic, string $quote, string $before, string $after, ?string $says, string $lang = 'en') {
    expect(correctedSays($topic, $quote, $before, $after, $lang))->toBe($says);
})->with(function (): array {
    $two = 'The website is five thousand riyals and the app is three thousand riyals.';
    $twoAr = 'الموقع بخمسة آلاف ريال والتطبيق بثلاثة آلاف ريال';

    return [
        'nothing in it changed: the first of two prices' => ['website', 'The website is five thousand riyals', $two, $two, 'website 5000'],
        'nothing in it changed: the second one' => ['app', 'the app is three thousand riyals', $two, $two, 'app 3000'],
        'something else in the line changed' => ['app', 'the app is three thousand riyals', 'Good. '.$two, 'Good morning. '.$two, 'app 3000'],
        'the number of the first' => ['website', 'The website is five thousand riyals', $two, 'The website is six thousand riyals and the app is three thousand riyals.', 'website 6000'],
        'the number of the first, asked for the second' => ['app', 'the app is three thousand riyals', $two, 'The website is six thousand riyals and the app is three thousand riyals.', 'app 3000'],
        'a word beside two prices' => ['app', 'the app is three thousand riyals', $two, 'The website is five thousand riyals and then the app is three thousand riyals.', 'app 3000'],
        'the names behind the prices' => ['app', 'three thousand riyals for the app', 'It is five thousand riyals for the website and three thousand riyals for the app.', 'It is five thousand riyals for the website and two thousand riyals for the app.', 'app 2000'],
        'one price, other words around it' => ['website', 'The website is five thousand riyals', 'The website is five thousand riyals.', 'The website costs six thousand riyals.', 'website 6000'],
        'two things in it, and only the number changed' => ['website', 'The website with the logo is five thousand riyals', 'The website with the logo is five thousand riyals.', 'The website with the logo is six thousand riyals.', 'website 6000'],
        'two things in it, and nobody can tell' => ['website', 'The website is five thousand riyals', 'The website is five thousand riyals.', 'The website can wait and the hosting is two thousand riyals.', null],
        'another thing that is known' => ['website', 'The website is five thousand riyals', 'The website is five thousand riyals.', 'The logo is five thousand riyals.', 'logo 5000'],
        'a thing nobody knows' => ['website', 'The website is five thousand riyals', 'The website is five thousand riyals.', 'The banner is five thousand riyals.', '- 5000'],
        'a thing nobody knows, with another number' => ['website', 'The website is five thousand riyals', 'The website is five thousand riyals.', 'The banner is two thousand riyals.', null],
        'the thing was named before, not in this line' => ['website', 'It is five thousand riyals', 'It is five thousand riyals.', 'It is six thousand riyals.', 'website 6000'],
        'the price is gone, and the next sentence has one' => ['website', 'The website is five thousand riyals', 'The website is five thousand riyals. The hosting is two thousand riyals.', 'The website is not decided. The hosting is two thousand riyals.', null],
        'a not' => ['website', 'The website is five thousand riyals', 'The website is five thousand riyals.', 'The website is not five thousand riyals.', null],
        'the line is empty but for a word' => ['website', 'The website is five thousand riyals', 'The website is five thousand riyals.', 'Good.', null],
        'Arabic, two prices as they were' => ['app', 'والتطبيق بثلاثة آلاف ريال', $twoAr, $twoAr, 'app 3000', 'ar'],
        'Arabic, the number of the first' => ['website', 'الموقع بخمسة آلاف ريال', $twoAr, 'الموقع بستة آلاف ريال والتطبيق بثلاثة آلاف ريال', 'website 6000', 'ar'],
        'Urdu, another number' => ['website', 'ویب سائٹ پانچ ہزار ریال کی ہے', 'ویب سائٹ پانچ ہزار ریال کی ہے۔', 'ویب سائٹ چھ ہزار ریال کی ہے۔', 'website 6000', 'ur'],
        'Urdu, another thing' => ['website', 'ویب سائٹ پانچ ہزار ریال کی ہے', 'ویب سائٹ پانچ ہزار ریال کی ہے۔', 'ایپ پانچ ہزار ریال کی ہے۔', 'app 5000', 'ur'],
    ];
});
