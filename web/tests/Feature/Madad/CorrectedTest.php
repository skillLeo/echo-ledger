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
    $behind = 'Five thousand riyals for the website, three thousand riyals for the app.';
    $one = 'The website is five thousand riyals';
    $same = 'The website is five thousand riyals and the app is five thousand riyals.';
    // Of a sentence this long only the words with the price are kept as the proof.
    $long = str_repeat(', as we said and wrote down here', 11).', it is five thousand riyals.';
    $twoUr = 'ویب سائٹ پانچ ہزار ریال کی ہے اور ایپ تین ہزار ریال کی ہے۔';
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
        'another one pays' => ['website', 'five thousand riyals for the website', 'Nadia pays five thousand riyals for the website.', 'Omar pays five thousand riyals for the website.', 'website 5000'],
        'another one pays, for a thing nobody knows' => ['website', 'five thousand riyals for the website', 'Nadia pays five thousand riyals for the website.', 'Omar pays five thousand riyals for the banner.', '- 5000'],
        'Arabic, another one pays' => ['website', 'خمسة آلاف ريال للموقع', 'نادية تدفع خمسة آلاف ريال للموقع.', 'سارة تدفع خمسة آلاف ريال للموقع.', 'website 5000', 'ar'],
        'Urdu, another one pays' => ['website', 'ویب سائٹ کے لیے نادیہ پانچ ہزار ریال', 'ویب سائٹ کے لیے نادیہ پانچ ہزار ریال دے گی۔', 'ویب سائٹ کے لیے سارہ پانچ ہزار ریال دے گی۔', 'website 5000', 'ur'],
        'the thing was named before, not in this line' => ['website', 'It is five thousand riyals', 'It is five thousand riyals.', 'It is six thousand riyals.', 'website 6000'],
        'the price is gone, and the next sentence has one' => ['website', 'The website is five thousand riyals', 'The website is five thousand riyals. The hosting is two thousand riyals.', 'The website is not decided. The hosting is two thousand riyals.', null],
        'a not' => ['website', 'The website is five thousand riyals', 'The website is five thousand riyals.', 'The website is not five thousand riyals.', null],
        'the line is empty but for a word' => ['website', 'The website is five thousand riyals', 'The website is five thousand riyals.', 'Good.', null],
        'Arabic, two prices as they were' => ['app', 'والتطبيق بثلاثة آلاف ريال', $twoAr, $twoAr, 'app 3000', 'ar'],
        'Arabic, the number of the first' => ['website', 'الموقع بخمسة آلاف ريال', $twoAr, 'الموقع بستة آلاف ريال والتطبيق بثلاثة آلاف ريال', 'website 6000', 'ar'],
        'Urdu, another number' => ['website', 'ویب سائٹ پانچ ہزار ریال کی ہے', 'ویب سائٹ پانچ ہزار ریال کی ہے۔', 'ویب سائٹ چھ ہزار ریال کی ہے۔', 'website 6000', 'ur'],
        'Urdu, another thing' => ['website', 'ویب سائٹ پانچ ہزار ریال کی ہے', 'ویب سائٹ پانچ ہزار ریال کی ہے۔', 'ایپ پانچ ہزار ریال کی ہے۔', 'app 5000', 'ur'],
        'two names change places: the first' => ['website', $one, $two, 'The app is five thousand riyals and the website is three thousand riyals.', 'app 5000'],
        'two names change places: the second' => ['app', 'the app is three thousand riyals', $two, 'The app is five thousand riyals and the website is three thousand riyals.', 'website 3000'],
        'two names behind their prices change places: the first' => ['website', 'Five thousand riyals for the website', $behind, 'Five thousand riyals for the app, three thousand riyals for the website.', 'app 5000'],
        'two names behind their prices change places: the second' => ['app', 'three thousand riyals for the app', $behind, 'Five thousand riyals for the app, three thousand riyals for the website.', 'website 3000'],
        'the price is for the other thing, and this one is only named' => ['website', $one, $one.'.', 'The website is ready and the app is five thousand riyals.', 'app 5000'],
        'the price is for the other thing, and this one is free' => ['website', $one, $one.'.', 'The app is five thousand riyals and the website is free.', 'app 5000'],
        'a quote of all of it, and the names change places' => ['app', 'The website is ready and the app is three thousand riyals', 'The website is ready and the app is three thousand riyals.', 'The app is ready and the website is three thousand riyals.', 'website 3000'],
        'the first of two names' => ['website', $one, $two, 'The logo is five thousand riyals and the app is three thousand riyals.', 'logo 5000'],
        'both names' => ['website', $one, $two, 'The app is five thousand riyals and the hosting is three thousand riyals.', 'app 5000'],
        'the first of two names, for a thing nobody knows' => ['website', $one, $two, 'The banner is five thousand riyals and the app is three thousand riyals.', '- 5000'],
        'one price for two things' => ['website', $one, $one.'.', 'The website and the app are five thousand riyals.', '- 5000'],
        'the name stands outside the quote' => ['website', 'it is five thousand riyals', 'The website, it is five thousand riyals.', 'The app, it is five thousand riyals.', 'app 5000'],
        'the name stands outside the quote, and something else changed' => ['website', 'it is five thousand riyals', 'The website, it is five thousand riyals.', 'So the website, it is five thousand riyals.', 'website 5000'],
        'the name stands far from the kept words' => ['website', 'it is five thousand riyals', "The website{$long}", "The app{$long}", 'app 5000'],
        'the name stands far from the kept words, and something else changed' => ['website', 'it is five thousand riyals', "The website{$long}", "Good, the website{$long}", 'website 5000'],
        'the same price twice' => ['website', $one, 'The website is five thousand riyals and the app is five thousand riyals.', 'The app is five thousand riyals and then the website is five thousand riyals.', 'website 5000'],
        'words and a number, with another price behind it' => ['website', $one, $two, 'The website will be six thousand riyals and the app is three thousand riyals.', 'website 6000'],
        'the price stands behind two things that share it, one of them new' => ['website', $one, $one.'.', 'The website and the logo, five thousand riyals, and the app is three thousand riyals.', '- 5000'],
        'a comma between the two' => ['app', 'the app three thousand riyals', 'The website five thousand riyals, the app three thousand riyals.', 'The logo five thousand riyals, the website three thousand riyals.', 'website 3000'],
        'both numbers and the words' => ['website', $one, $two, 'The website will be six thousand riyals and the app will be two thousand riyals.', 'website 6000'],
        'two new numbers for this one' => ['website', $one, $one.'.', 'The website is six thousand riyals and the website is seven thousand riyals.', null],
        'two things are named, and none of them beside the price' => ['website', $one, $one.'.', 'We spoke about the website and the app and it is five thousand riyals.', '- 5000'],
        'the thing was named before, and the words change too' => ['website', 'It is five thousand riyals', 'It is five thousand riyals.', 'So it will be six thousand riyals.', 'website 6000'],
        'Arabic, two names change places: the first' => ['website', 'الموقع بخمسة آلاف ريال', $twoAr, 'التطبيق بخمسة آلاف ريال والموقع بثلاثة آلاف ريال', 'app 5000', 'ar'],
        'Arabic, two names change places: the second' => ['app', 'والتطبيق بثلاثة آلاف ريال', $twoAr, 'التطبيق بخمسة آلاف ريال والموقع بثلاثة آلاف ريال', 'website 3000', 'ar'],
        'Arabic, this one is only named' => ['website', 'الموقع بخمسة آلاف ريال', 'الموقع بخمسة آلاف ريال', 'الموقع جاهز والتطبيق بخمسة آلاف ريال', 'app 5000', 'ar'],
        'Urdu, two names change places: the first' => ['website', 'ویب سائٹ پانچ ہزار ریال کی ہے', $twoUr, 'ایپ پانچ ہزار ریال کی ہے اور ویب سائٹ تین ہزار ریال کی ہے۔', 'app 5000', 'ur'],
        'Urdu, two names change places: the second' => ['app', 'ایپ تین ہزار ریال کی ہے', $twoUr, 'ایپ پانچ ہزار ریال کی ہے اور ویب سائٹ تین ہزار ریال کی ہے۔', 'website 3000', 'ur'],
        'Urdu, this one is only named' => ['website', 'ویب سائٹ پانچ ہزار ریال کی ہے', 'ویب سائٹ پانچ ہزار ریال کی ہے۔', 'ویب سائٹ تیار ہے اور ایپ پانچ ہزار ریال کی ہے۔', 'app 5000', 'ur'],
        'the same price for two things, and the second one is another now: the second' => ['app', 'the app is five thousand riyals', $same, 'The website is five thousand riyals and the app is six thousand riyals.', 'app 6000'],
        'the same price for two things, and the second one is another now: the first' => ['website', $one, $same, 'The website is five thousand riyals and the app is six thousand riyals.', 'website 5000'],
        'the same price for two things, and the first one is another now: the first' => ['website', $one, $same, 'The website is six thousand riyals and the app is five thousand riyals.', 'website 6000'],
        'the same price for two things, and the first one is another now: the second' => ['app', 'the app is five thousand riyals', $same, 'The website is six thousand riyals and the app is five thousand riyals.', 'app 5000'],
        'the same price for two things that stand behind it' => ['app', 'five thousand riyals for the app', 'Five thousand riyals for the website, five thousand riyals for the app.', 'Five thousand riyals for the website, six thousand riyals for the app.', 'app 6000'],
        'the same price twice, and nobody can tell which of them was meant' => ['website', 'it is five thousand riyals', 'First it is five thousand riyals and later it is five thousand riyals.', 'First it is five thousand riyals and later it is six thousand riyals.', null],
        'Arabic, the same price for two things' => ['app', 'والتطبيق بخمسة آلاف ريال', 'الموقع بخمسة آلاف ريال والتطبيق بخمسة آلاف ريال', 'الموقع بخمسة آلاف ريال والتطبيق بستة آلاف ريال', 'app 6000', 'ar'],
        'Urdu, the same price for two things' => ['app', 'ایپ پانچ ہزار ریال کی ہے', 'ویب سائٹ پانچ ہزار ریال کی ہے اور ایپ پانچ ہزار ریال کی ہے۔', 'ویب سائٹ پانچ ہزار ریال کی ہے اور ایپ چھ ہزار ریال کی ہے۔', 'app 6000', 'ur'],
        'Urdu in Latin letters, the same price for two things' => ['app', 'app paanch hazaar riyal ki hai', 'website paanch hazaar riyal ki hai aur app paanch hazaar riyal ki hai', 'website chhe hazaar riyal ki hai aur app paanch hazaar riyal ki hai', 'app 5000', 'ur-Latn'],
        'another number, for a thing nobody knows, and this one is only named' => ['website', $one, $one.'.', 'The website is ready and the banner is two thousand riyals.', null],
        'another number, for a thing nobody knows, behind it' => ['website', $one, $one.'.', 'The website is ready, and it is two thousand riyals for the banner.', null],
        'another number, and no word says that it is for this one' => ['website', $one, $one.'.', 'The website is ready and we also spoke about two thousand riyals.', null],
        'the thing was named before, and now a thing nobody knows has another number' => ['website', 'It is five thousand riyals', 'It is five thousand riyals.', 'The banner is six thousand riyals.', null],
        'the thing was named before, and now a thing nobody knows has the same number' => ['website', 'It is five thousand riyals', 'It is five thousand riyals.', 'The banner is five thousand riyals.', '- 5000'],
        'Arabic, another number for a thing nobody knows' => ['website', 'الموقع بخمسة آلاف ريال', 'الموقع بخمسة آلاف ريال', 'الموقع جاهز واللافتة بستة آلاف ريال', null, 'ar'],
        'Urdu, another number for a thing nobody knows' => ['website', 'ویب سائٹ پانچ ہزار ریال کی ہے', 'ویب سائٹ پانچ ہزار ریال کی ہے۔', 'ویب سائٹ تیار ہے اور پوسٹر چھ ہزار ریال کا ہے۔', null, 'ur'],
        'Urdu in Latin letters, another number for a thing nobody knows' => ['website', 'website paanch hazaar riyal ki hai', 'website paanch hazaar riyal ki hai', 'website tayyar hai aur poster chhe hazaar riyal ka hai', null, 'ur-Latn'],
    ];
});
