<?php

declare(strict_types=1);

use App\Models\User;

require_once __DIR__.'/Support/two_prices.php';
require_once __DIR__.'/Support/other_sentences.php';

/*
| No price of a thing disappears because of a line that gives another number, whatever that line begins with and whatever small word
| joins it to the thing. Through the gates and the saver into the file: the price is what the next call knows, or the person is asked
| about it, and what the other side said yes to stays said yes to. Only a line that names the old price itself changes it.
*/

const STAYS = [
    'later, no yes' => ['later', false], 'later, with a yes' => ['later', true], 'first, no yes' => ['first', false], 'first, with a yes' => ['first', true],
    'later, and only the first price is claimed' => ['alone', false], 'the same with a yes' => ['alone', true],
    'in the next sentence of the same line' => ['same line', false], 'the same with a yes behind the line' => ['same line', true],
    'the same, and only the first price is claimed' => ['same line alone', false], 'the same, one claimed and a yes' => ['same line alone', true],
    'behind a comma' => ['comma', false], 'behind a comma, with a yes' => ['comma', true], 'behind a comma, one claimed' => ['comma alone', false], 'behind a comma, one claimed and a yes' => ['comma alone', true],
    'the one who said yes says it' => ['theirs', true], 'the one who said yes says it, one claimed' => ['theirs alone', true],
];

/** "1,200, sorry, 340" in one breath: nothing but the number, or "it is" and the number, stands behind the comma. It can be the price of the same thing. */
const SAID_ANEW = '/^(?:(?:sorry|no|no no|actually|wait|okay|i mean|now|but|but for you|i can do)[, ]+)*(?:it is )?340 riyals\.$|^(?:(?:آسف|لا|لا لا|قصدي|بس لك|عشانك|خليها|سوری|نہیں|معاف کیجیے|مطلب|لیکن آپ کے لیے|چلیں|اب|sorry|nahi|maaf kijiye|matlab|lekin aap ke liye|chalein|ab)[،, ]+)*340 (?:ريال|ریال|riyal)[.۔]$/iu';

/**
 * @param  list<string>  $sentences  what is said about something else
 * @return list<string> those after which the 1,200 of the printer does not stand and nobody is asked about it either, or a yes to it is gone
 */
function priceLost(string $language, array $sentences, string $order, bool $hasYes): array
{
    $user = User::factory()->create();
    [$costs, $price, $other] = [PRICED['printer']['costs'][$language], PRICED_1200[$language], OTHER_340[$language]];
    $answer = 'them: '.($hasYes ? PRICED_YES[$language] : PRICED_WELL[$language]);
    $lost = [];
    // The orders later and first take every sentence, the others every fifth one: they go through the same rule.
    $sentences = in_array($order, ['later', 'first'], true) ? $sentences : array_values(array_filter($sentences, static fn (int $n): bool => $n % 5 === 0, ARRAY_FILTER_USE_KEY));
    // Behind both numbers of one line a yes says not to which of them, so there the price only stands.
    $isOneLine = str_starts_with($order, 'same line') || str_starts_with($order, 'comma');
    foreach ($sentences as $sentence) {
        $file = pricedFile($user);
        [$lines, $prices] = match ($order) {
            'later' => [[$costs, $answer, $sentence], [$hasYes ? [0, $price, 1] : [0, $price], [2, $other]]],
            'alone' => [[$costs, $answer, $sentence], [$hasYes ? [0, $price, 1] : [0, $price]]],
            'first' => [[$sentence, 'them: '.PRICED_WELL[$language], $costs, $answer], [[0, $other], $hasYes ? [2, $price, 3] : [2, $price]]],
            'theirs' => [[$costs, $answer, "them: {$sentence}"], [[0, $price, 1], [2, $other]]],
            'theirs alone' => [[$costs, $answer, "them: {$sentence}"], [[0, $price, 1]]],
            default => [[str_starts_with($order, 'same line') ? "{$costs} {$sentence}" : rtrim($costs, '.۔').($language === 'en' || $language === 'ur-Latn' ? ', ' : '، ').lcfirst($sentence), $answer],
                [$hasYes ? [0, $price, 1] : [0, $price], ...(str_ends_with($order, 'alone') ? [] : [[0, $other]])]],
        };
        pricedCall($file, 'printer', $language, $lines, $prices);
        $rows = pricedRows($file);
        $status = $hasYes && ! ($isOneLine && array_intersect($rows, ['printer 1200 offered', 'printer 1200 offered waits']) !== []) ? 'accepted' : 'offered';
        $stands = in_array("printer 1200 {$status}", $rows, true) && pricedPack($file, 'printer')['last'] === 1200;
        $isAsked = in_array("printer 1200 {$status} waits", $rows, true) && in_array(1200, pricedAsked($file) ?? [], true);
        // The other price is never a second one that nobody is asked about.
        $isBeside = in_array('printer 340 offered', $rows, true) && ! in_array(340, pricedAsked($file) ?? [], true);
        if (! ($stands || $isAsked) || $isBeside) {
            $lost[] = $sentence.' → '.implode(', ', $rows).' | the pack: '.json_encode(pricedPack($file, 'printer')).' | asked: '.json_encode(pricedAsked($file));
        }
    }

    return $lost;
}

it('never loses the price of a thing to a line with another number', function (string $language, string $order, bool $hasYes) {
    expect(priceLost($language, otherSentences($language), $order, $hasYes))->toBe([]);
})->with(array_keys(OTHER_SAYS))->with(STAYS);

it('keeps the first price and asks when somebody corrects themselves in one breath', function (string $language, bool $isAlone) {
    [$costs, $price, $other] = [PRICED['printer']['costs'][$language], PRICED_1200[$language], OTHER_340[$language]];
    $user = User::factory()->create();
    $wrong = [];
    foreach ($anew = preg_grep(SAID_ANEW, otherSentences($language)) as $sentence) {
        $file = pricedFile($user);
        pricedCall($file, 'printer', $language, [rtrim($costs, '.۔').($language === 'en' || $language === 'ur-Latn' ? ', ' : '، ').lcfirst($sentence)], [[0, $price], ...($isAlone ? [] : [[0, $other]])]);
        $rows = pricedRows($file);
        $isAsked = $rows === ['printer 1200 offered', 'printer 340 offered waits'] && pricedAsked($file) === [340, 1200] && pricedPack($file, 'printer')['last'] === 1200;
        $isAsked ?: $wrong[] = $sentence.' → '.implode(', ', $rows);
    }

    expect($wrong)->toBe([])->and(count($anew))->toBeGreaterThan(5);
})->with(array_keys(OTHER_SAYS))->with(['both are claimed' => false, 'only the first is claimed' => true]);

it('keeps the price when only the first number of a line was claimed, and asks only when the second can be for the same thing', function (string $line, array $rows, ?array $asked) {
    foreach ([false, true] as $hasYes) {
        $file = pricedFile(User::factory()->create());
        pricedCall($file, 'printer', 'en', [$line, 'them: '.($hasYes ? PRICED_YES['en'] : PRICED_WELL['en'])], [$hasYes ? [0, '1,200 riyals', 1] : [0, '1,200 riyals']]);
        expect(str_replace('accepted', 'offered', pricedRows($file)))->toBe($rows)->and(pricedPack($file, 'printer')['last'])->toBe((int) explode(' ', $rows[0])[1])->and(pricedAsked($file))->toBe($asked);
    }
})->with([
    'the ink' => ['The printer is 1,200 riyals. Sorry, the ink is 340 riyals.', ['printer 1200 offered'], null],
    'the delivery' => ['The printer is 1,200 riyals. No, delivery 340 riyals.', ['printer 1200 offered'], null],
    'the paper' => ['The printer is 1,200 riyals. Actually, the paper is 340 riyals.', ['printer 1200 offered'], null],
    'the ink behind a comma' => ['The printer is 1,200 riyals, sorry, the ink is 340 riyals.', ['printer 1200 offered'], null],
    'the same thing' => ['The printer is 1,200 riyals. Sorry, the printer is 1,000 riyals.', ['printer 1200 offered', 'printer 1000 offered waits'], [1000, 1200]],
    'nothing named' => ['The printer is 1,200 riyals, sorry, 1,000 riyals.', ['printer 1200 offered', 'printer 1000 offered waits'], [1000, 1200]],
    'a better offer' => ['The printer is 1,200 riyals okay for you I make it 1,000 riyals.', ['printer 1200 offered', 'printer 1000 offered waits'], [1000, 1200]],
    'the new number said two times' => ['The printer is 1,200 riyals, sorry, 1,000 riyals, yes, 1,000 riyals.', ['printer 1200 offered', 'printer 1000 offered waits'], [1000, 1200]],
    'hang on' => ['The printer is 1,200 riyals, hang on, no, 1,000 riyals with the valve.', ['printer 1200 offered', 'printer 1000 offered waits'], [1000, 1200]],
    'the old price is named: only the new one stands' => ['The printer is 1,200 riyals. Sorry, not 1,200 but 1,000 riyals.', ['printer 1000 offered'], null],
    'no "sorry" at all' => ['The printer is 1,200 riyals and the ink is 340 riyals.', ['printer 1200 offered'], null],
]);

it('keeps the yes when the one who gave it names another number, and takes it back when they say so', function (string $line, string $status) {
    $file = pricedFile(User::factory()->create());
    pricedCall($file, 'printer', 'en', ['The printer is 1,200 riyals.', 'them: Okay, agreed.', "them: {$line}"], [[0, '1,200 riyals', 1]]);
    expect(pricedRows($file))->toBe(["printer 1200 {$status}"])->and(pricedPack($file, 'printer')['last'])->toBe(1200);
})->with([
    'sorry, another thing' => ['Sorry, the ink is 340 riyals.', 'accepted'],
    'no, another thing' => ['No, 340 riyals for the ink.', 'accepted'],
    'but another thing' => ['But the ink is 340 riyals.', 'accepted'],
    'another number for it' => ['No, 1,000 riyals.', 'accepted'],
    'they ask for less' => ['Actually, can you do 1,000 riyals?', 'accepted'],
    'the old price is named' => ['Not 1,200 but 1,000 riyals.', 'offered'],
    'one instead of the old price' => ['1,000 riyals instead of 1,200.', 'offered'],
    'too much' => ['No, that is too much, 1,000 riyals.', 'offered'],
    'not wanted' => ['No, I do not want it, the ink is 340 riyals.', 'offered'],
    'let me think' => ['Wait, let me think about it, 1,000 riyals is better.', 'offered'],
    'no number' => ['No, wait.', 'offered'],
    'a number of things' => ['No, we need 2 printers.', 'offered'],
]);

it('takes the yes back when its giver says no to the thing beside another number, whatever word the "no" has', function (string $language, string $line, string $status) {
    foreach ([[], [PRICED_WELL[$language]]] as $between) {
        $file = pricedFile(User::factory()->create());
        pricedCall($file, 'printer', $language, [PRICED['printer']['costs'][$language], 'them: '.PRICED_YES[$language], ...$between, "them: {$line}"], [[0, PRICED_1200[$language], 1]]);
        expect(pricedRows($file))->toBe(["printer 1200 {$status}"], ($between === [] ? '' : 'after a word of the other side: ').$line);
    }
})->with([
    'no way' => ['en', 'No way, 1,000 riyals, I just saw what the others take.', 'offered'],
    'I do not agree' => ['en', "No, I don't agree, 1,000 riyals.", 'offered'],
    'I do not agree, behind the number' => ['en', '1,000 riyals, I do not agree to more.', 'offered'],
    'cancel it by its name' => ['en', 'No, wait, cancel the printer, just the ink for 340 riyals.', 'offered'],
    'cancel it, without a no' => ['en', 'Cancel the printer, just the ink for 340 riyals.', 'offered'],
    'Arabic, I do not agree' => ['ar', 'لا، ما أوافق، 1000 ريال.', 'offered'],
    'Arabic, not agreed' => ['ar', 'لا، مو موافق، 1000 ريال.', 'offered'],
    'Arabic, cancel it by its name' => ['ar', 'لا، كنسل الطابعة، بس الحبر 340 ريال.', 'offered'],
    'Urdu, I do not agree' => ['ur', 'نہیں، میں راضی نہیں، 1000 ریال۔', 'offered'],
    'Urdu, cancel it by its name' => ['ur', 'نہیں، پرنٹر کینسل کر دیں، صرف سیاہی 340 ریال کی۔', 'offered'],
    'Roman Urdu, I do not agree' => ['ur-Latn', 'nahi, main raazi nahi, 1000 riyal.', 'offered'],
    'Roman Urdu, cancel it by its name' => ['ur-Latn', 'nahi, printer cancel kar dein, sirf ink 340 riyal ki.', 'offered'],
    // Nobody said no to the printer.
    'another thing is cancelled' => ['en', 'Sorry, cancel the ink, the ink is 340 riyals.', 'accepted'],
    'no problem' => ['en', 'No problem, the ink is 340 riyals.', 'accepted'],
    'Arabic, another thing' => ['ar', 'لا، الحبر 340 ريال.', 'accepted'],
    'Urdu, another thing' => ['ur', 'نہیں، سیاہی 340 ریال کی ہے۔', 'accepted'],
    'Roman Urdu, another thing' => ['ur-Latn', 'nahi, ink 340 riyal ki hai.', 'accepted'],
    ['en', "No, I'm not okay with it, 1,000 riyals.", 'offered'],
    ['en', "1,000 riyals, otherwise I don't take it.", 'offered'],
    ['en', "I'm not taking it, 1,000 riyals is my last word.", 'offered'],
    ['en', "We don't need the printer, just ink for 340 riyals.", 'offered'],
    ['en', 'No thanks, 1,000 riyals.', 'offered'],
    ['en', "I can't do that, 1,000 riyals.", 'offered'],
    ['en', 'No deal, 1,000 riyals.', 'offered'],
    ['en', 'Never, 1,000 riyals.', 'offered'],
    ['ar', 'ما أبيها، الحبر بس 340 ريال.', 'offered'],
    ['ar', 'ما يناسبني، 1000 ريال.', 'offered'],
    ['ar', 'مستحيل، 1000 ريال.', 'offered'],
    ['ur', 'مجھے نہیں چاہیے، صرف سیاہی 340 ریال کی۔', 'offered'],
    ['ur', 'منظور نہیں، 1000 ریال۔', 'offered'],
    ['ur', 'ہرگز نہیں، 1000 ریال۔', 'offered'],
    ['ur-Latn', 'mujhe nahi chahiye, sirf ink 340 riyal ki.', 'offered'],
    ['ur-Latn', 'manzoor nahi, 1000 riyal.', 'offered'],
    ['ur-Latn', 'hargiz nahi, 1000 riyal.', 'offered'],
    ['en', 'No, cancel that, just the ink for 340 riyals.', 'offered'],
    ['en', 'I refuse, 1,000 riyals.', 'offered'],
    ['ur-Latn', 'main mutafiq nahi, 1000 riyal.', 'offered'],
    ['ur', 'میں متفق نہیں، 1000 ریال۔', 'offered'],
    // The "not" is for something else.
    ['en', "Don't cancel the printer, the ink is 340 riyals.", 'accepted'],
    ['en', 'Without the printer, the ink is 340 riyals.', 'accepted'],
    ['ur', 'پرنٹر کینسل نہ کریں، سیاہی 340 ریال کی ہے۔', 'accepted'],
    ['ur-Latn', 'printer cancel na karein, ink 340 riyal ki hai.', 'accepted'],
    ['ar', 'لا تلغي الطابعة، الحبر 340 ريال.', 'accepted'],
    ['en', "I'm not in the office tomorrow, the ink is 340 riyals.", 'accepted'],
    ['en', "Don't forget the ink, 340 riyals.", 'accepted'],
    ['en', 'The old one does not print well, the ink is 340 riyals.', 'accepted'],
    ['en', 'No, not the paper, the ink is 340 riyals.', 'accepted'],
    ['en', 'The ink is 340 riyals, not more.', 'accepted'],
    ['en', 'I did not see the ink, it was 340 riyals.', 'accepted'],
    ['en', 'The ink is not included, 340 riyals.', 'accepted'],
    ['en', 'We do not have ink, 340 riyals.', 'accepted'],
    ['ar', 'أنا مو موجود بكرة، الحبر 340 ريال.', 'accepted'],
    ['ar', 'لا تنسى الحبر، 340 ريال.', 'accepted'],
    ['ar', 'القديم ما يطبع زين، الحبر 340 ريال.', 'accepted'],
    ['ur', 'میں کل دفتر میں نہیں ہوں، سیاہی 340 ریال کی ہے۔', 'accepted'],
    ['ur', 'سیاہی نہ بھولنا، 340 ریال۔', 'accepted'],
    ['ur', 'پرانا والا ٹھیک نہیں چھاپتا، سیاہی 340 ریال کی ہے۔', 'accepted'],
    ['ur-Latn', 'main kal office mein nahi hoon, ink 340 riyal ki hai.', 'accepted'],
    ['ur-Latn', 'ink na bhoolna, 340 riyal.', 'accepted'],
]);

it('takes the yes back when the same person calls it off right behind it', function (string $language, string $line, string $status) {
    $file = pricedFile(User::factory()->create());
    pricedCall($file, 'printer', $language, [PRICED['printer']['costs'][$language], 'them: '.PRICED_YES[$language].' '.$line], [[0, PRICED_1200[$language], 1]]);
    expect(pricedRows($file))->toBe(["printer 1200 {$status}"]);
})->with([
    ['en', 'Cancel it.', 'offered'],
    ['en', "I don't want the printer.", 'offered'],
    ['en', 'Forget it.', 'offered'],
    ['ur-Latn', 'printer cancel kar dein.', 'offered'],
    ['ur', 'پرنٹر کینسل کر دیں۔', 'offered'],
    ['ar', 'كنسل الطابعة.', 'offered'],
    ['ur', 'آرڈر کینسل کر دیں۔', 'offered'],
    ['ur', 'بکنگ کینسل کر دیں۔', 'offered'],
    ['ur-Latn', 'booking cancel kar dein.', 'offered'],
    ['ur-Latn', 'order cancel kar dein.', 'offered'],
    ['ur-Latn', 'ink cancel kar dein.', 'accepted'],
    ['en', 'Cancel the ink.', 'accepted'],
    ['en', "Don't cancel it.", 'accepted'],
    ['en', 'We start on Sunday.', 'accepted'],
]);

it('tries more than 500 sentences', function () {
    expect(count(array_merge(...array_map(otherSentences(...), array_keys(OTHER_SAYS)))))->toBeGreaterThan(550);
});

it('keeps an agreed price that may be for each month where the page after the call can ask for it', function (string $language, string $said, string $price) {
    $file = pricedFile(User::factory()->create());
    pricedCall($file, 'printer', $language, [$said, 'them: '.PRICED_YES[$language]], [[0, $price, 1]]);

    expect(pricedRows($file))->toBe(['printer 700 accepted']);
})->with([
    ['en', 'The printer is 700 riyals, every month.', '700 riyals'], ['en', 'The printer is 700 riyals, per year.', '700 riyals'],
    ['ar', 'الطابعة بـ 700 ريال، كل شهر.', '700 ريال'], ['ur', 'پرنٹر 700 ریال کا ہے، ہر مہینے۔', '700 ریال'],
]);

it('takes a yes back when they speak against the thing itself, also with another price in the line', function (string $language, string $said, string $price, string $next) {
    $file = pricedFile(User::factory()->create());
    pricedCall($file, 'printer', $language, [$said, 'them: '.PRICED_YES[$language], 'me: '.['en' => 'Good. The ink is 340 riyals.', 'ar' => 'زين. الحبر بـ 340 ريال.', 'ur' => 'اچھا۔ سیاہی 340 ریال کی ہے۔'][$language], 'them: '.$next], [[0, $price, 1]]);

    expect(pricedRows($file)[0])->toBe('printer 1200 offered');
})->with([
    ['en', 'The printer is 1,200 riyals.', '1,200 riyals', "I don't agree to the printer yet, the other shop has it for 900 riyals."],
    ['ar', 'الطابعة بـ 1200 ريال.', '1200 ريال', 'ما أوافق على الطابعة، غيرك بـ 900 ريال.'],
    ['ur', 'پرنٹر 1200 ریال کا ہے۔', '1200 ریال', 'پرنٹر پر میں راضی نہیں، دوسرا 900 ریال میں دیتا ہے۔'],
]);
