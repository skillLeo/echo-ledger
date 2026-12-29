<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\ClientFact;
use App\Models\ClientTopic;

require_once __DIR__.'/pack_world.php';

/** What two engines heard in one place, by the language of the call. All of it is invented. */
const TWO_WAYS_SAID = [
    'en' => ['I will pay for the logo by 21 December.', 'I will pay for the logo by 25 December.'],
    'ar' => ['سأدفع ثمن الشعار يوم 21 ديسمبر.', 'سأدفع ثمن الشعار يوم 25 ديسمبر.'],
    'ur' => ['میں لوگو کی رقم 21 دسمبر تک دے دوں گا۔', 'میں لوگو کی رقم 25 دسمبر تک دے دوں گا۔'],
];

/** A promise with two days, or a price with two sums and a yes to it, in the fifth minute of a call: as it is saved. */
function packTwoWays(CaptureSession $call, ClientTopic $topic, string $lang, bool $price = false): ClientFact
{
    [$one, $two] = $price ? ['The app is 5,000 riyals.', 'The app is 9,000 riyals.'] : TWO_WAYS_SAID[$lang];
    $value = static fn (int $n): array => $price ? ['kind' => 'amount', 'value' => [5000, 9000][$n], 'unit' => 'riyal'] : ['kind' => 'date', 'value' => ['21-12', '25-12'][$n], 'due' => ['2026-12-21', '2026-12-25'][$n]];
    $yes = $price ? ['segment_index' => 2, 'said_by' => 'me', 'quote' => 'Okay, agreed.', 'quote_start' => 0, 'quote_end' => 13, 'start_ms' => 315_000, 'end_ms' => 316_000] : null;
    $of = ['status' => $price ? 'accepted' : 'said', 'answer' => $yes];

    return packSaid($call, $topic, 310_000, $one, ['language' => $lang, 'value' => $value(0), 'proof_state' => 'doubt', 'quote_start' => 0, 'quote_end' => mb_strlen($one), ...$of,
        'second' => ['quote' => $two, 'quote_start' => 0, 'quote_end' => mb_strlen($two), 'value' => $value(1), ...$of]]);
}
