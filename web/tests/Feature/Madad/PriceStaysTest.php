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
    'in the next sentence of the same line' => ['same line', false], 'behind a comma' => ['comma', false],
];

/** "1,200, sorry, 340" in one breath takes the first one back: nothing but the number, or "it is" and the number, stands behind the comma. */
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
    // The orders later and first take every sentence, the others every third one: they go through the same rule.
    $sentences = in_array($order, ['later', 'first'], true) ? $sentences : array_values(array_filter($sentences, static fn (int $n): bool => $n % 3 === 0, ARRAY_FILTER_USE_KEY));
    foreach ($order === 'comma' ? preg_grep(SAID_ANEW, $sentences, PREG_GREP_INVERT) : $sentences as $sentence) {
        $file = pricedFile($user);
        [$lines, $prices] = match ($order) {
            'later' => [[$costs, $answer, $sentence], [$hasYes ? [0, $price, 1] : [0, $price], [2, $other]]],
            'alone' => [[$costs, $answer, $sentence], [$hasYes ? [0, $price, 1] : [0, $price]]],
            'first' => [[$sentence, 'them: '.PRICED_WELL[$language], $costs, $answer], [[0, $other], $hasYes ? [2, $price, 3] : [2, $price]]],
            'same line' => [["{$costs} {$sentence}"], [[0, $price], [0, $other]]],
            default => [[rtrim($costs, '.۔').($language === 'en' || $language === 'ur-Latn' ? ', ' : '، ').lcfirst($sentence)], [[0, $price], [0, $other]]],
        };
        pricedCall($file, 'printer', $language, $lines, $prices);
        $rows = pricedRows($file);
        $status = $hasYes ? 'accepted' : 'offered';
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

it('takes the new price when somebody corrects themselves in one breath, for that line has both', function (string $language) {
    [$costs, $price, $other] = [PRICED['printer']['costs'][$language], PRICED_1200[$language], OTHER_340[$language]];
    $user = User::factory()->create();
    $wrong = [];
    foreach ($anew = preg_grep(SAID_ANEW, otherSentences($language)) as $sentence) {
        $file = pricedFile($user);
        pricedCall($file, 'printer', $language, [rtrim($costs, '.۔').($language === 'en' || $language === 'ur-Latn' ? ', ' : '، ').lcfirst($sentence)], [[0, $price], [0, $other]]);
        $rows = pricedRows($file);
        // Without any "sorry" nobody knows, and the person is asked.
        in_array($rows, [['printer 340 offered'], ['printer 1200 offered', 'printer 340 offered waits']], true) ?: $wrong[] = $sentence.' → '.implode(', ', $rows);
    }

    expect($wrong)->toBe([])->and(count($anew))->toBeGreaterThan(5);
})->with(array_keys(OTHER_SAYS));

it('tries more than 500 sentences', function () {
    expect(count(array_merge(...array_map(otherSentences(...), array_keys(OTHER_SAYS)))))->toBeGreaterThan(550);
});
