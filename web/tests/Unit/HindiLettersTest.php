<?php

declare(strict_types=1);

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Support\HindiLetters;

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
