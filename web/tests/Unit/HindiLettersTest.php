<?php

declare(strict_types=1);

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Support\HindiLetters;
use App\Support\UnsureMarkers;

/*
 * Urdu speech that an engine wrote in Hindi letters, in Urdu letters: the same table as the live captions', and no number, day
 * or "not" becomes another one on the way.
 */

it('writes Hindi letters in Urdu letters, and leaves everything else as it is', function (string $heard, string $written) {
    expect(HindiLetters::inUrdu($heard))->toBe($written);
})->with([
    'a sentence' => ['आप कैसे हैं', 'آپ کیسے ہیں'],
    'a nasal at the end' => ['मैं ठीक हूँ', 'میں ٹھیک ہوں'],
    'a "not"' => ['नहीं', 'نہیں'],
    'a letter with a dot, as two signs' => ["ज\u{093C}रूर", 'زرور'],
    'the same letter as one sign' => ["\u{095B}रूर", 'زرور'],
    'English between, and a Hindi full stop' => ['meeting कल है।', 'meeting کل ہے۔'],
    'Urdu before and after' => ['جی ठीक है، میں آتا ہوں', 'جی ٹھیک ہے، میں آتا ہوں'],
    'a Hindi sign inside an Urdu word' => ['جی ٹھीک ہے', 'جی ٹھیک ہے'],
    'numbers in our digits' => ['इसकी cost 19,000 है', 'اسکی cost 19,000 ہے'],
    'no Hindi at all' => ["Opening, 5% \u{200F}آپ کیسے ہیں", "Opening, 5% \u{200F}آپ کیسے ہیں"],
    'a joiner between two letters' => ["अच्\u{200D}छा", 'اچھا'],
    'the name of God' => ['इंशाअल्लाह, अल्लाह हाफ़िज़', 'انشااللہ, اللہ ہافز'],
    'nothing' => ['', ''],
]);

/** @return array<string, string> a table of the converter of the live captions (desktop/src/lib/devanagari.ts) */
function liveLetters(string $table): array
{
    $file = (string) file_get_contents(dirname(__DIR__, 3).'/desktop/src/lib/devanagari.ts');
    expect(preg_match('/const '.$table.'\b.*?= \{(.*?)\};/su', $file, $found))->toBe(1, $table);
    preg_match_all('/"([^"]+)": "([^"]+)"/u', $found[1], $pairs);

    return array_combine($pairs[1], $pairs[2]);
}

it('writes each letter as the live captions do', function () {
    // Inside a word, because "न" alone is a whole word: the "not" of an Urdu sentence.
    foreach (liveLetters('CONSONANTS') as $letter => $urdu) {
        expect(HindiLetters::inUrdu($letter.'ा'))->toBe($urdu.'ا', $letter);
    }
    foreach (liveLetters('VOWEL_START') as $letter => $urdu) {
        expect(HindiLetters::inUrdu($letter))->toBe($urdu, "{$letter} at the start of a word");
    }
    foreach (liveLetters('VOWEL_INSIDE') as $letter => $urdu) {
        expect(HindiLetters::inUrdu('का'.$letter))->toBe('کا'.$urdu, "{$letter} inside a word");
    }
    expect(count(liveLetters('CONSONANTS')))->toBeGreaterThan(45);
});

it('writes each vowel sign and mark as the live captions do', function () {
    $file = (string) file_get_contents(dirname(__DIR__, 3).'/desktop/src/lib/devanagari.ts');
    preg_match_all('/^\s*case ".*$/mu', $file, $lines);
    $signs = 0;
    foreach ($lines[0] as $line) {
        $atEnd = preg_match('/out \+= (?:endOfWord \? )?"([^"]*)"/u', $line, $found) === 1 ? $found[1] : '';
        $inside = preg_match('/endOfWord \? "[^"]*" : "([^"]*)"/u', $line, $found) === 1 ? $found[1] : $atEnd;
        preg_match_all('/case "([^"]+)":/u', $line, $cases);
        foreach ($cases[1] as $sign) {
            $signs++;
            // "म" has no dotted form, so a dot under it changes nothing.
            expect(HindiLetters::inUrdu('म'.$sign))->toBe('م'.$atEnd, "म{$sign} at the end of a word")
                ->and(HindiLetters::inUrdu("म{$sign}ल"))->toBe("م{$inside}ل", "म{$sign}ल");
        }
    }
    expect($signs)->toBeGreaterThan(15);
});

it('leaves no sign of the Hindi script, wherever it stands', function () {
    $signs = array_map(mb_chr(...), [...range(0x0900, 0x097F), ...range(0x1CD0, 0x1CFF), ...range(0xA8E0, 0xA8FF)]);
    foreach ($signs as $sign) {
        foreach (["{$sign}", "{$sign}क", "क{$sign}", "क{$sign}ल", "ok{$sign}", "{$sign} 15,000", "ہے{$sign}"] as $heard) {
            $written = HindiLetters::inUrdu($heard);
            expect(preg_match('/[\p{Devanagari}\x{0964}\x{0965}\x{1CD0}-\x{1CFF}]/u', $written))->toBe(0, sprintf('U+%04X in "%s"', mb_ord($sign), $written))
                ->and(HindiLetters::has($written))->toBeFalse()
                ->and(HindiLetters::has($heard))->toBeTrue();
        }
    }
});

it('writes Hindi digits as the same digits', function () {
    $hindi = static fn (string $number): string => strtr($number, ['०', '१', '२', '३', '४', '५', '६', '७', '८', '९']);
    foreach (['0', '7', '10', '105', '2026', '15,000', '19,000.50', '12:30', '30-12-2026', '0300 1234567', '9876543210', '75%', '+92'] as $number) {
        expect(HindiLetters::inUrdu("कीमत {$hindi($number)} है"))->toBe("کیمت {$number} ہے");
    }
    expect(HindiLetters::inUrdu('१5 और 1५'))->toBe('15 اور 15');
});

it('makes no number word another number', function () {
    $words = explode(' ', 'एक दो तीन चार पाँच छह सात आठ नौ दस ग्यारह बारह तेरह चौदह पंद्रह सोलह सत्रह अठारह उन्नीस बीस इक्कीस बाईस तेईस चौबीस पच्चीस छब्बीस सत्ताईस अट्ठाईस उनतीस तीस '
        .'इकतीस बत्तीस तैंतीस चौंतीस पैंतीस छत्तीस सैंतीस अड़तीस उनतालीस चालीस इकतालीस बयालीस तैंतालीस चवालीस पैंतालीस छियालीस सैंतालीस अड़तालीस उनचास पचास इक्यावन बावन तिरपन चौवन पचपन छप्पन '
        .'सत्तावन अट्ठावन उनसठ साठ इकसठ बासठ तिरसठ चौंसठ पैंसठ छियासठ सड़सठ अड़सठ उनहत्तर सत्तर इकहत्तर बहत्तर तिहत्तर चौहत्तर पचहत्तर छिहत्तर सतहत्तर अठहत्तर उन्यासी अस्सी इक्यासी बयासी तिरासी '
        .'चौरासी पचासी छियासी सत्तासी अट्ठासी नवासी नब्बे इक्यानवे बानवे तिरानवे चौरानवे पचानवे छियानवे सत्तानवे अट्ठानवे निन्यानवे सौ');
    expect($words)->toHaveCount(100);
    foreach ($words as $at => $word) {
        $written = HindiLetters::inUrdu("किराया {$word} हज़ार रुपये है।");
        $numbers = array_filter(KeyFacts::read($written, 'ur'), static fn (Fact $fact): bool => in_array($fact->kind, KeyFacts::COUNT, true));
        expect(array_map(static fn (Fact $fact): float => (float) $fact->value, array_values($numbers)))->toBe([($at + 1) * 1000.0], $written);
    }
});

/** @return list<string> the facts that a check reads in [$line] */
function factsHeard(string $line): array
{
    return array_map(static fn (Fact $fact): string => trim("{$fact->kind} {$fact->value} {$fact->unit}"), KeyFacts::read($line, 'ur'));
}

it('writes the words of numbers, money and days as our checks know them, also when the engine leaves out the dots', function (string $heard, string $written) {
    expect(HindiLetters::inUrdu($heard))->toBe($written)
        ->and(HindiLetters::inUrdu(str_replace("\u{093C}", '', $heard)))->toBe($written)
        // The dotted letters as one sign each, as some engines write them.
        ->and(HindiLetters::inUrdu(strtr($heard, ["ज\u{093C}" => "\u{095B}", "फ\u{093C}" => "\u{095E}", "ड\u{093C}" => "\u{095C}", "ढ\u{093C}" => "\u{095D}", "ग\u{093C}" => "\u{095A}", "ख\u{093C}" => "\u{0959}"])))->toBe($written)
        ->and(factsHeard($written))->not->toBe([]);
})->with([
    ["पाँच हज\u{093C}ार रुपए", 'پانچ ہزار روپے'], ["साढ\u{093C}े तीन हज\u{093C}ार रुपये", 'ساڑھے تین ہزار روپے'], ["डेढ\u{093C} लाख", 'ڈیڑھ لاکھ'], ["दो करोड\u{093C}", 'دو کروڑ'], ['सौ रुपया', 'سو روپیہ'],
    ['पचास डॉलर', 'پچاس ڈالر'], ["दस फ\u{093C}ीसद", 'دس فیصد'], ["सिफ\u{093C}र आठ दो", 'صفر آٹھ دو'], ["छह ज\u{093C}ीरो", 'چھ زیرو'], ["बग\u{093C}ैर कार्ड के", 'بغیر کارڈ کے'],
    ["पंद्रह फ\u{093C}रवरी", 'پندرہ فروری'], ['पंद्रह जुलाई', 'پندرہ جولائی'], ["पाँच तारीख\u{093C}", 'پانچ تاریخ'], ["दो हफ\u{093C}्ते", 'دو ہفتے'], ['जुमे को', 'جمعے کو'], ['जुमेरात को', 'جمعرات کو'],
    ['सुबह नौ बजे', 'صبح نو بجے'], ["रोज\u{093C}ाना दस रियाल", 'روزانہ دس ریال'],
]);

it('keeps the amounts, the days and every "not" of a sentence', function (string $heard, string $written) {
    expect(factsHeard(HindiLetters::inUrdu($heard)))->toBe(factsHeard($written))->not->toBe([]);
})->with([
    'a "not" twice' => ['यह न पाँच सौ पचास रियाल का है न तिहत्तर हज़ार रियाल का।', 'یہ نہ پانچ سو پچاس ریال کا ہے نہ تہتر ہزار ریال کا۔'],
    'a day of November' => ['सेल सत्ताईस नवंबर से लगेगी।', 'سیل ستائیس نومبر سے لگے گی۔'],
    'one of December, and one that is not meant' => ['वापसी दो दिसंबर की करवा दें, बारह मई की नहीं।', 'واپسی دو دسمبر کی کروا دیں، بارہ مئی کی نہیں۔'],
    'a day of September and an hour' => ['जहाज़ सत्ताईस सितंबर को छह बजे उतरेगा।', 'جہاز ستائیس ستمبر کو چھ بجے اترے گا۔'],
    'a number told digit by digit' => ['बुकिंग का नंबर सिफ़र आठ दो सिफ़र तीन है।', 'بکنگ کا نمبر صفر آٹھ دو صفر تین ہے۔'],
    'English between' => ['parking सत्तर हज़ार दिरहम है, visitors की नहीं।', 'parking ستر ہزار درہم ہے، visitors کی نہیں۔'],
]);

/*
 * Hindi letters spell some words alike: "नो" is "no", "know" or nine, "सो" a hundred, "so" or asleep, "रु" and "रू" rupees or a
 * face. The words beside such a word tell which one it is. Where they do not, the letters stay that Urdu reads as any of
 * them, and a finished transcript marks every one, whatever was made of it (HindiLettersNeverShownTest).
 */

it('tells a "no" from nine, a "so" from a hundred and rupees from a face by the words beside it', function (string $heard, string $written, array $facts) {
    expect(HindiLetters::inUrdu($heard))->toBe($written)
        ->and(HindiLetters::inUrdu(str_replace("\u{093C}", '', $heard)))->toBe($written)
        ->and(factsHeard($written))->toBe($facts);
})->with([
    'a "no" alone' => ['नो।', 'no۔', ['not not']],
    'a "no" before a "not"' => ['नो, मैं कल नहीं आ सकता', 'no, میں کل نہیں آ سکتا', ['not not', 'day kal', 'not not']],
    'a "no" before "I"' => ['नो मैं नहीं आ सकता', 'no میں نہیں آ سکتا', ['not not', 'not not']],
    'yes or no' => ['हाँ या नो?', 'ہاں یا no?', ['not not']],
    'no problem' => ['नो प्रॉब्लम', 'no پروبلم', ['not not']],
    'no problem, right behind a price' => ['पाँच सो नो प्रॉब्लम', 'پانچ سو no پروبلم', ['number 500', 'not not']],
    'the same with a hyphen' => ['पाँच सो नो-प्रॉब्लम', 'پانچ سو no-پروبلم', ['number 500', 'not not']],
    'a "no" behind "thank you" and a comma' => ['थैंक यू, नो', 'تھینک یو, no', ['not not']],
    'a "no" behind a price and a comma' => ["पाँच हज\u{093C}ार, नो।", 'پانچ ہزار, no۔', ['number 5000', 'not not']],
    'a "no" and then a price' => ["नो, पाँच हज\u{093C}ार", 'no, پانچ ہزار', ['not not', 'number 5000']],
    'you know' => ["यू नो, रेट पाँच हज\u{093C}ार है", 'یو know, ریٹ پانچ ہزار ہے', ['number 5000']],
    'let me know, which is no day of May' => ['लेट मी नो', 'لیٹ می know', []],
    'nine o\'clock' => ['कल सुबह नो बजे', 'کل صبح نو بجے', ['day kal', 'time 540 am']],
    'half past nine' => ["साढ\u{093C}े नो बजे", 'ساڑھے نو بجے', ['time 570']],
    'eight or nine' => ['आठ या नो बजे', 'آٹھ یا نو بجے', ['time 480', 'time 540']],
    'nine or ten people, with a hyphen' => ['नो-दस लोग', 'نو-دس لوگ', ['number 10']],
    'eight or nine, with a hyphen' => ['आठ-नो', 'آٹھ-نو', ['number 8']],
    'nine twice, with a hyphen' => ['डबल-नो', 'ڈبل-نو', []],
    'from nine to five' => ['नो से पाँच बजे तक', 'نو سے پانچ بجے تک', ['time 540', 'time 300']],
    'ten past nine' => ['नो बजकर दस मिनट', 'نو بجکر دس منٹ', ['time 550']],
    'nine thousand' => ["नो हज\u{093C}ार रुपये", 'نو ہزار روپے', ['amount 9000 rupee']],
    'nine hundred and fifty' => ['नो सो पचास रुपये', 'نو سو پچاس روپے', ['amount 950 rupee']],
    'five hundred and nine' => ['पाँच सो नो', 'پانچ سو نو', ['number 509']],
    'the ninth of May' => ['नो मई को', 'نو مئی کو', ['date 9-5']],
    'a number told digit by digit' => ["ज\u{093C}ीरो तीन नो नो पाँच", 'زیرو تین نو نو پانچ', ['code 03995']],
    'nine before "in", which Urdu writes as "I"' => ['नो में से पाँच', 'نو میں سے پانچ', ['number 5']],
    'nine before a word in Urdu letters' => ['नो ہزار ریال', 'نو ہزار ریال', ['amount 9000 riyal']],
    'eight or nine, eight in Urdu letters' => ['آٹھ یا नो', 'آٹھ یا نو', ['number 8']],
    'nine at night, the night in Urdu letters' => ['رات کے नो', 'رات کے نو', []],
    'you know, "you" in Urdu letters' => ['یو नो، ٹھیک ہے', 'یو know، ٹھیک ہے', []],
    'so much' => ['थैंक यू सो मच', 'تھینک یو so مچ', []],
    'so sorry' => ['आई एम सो सॉरी', 'آئی اےم so سوری', []],
    'a "so" that begins' => ["सो आई थिंक पाँच हज\u{093C}ार है", 'so آئی تھنک پانچ ہزار ہے', ['number 5000']],
    'a "so" that ends' => ['आई थिंक सो।', 'آئی تھنک so۔', []],
    'so no problem, which is not 109' => ['सो नो प्रॉब्लम', 'so no پروبلم', ['not not']],
    'a hundred rupees' => ['सो रुपये', 'سو روپے', ['amount 100 rupee']],
    'a hundred people, behind "I think"' => ['आई थिंक सो लोग हैं', 'آئی تھنک سو لوگ ہیں', ['number 100']],
    'two hundred, before a letter of English' => ['दो सो वी आई पी', 'دو سو وی آئی پی', ['number 200']],
    'asleep' => ['वह सो गया', 'وہ سو گیا', []],
    'before the Urdu "came", which sounds like the English "I"' => ['सो आई हैं', 'سو آئی ہیں', []],
    'rupees before the number' => ['रु. 500', 'روپے. 500', ['amount 500 rupee']],
    'rupees behind it' => ['500 रु', '500 روپے', ['amount 500 rupee']],
    'rupees and digits in Hindi' => ['५०० रु॰', '500 روپے.', ['amount 500 rupee']],
    'rupees without a space' => ['रु500', 'روپے500', ['amount 500 rupee']],
    'rupees spelled long' => ["पाँच हज\u{093C}ार रू", 'پانچ ہزار روپے', ['amount 5000 rupee']],
    'rupees spelled long, before the number' => ['रू 500', 'روپے 500', ['amount 500 rupee']],
    'rupees spelled long, with a full stop' => ['कितने रू. लगे', 'کتنے روپے. لگے', []],
    'face to face' => ['रू-ब-रू', 'رو-ب-رو', []],
    'face to face, spelled short' => ['रु-ब-रु', 'رو-ب-رو', []],
    'the same with spaces' => ['रु ब रु', 'رو ب رو', []],
    'by the law' => ['कानून की रू से', 'کانون کی رو سے', []],
    'half past six with the colon of Hindi' => ['6ः30 बजे', '6:30 بجے', ['time 390']],
    'the same in Hindi digits' => ['६ः३०', '6:30', ['time 390']],
    'six, which has that sign as a letter' => ['छः बजे', 'چھ بجے', ['time 360']],
    'a word that has it' => ['दुःख', 'دہکھ', []],
]);

it('leaves the letters of nine wherever nine may be meant', function () {
    $before = "साढ\u{093C}े सवा पौने एक पाँच दस सो 9 ९ के नंबर नम्बर सेक्टर ब्लॉक फ\u{093C}ेज\u{093C} फेज फ\u{093C}्लोर फ्लोर क्लास रूम गेट पेज डबल ट्रिपल "
        .'ہزار سو کے نمبر سیکٹر بلاک فیز فلور کلاس روم گیٹ پیج ڈبل ٹرپل';
    $behind = "बजे बज बजकर बजने से तक के का की को में पर ही नंबर नम्बर वाला वाले वाली लोग लोगों बंदे बंदों आदमी बार पॉइंट डबल ट्रिपल हज\u{093C}ार लाख सौ सो रुपये रु रियाल मिनट घंटे दिन साल मई तारीख\u{093C} परसेंट 5 ५ pm "
        .'ہزار بجے بج بجکر بجنے سے تک کے کا کی کو میں پر ہی نمبر والا والے والی لوگ لوگوں بندے بندوں آدمی بار پوائنٹ ڈبل ٹرپل';
    foreach (explode(' ', $before) as $word) {
        expect(HindiLetters::inUrdu("{$word} नो"))->toEndWith(' نو', $word);
    }
    foreach (explode(' ', $behind) as $word) {
        expect(HindiLetters::inUrdu("नो {$word}"))->toStartWith('نو ', $word);
    }
    foreach (['या', 'और', 'से', 'یا', 'اور', 'سے'] as $between) {
        expect(HindiLetters::inUrdu("आठ {$between} नो"))->toEndWith(' نو', $between)
            ->and(HindiLetters::inUrdu("हाँ {$between} नो"))->toEndWith(' no', $between);
    }
});

it('writes "no" before a word of English that says so, behind a number too, and "know" behind the words that ask for it', function () {
    foreach (['प्रॉब्लम', 'प्रोब्लम', 'इश्यू', 'इशू', 'नीड', 'चांस', 'डाउट'] as $word) {
        expect(HindiLetters::inUrdu("पाँच सो नो {$word}"))->toStartWith('پانچ سو no ', $word)
            ->and(HindiLetters::inUrdu("सो नो {$word}"))->toStartWith('so no ', $word);
    }
    foreach (['आई', 'यू', 'वी', 'दे', 'मी', 'डोंट', 'डोन्ट', 'टू', 'آئی', 'یو', 'وی', 'دے', 'می', 'ڈونٹ', 'ٹو'] as $word) {
        expect(HindiLetters::inUrdu("{$word} नो"))->toEndWith(' know', $word)
            ->and(HindiLetters::inUrdu("{$word} नो बजे"))->toEndWith(' نو بجے', $word);
    }
    // A word that only begins like one of them is another word.
    expect(HindiLetters::inUrdu('पाँच सो नो चांसलर'))->toStartWith('پانچ سو نو ');
});

it('writes "so" only where English goes on, and never behind a number', function () {
    $words = ['मच', 'मेनी', 'फार', 'ऑन', 'गुड', 'नाइस', 'सॉरी', 'सोरी', "गाइज\u{093C}", 'यू', 'वी', 'इट', 'इट्स', 'दिस', 'दैट', 'दैट्स', 'देयर', 'द', "इफ\u{093C}", 'व्हाट', 'वॉट', 'व्हेन', 'व्हाई', 'हाउ', 'लेट्स', 'ओके', 'यस',
        "प्लीज\u{093C}", 'बेसिकली', 'एक्चुअली', ...array_map(static fn (string $word): string => "आई {$word}", ['एम', 'थिंक', 'विल', 'हैव', 'कैन', 'वुड', 'डोंट', 'जस्ट', 'मीन', 'गेस', 'सेड', 'नीड', 'वांट'])];
    foreach ($words as $word) {
        expect(HindiLetters::inUrdu("सो {$word}"))->toStartWith('so ', $word)
            ->and(HindiLetters::inUrdu("पाँच सो {$word}"))->toStartWith('پانچ سو ', $word);
    }
    foreach (['थिंक', 'होप', 'गेस'] as $word) {
        expect(HindiLetters::inUrdu("आई {$word} सो"))->toEndWith(' so', $word)
            ->and(HindiLetters::inUrdu("आई {$word} सो रियाल"))->toEndWith(' سو ریال', $word);
    }
    foreach (['रुपये', 'रियाल', 'लोग', 'मीटर', 'से', 'में', 'रहा', 'गया', 'जाओ', 'हम', 'आई', 'आई हैं', 'दस', 'दो', '50'] as $word) {
        expect(HindiLetters::inUrdu("सो {$word}"))->toStartWith('سو ', $word);
    }
});

it('reads 77 and 91 to 99 however they are spelled', function (int $number, string $spellings) {
    foreach (explode(' ', $spellings) as $word) {
        expect(factsHeard(HindiLetters::inUrdu("किराया {$word} हज\u{093C}ार रुपये है।")))->toBe(['amount '.($number * 1000).' rupee'], $word)
            ->and(factsHeard(HindiLetters::inUrdu("नौ सौ {$word} रियाल")))->toBe(['amount '.(900 + $number).' riyal'], $word);
    }
})->with([
    [77, 'सतहत्तर सत्तहत्तर सतहतर सत्हत्तर सथत्तर'], [91, 'इक्यानवे इक्यानबे'], [92, 'बानवे बानबे'], [93, 'तिरानवे तिरानबे'], [94, 'चौरानवे चौरानबे'], [95, 'पचानवे पचानबे पंचानवे पंचानबे'],
    [96, 'छियानवे छियानबे'], [97, 'सत्तानवे सत्तानबे'], [98, 'अट्ठानवे अट्ठानबे'], [99, 'निन्यानवे निन्यानबे निन्यानवें निन्यान्वे निन्याणवे नन्यानवे'],
]);

it('writes 77 and 99 as Urdu spells them, and no word that ends like one of them as a number', function (string $heard, string $written) {
    expect(HindiLetters::inUrdu($heard))->toBe($written);
})->with([['सतहत्तर', 'ستتر'], ['सत्तहत्तर', 'ستتر'], ['सतहतर', 'ستتر'], ['सत्हत्तर', 'ستتر'], ['सथत्तर', 'ستتر'], ['सत्तर', 'ستر'], ['निन्यानवे', 'ننانوے'], ['निन्यानबे', 'ننانوے'], ['जानवर', 'جانور'], ['मकान बेचा', 'مکان بیچا'], ['पहचान बे', 'پہچان بے'], ['मानवेंद्र', 'مانویندر']]);

it('leaves the letters of nine before things that are counted, one or many, in either script', function () {
    $counted = 'पेज पेजेज पेजेस पन्ने सफ़े सफे पीस पीसेज स्क्रीन स्क्रीन्स स्क्रीनें आइटम आइटम्स यूज़र यूजर यूज़र्स यूजर्स बच्चे बच्चों बच्चा '
        .'پیج پیجز صفحے صفحہ صفحات پیس سکرین سکرینز اسکرین اسکرینز اسکرینیں آئٹم آئٹمز یوزر یوزرز بچے بچوں بچہ';
    foreach (explode(' ', $counted) as $thing) {
        expect(HindiLetters::inUrdu("वेबसाइट में नो {$thing} हैं"))->toStartWith('ویبسائٹ میں نو ', $thing)
            ->and(HindiLetters::inUrduMarked("वेबसाइट में नो {$thing} हैं"))->toStartWith('ویبسائٹ میں [?نو] ', $thing);
    }
    // What says "no" still does.
    expect(HindiLetters::inUrdu('नो इश्यू'))->toBe('no اشیو')->and(HindiLetters::inUrdu('नो, पेज कल देंगे'))->toBe('no, پیج کل دینگے');
});

/*
 * A line of a call has no list of its words, so what is not sure in it can only say so itself: "[?word]". There that is a word
 * of several meanings that the words beside it do not decide, and no other.
 */

it('marks a word of several meanings where the words beside it do not decide which one it is', function (string $heard, string $marked) {
    expect(HindiLetters::inUrduMarked($heard))->toBe($marked)
        ->and(preg_replace(UnsureMarkers::PATTERN, '$1', $marked))->toBe(HindiLetters::inUrdu($heard));
})->with([
    'a "no" that may be nine' => ['नो।', '[?no]۔'],
    'nine between two commas' => ['आठ, नो, दस', 'آٹھ, [?no], دس'],
    'nine at the end' => ['वो नो थे', 'وو [?no] تھے'],
    'a "no" and then a price' => ['नो, पाँच हज़ार', '[?no], پانچ ہزار'],
    'nine people, or no people' => ['नो लोग आएंगे', '[?نو] لوگ آئےنگے'],
    'nine pages, or no page' => ['नो पेज की वेबसाइट', '[?نو] پیج کی ویبسائٹ'],
    'asleep, or a hundred' => ['वह सो गया', 'وہ [?سو] گیا'],
    'a hundred people' => ['आई थिंक सो लोग हैं', 'آئی تھنک [?سو] لوگ ہیں'],
    'a face, or rupees' => ['कानून की रू से', 'کانون کی [?رو] سے'],
    'rupees without a number' => ['कितने रु लगे', 'کتنے [?روپے] لگے'],
    'one on each side of a word' => ['सो जाओ या नो', '[?سو] جاؤ یا [?no]'],
    'one beside another' => ['हाँ नो नो', 'ہاں [?no] [?no]'],
    'with a hyphen' => ['हाँ-नो', 'ہاں-[?no]'],
    'with a dot under it' => ["न\u{093C}ो।", '[?no]۔'],
    'between words in Urdu letters' => ['جی नो، ٹھیک ہے', 'جی [?no]، ٹھیک ہے'],
    'beside a sure one' => ['पाँच सो रुपये, नो', 'پانچ سو روپے, [?no]'],
    // One that nobody can know decides no other: "so no" is not 109, nor "no, so sorry" nine hundred.
    'so, no' => ['तो सो नो', 'تو [?سو] [?نو]'],
    'no, so sorry' => ['नो सो सॉरी', '[?نو] so سوری'],
    'nine hundred people, or no' => ['नो सो लोग', '[?نو] [?سو] لوگ'],
    'nine rupees, or no' => ['नो रु', '[?نو] [?روپے]'],
    'so so, or a hundred twice' => ['सो सो', '[?سو] [?سو]'],
    // A day, a place in a row, or what stands behind a price is no number that counts it.
    'no meeting today' => ['आज नो मीटिंग', 'آج [?نو] میٹنگ'],
    'nobody tomorrow' => ['कल नो लोग आएंगे', 'کل [?نو] لوگ آئےنگے'],
    'no, not today' => ['नो आज नहीं', '[?نو] آج نہیں'],
    'no, the second one' => ['नो दूसरा वाला', '[?نو] دوسرا والا'],
    'no, first the price' => ['नो पहले रेट', '[?نو] پہلے ریٹ'],
    'five thousand rupees, no' => ['पाँच हज़ार रुपये नो', 'پانچ ہزار روپے [?نو]'],
    'at five o\'clock, no' => ['पाँच बजे नो', 'پانچ بجے [?نو]'],
    'yesterday he slept' => ['वह कल सो गया', 'وہ کل [?سو] گیا'],
    'today a face, or rupees' => ['आज रु लगे', 'آج [?روپے] لگے'],
    'today rupees, no' => ['आज रु नो', 'آج [?روپے] [?نو]'],
]);

it('marks no word that the words beside it decide, and nothing else that was in Hindi letters', function (string $heard) {
    expect(HindiLetters::inUrduMarked($heard))->toBe(HindiLetters::inUrdu($heard))->not->toContain('[');
})->with([
    'no problem' => ['नो प्रॉब्लम'], 'no problem behind a price' => ['पाँच सो नो-प्रॉब्लम'], 'you know' => ['यू नो, रेट पाँच हज़ार है'], 'let me know' => ['लेट मी नो'],
    'nine o\'clock' => ['कल सुबह नो बजे'], 'ten past nine' => ['नो बजकर दस मिनट'], 'ten past nine tomorrow' => ['कल नो बजकर दस मिनट'], 'nine minutes' => ['नो मिनट'], 'nine days from today' => ['आज से नो दिन'], 'eight or nine' => ['आठ या नो बजे'], 'nine thousand' => ['नो हज़ार रुपये'], 'nine hundred and fifty' => ['नो सो पचास रुपये'],
    'five hundred and nine' => ['पाँच सो नो'], 'a hundred rupees, spelled short' => ['सो रु'], 'the same with a full stop' => ['सो रु. लगे'], 'numbers one behind the other' => ['सो सो पचास रु'], 'the ninth of May' => ['नो मई को'], 'a number told digit by digit' => ['ज़ीरो तीन नो नो पाँच'], 'nine in Urdu letters beside a number' => ['نو नो ہزار'],
    'so much' => ['थैंक यू सो मच'], 'a "so" that ends' => ['आई थिंक सो।'], 'so no problem' => ['सो नो प्रॉब्लम'], 'five hundred' => ['पाँच सो'], 'a hundred rupees' => ['सो रुपये'],
    'rupees and a number' => ['रु 500'], 'a number and rupees' => ['पाँच हज़ार रू'], 'rupees with a full stop' => ['कितने रू. लगे'], 'face to face' => ['रू-ब-रू'],
    'nine as it is written' => ['नौ लोग'], 'a hundred as it is written' => ['सौ लोग'], 'words with those letters inside' => ['सोमवार नोट रुक सोना'],
    'numbers, a day and a "not"' => ['पाँच मई से पहले नहीं, ५ बजे।'], 'no Hindi at all' => ['No, not before 6:30, نو لوگ'], 'nothing' => [''],
]);
