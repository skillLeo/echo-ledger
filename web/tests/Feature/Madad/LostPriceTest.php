<?php

declare(strict_types=1);

use App\Jobs\ReadForFactsJob;
use App\Models\ClientFact;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NamedTopic;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Support/reading_world.php';

/*
| Two people bargain about the garden, talk about the palms in between, and come back to the garden with a new number and no name.
| The talk before that number is about the palms, so nothing proves that it is for the garden. It must not be lost for that: then the old
| price would stand there alone, and sure. The person is asked which one is right, and nothing takes the place of anything without him.
| All people, firms and prices are invented.
*/

/** A stand-in for the model that says what the test gives it: line, words, thing, and the line of a yes. */
final class LostPriceModel implements FactModel
{
    /** @var WeakMap<ReadForFactsJob, bool> the jobs that ran in this test */
    public WeakMap $ran;

    /** @param  list<array{0: int, 1: string, 2: string, 3?: int}>  $says */
    public function __construct(private readonly array $says)
    {
        readingOn(); // Else nobody would ask it.
        $this->ran = new WeakMap;
    }

    public function read(string $source, array $lines, array $topics, Closure $pay): Claims
    {
        $pay(['input_tokens' => 2000, 'output_tokens' => 1000, 'model' => ClaudeClientAi::MODEL], fn (): array => ['input_tokens' => 1000, 'output_tokens' => 100, 'model' => ClaudeClientAi::MODEL]);
        $refs = array_map(static fn (Line $line): string => $line->ref, $lines);
        // Of a long call it is asked about one part at a time.
        $says = array_values(array_filter($this->says, static fn (array $one): bool => in_array("L{$one[0]}", $refs, true)));
        $things = array_values(array_unique(array_column($says, 2)));
        $text = static fn (int $n): string => array_find($lines, static fn (Line $line): bool => $line->ref === "L{$n}")->text;
        $topic = static function (string $thing) use ($lines, $topics): ?NamedTopic {
            $known = array_find($topics, static fn (array $one): bool => $one['kind'] === 'price' && $one['names']['en'] === LOST_PRICE_NAMES[$thing]['en']);

            return $known === null ? NamedTopic::fresh('price', LOST_PRICE_NAMES[$thing], [], $lines) : NamedTopic::known($known);
        };

        return new Claims(array_map(static fn (array $one): Claim => new Claim("L{$one[0]}", $one[1], 'price', 'offered', topic: $one[2], yesRef: isset($one[3]) ? "L{$one[3]}" : null, yesQuote: isset($one[3]) ? $text($one[3]) : null), $says),
            array_filter(array_combine($things, array_map($topic, $things))));
    }

    public function version(): string
    {
        return 'p-test';
    }
}

const LOST_PRICE_NAMES = ['garden' => ['en' => 'Garden', 'ar' => 'الحديقة', 'ur' => 'باغ'], 'palms' => ['en' => 'Palms', 'ar' => 'النخل', 'ur' => 'کھجور'], 'lamp' => ['en' => 'Lamp', 'ar' => 'المصباح', 'ur' => 'لیمپ']];

/**
 * @param  list<string>  $said  our user's lines; one that begins with "them: " is the other side's
 * @param  list<array{0: int, 1: string, 2: string, 3?: int}>  $says  what the model says
 * @return array<string, mixed> the file with this call read to its end
 */
function lostPriceCall(array $said, array $says): array
{
    test()->model = new LostPriceModel($says);
    app()->instance(FactModel::class, test()->model);
    $w = readJobCall(readJobFile(), lostPriceSaid($said));
    readJobNext($w);
    readJobRun();

    return $w;
}

/**
 * @param  list<string>  $said
 * @return list<array{0: string, 1: string}>
 */
function lostPriceSaid(array $said): array
{
    return array_map(static fn (string $line): array => str_starts_with($line, 'them: ') ? ['Client', substr($line, 6)] : ['Me', $line], $said);
}

/** The words of the call as they are after somebody corrected them, and code has looked at them. */
function lostPriceCorrected(array $w, array $said): void
{
    $w['transcript']->update(['segments' => readJobLines(lostPriceSaid($said))]);
    readJobDoor($w)->wordsChanged($w['session']->id, $w['transcript']->id);
    app(CallReader::class)->lookAgain(readJobDoor($w), $w['client'], $w['user'], $w['session'], $w['transcript']->fresh());
}

/** @return list<string> the prices that are shown, in the order they were said, with "waits" where the person is asked and "behind" where another one took the place */
function lostPriceRows(array $w): array
{
    $slugs = array_column(readJobDoor($w)->topics(), 'slug', 'id');

    return ClientFact::acrossPeople()->where('client_id', $w['client']->id)->whereIn('proof_state', ['ok', 'changed'])->orderBy('happened_at')->orderBy('id')->get()
        ->map(static fn (ClientFact $fact): string => implode(' ', array_filter([str_replace('-price', '', $slugs[$fact->topic_id] ?? 'nothing'), $fact->value['value'], $fact->status, $fact->proof_state === 'changed' ? 'waits' : null, $fact->replaced_at === null ? null : 'behind'])))->all();
}

beforeEach(function () {
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    Queue::fake();
    $this->freezeSecond();
});

it('asks which price is right when the new one comes back without a name, after another thing', function (array $said, array $says, array $right) {
    expect(lostPriceRows(lostPriceCall($said, $says)))->toBe($right);
})->with([
    'en' => [['The garden is 28,000 riyals.', 'them: And the palms?', 'The palms are 1,200 riyals.', 'them: That is a lot.', 'I can do it for 26,000 riyals.'],
        [[1, '28,000 riyals', 'garden'], [3, '1,200 riyals', 'palms'], [5, '26,000 riyals', 'garden']], ['garden 28000 offered', 'palms 1200 offered', 'garden 26000 offered waits']],
    'ar, with a yes' => [['الحديقة بثمانية وعشرين ألف ريال.', 'them: والنخل؟', 'النخل بألف وميتين ريال.', 'them: كثير يا أخي.', 'أنزل لك إلى ستة وعشرين ألف ريال.', 'them: تمام، اتفقنا.'],
        [[1, 'ثمانية وعشرين ألف ريال', 'garden'], [3, 'ألف وميتين ريال', 'palms'], [5, 'ستة وعشرين ألف ريال', 'garden', 6]], ['garden 28000 offered', 'palms 1200 offered', 'garden 26000 accepted waits']],
    'ur' => [['باغ 28000 روپے کا ہے۔', 'them: اور کھجور؟', 'کھجور 1200 روپے کی ہے۔', 'them: بہت زیادہ ہے۔', '26000 روپے کر دیتا ہوں۔'],
        [[1, '28000 روپے', 'garden'], [3, '1200 روپے', 'palms'], [5, '26000 روپے', 'garden']], ['garden 28000 offered', 'palms 1200 offered', 'garden 26000 offered waits']],
]);

it('gives a number to no thing that the talk does not lead back to', function (array $said, array $says, array $right) {
    expect(lostPriceRows(lostPriceCall($said, $says)))->toBe($right);
})->with([
    'its own sentence names another thing' => [['The garden is 2,800 riyals.', 'The palms are 1,200 riyals.', 'them: Good.', 'The palms are 2,600 riyals with the soil.'],
        [[1, '2,800 riyals', 'garden'], [2, '1,200 riyals', 'palms'], [4, '2,600 riyals', 'garden']], ['garden 2800 offered', 'palms 1200 offered', 'nothing 2600 offered']],
    'its own sentence names a thing that is no topic' => [['The garden is 2,800 riyals.', 'The palms are 1,200 riyals.', 'them: Good.', 'The fence is 2,600 riyals.'],
        [[1, '2,800 riyals', 'garden'], [2, '1,200 riyals', 'palms'], [4, '2,600 riyals', 'garden']], ['garden 2800 offered', 'palms 1200 offered', 'nothing 2600 offered']],
    'the line before asks about another thing' => [['The garden is 2,800 riyals.', 'The lamp is 1,200 riyals.', 'them: And how much are the palms?', '2,600 riyals.'],
        [[1, '2,800 riyals', 'garden'], [2, '1,200 riyals', 'lamp'], [3, 'the palms', 'palms'], [4, '2,600 riyals', 'garden']], ['garden 2800 offered', 'lamp 1200 offered', 'nothing 2600 offered']],
    'a number far away from its price' => [['The garden is 28,000 riyals.', 'The palms are 1,200 riyals.', 'them: That is a lot.', 'I can do it for 900 riyals.'],
        [[1, '28,000 riyals', 'garden'], [2, '1,200 riyals', 'palms'], [4, '900 riyals', 'garden']], ['garden 28000 offered', 'palms 1200 offered', 'nothing 900 offered']],
    'the older price was only an example' => [['For example the garden would be 28,000 riyals.', 'The palms are 1,200 riyals.', 'them: That is a lot.', 'I can do it for 26,000 riyals.'],
        [[1, '28,000 riyals', 'garden'], [2, '1,200 riyals', 'palms'], [4, '26,000 riyals', 'garden']], ['palms 1200 offered', 'nothing 26000 offered']],
    'the thing has no price before it' => [['The palms are 1,200 riyals.', 'them: And the garden is nice.', 'The palms are 1,300 riyals each.', 'them: Okay.', 'I can do it for 26,000 riyals.', 'The garden is 28,000 riyals.'],
        [[1, '1,200 riyals', 'palms'], [5, '26,000 riyals', 'garden'], [6, '28,000 riyals', 'garden']], ['palms 1200 offered', 'nothing 26000 offered', 'garden 28000 offered']],
]);

it('leaves no old price alone and sure when a later one for the same thing cannot be read', function (array $said, array $says, array $right) {
    expect(lostPriceRows(lostPriceCall($said, $says)))->toBe($right);
})->with([
    'the same side named another one' => [['The lamp is 85 riyals.', 'them: That is a lot.', 'Then 78 honestly for the lamp.'],
        [[1, '85 riyals', 'lamp'], [3, '78', 'lamp']], ['nothing 85 offered']],
    'a count is no price' => [['The lamp is 85 riyals.', 'them: That is a lot.', 'Then 78 trees for the lamp.'],
        [[1, '85 riyals', 'lamp'], [3, '78', 'lamp']], ['lamp 85 offered']],
    'and the other side named one in between' => [['The lamp is 85 riyals.', 'them: I pay 80 riyals for the lamp.', 'Then 82 honestly for the lamp.'],
        [[1, '85 riyals', 'lamp'], [2, '80 riyals', 'lamp'], [3, '82', 'lamp']], ['nothing 85 offered', 'nothing 80 offered']],
    'only the other side tried a number' => [['The lamp is 85 riyals.', 'them: Then 78 honestly for the lamp.'],
        [[1, '85 riyals', 'lamp'], [2, '78', 'lamp']], ['lamp 85 offered']],
    'the same number again' => [['The lamp is 85 riyals.', 'them: That is a lot.', 'The lamp, 85 honestly.'],
        [[1, '85 riyals', 'lamp'], [3, '85', 'lamp']], ['lamp 85 offered', 'lamp 85 offered']],
    'a number far away is another thing' => [['The lamp is 95 riyals.', 'them: That is a lot.', 'Then 30 honestly for the lamp.'],
        [[1, '95 riyals', 'lamp'], [3, '30', 'lamp']], ['lamp 95 offered']],
    'the last price was read' => [['The lamp is 85 riyals.', 'Then 78 honestly for the lamp.', 'The lamp is 75 riyals.'],
        [[1, '85 riyals', 'lamp'], [2, '78', 'lamp'], [3, '75 riyals', 'lamp']], ['lamp 85 offered', 'lamp 75 offered waits']],
    'only the hundreds are said' => [['The lamp is 900 riyals.', 'them: That is a lot.', 'Fine, call it eight.'],
        [[1, '900 riyals', 'lamp'], [3, 'eight', 'lamp']], ['nothing 900 offered']],
    'only the thousands are said, ur: here it can be read, and the person is asked' => [['لیمپ کے 9000 روپے ہیں۔', 'them: زیادہ ہے۔', 'چلیں ساڑھے آٹھ کر دیتے ہیں۔'],
        [[1, '9000 روپے', 'lamp'], [3, 'ساڑھے آٹھ', 'lamp']], ['lamp 9000 offered', 'lamp 8500 offered waits']],
    'only the hundreds are said, ar' => [['المصباح بتسعمية درهم.', 'them: غالي.', 'خلاص، بثمانية.'],
        [[1, 'بتسعمية درهم', 'lamp'], [3, 'بثمانية', 'lamp']], ['nothing 900 offered']],
    'some of it comes off' => [['The lamp is 900 riyals.', 'them: That is a lot.', 'Fine, a hundred less.'],
        [[1, '900 riyals', 'lamp'], [3, 'a hundred less', 'lamp']], ['nothing 900 offered']],
    'a share of it comes off' => [['The lamp is 900 riyals.', 'them: That is a lot.', 'Fine, ten percent off.'],
        [[1, '900 riyals', 'lamp'], [3, 'ten percent off', 'lamp']], ['nothing 900 offered']],
    'some of it comes off, ur' => [['لیمپ کے 9000 روپے ہیں۔', 'them: زیادہ ہے۔', 'ایک ہزار کم کر دیں گے۔'],
        [[1, '9000 روپے', 'lamp'], [3, 'ایک ہزار', 'lamp']], ['nothing 9000 offered']],
    'the hundreds of the same price' => [['The lamp is 900 riyals.', 'them: That is a lot.', 'It is nine, honestly.'],
        [[1, '900 riyals', 'lamp'], [3, 'nine', 'lamp']], ['lamp 900 offered']],
    'the other side wants a hundred less' => [['The lamp is 900 riyals.', 'them: Fine, a hundred less.'],
        [[1, '900 riyals', 'lamp'], [2, 'a hundred less', 'lamp']], ['lamp 900 offered']],
    'less only if' => [['The lamp is 900 riyals.', 'them: That is a lot.', 'If you take ten, a hundred less.'],
        [[1, '900 riyals', 'lamp'], [3, 'a hundred less', 'lamp']], ['lamp 900 offered']],
    'nothing comes off' => [['The lamp is 900 riyals.', 'them: That is a lot.', 'No, not ten percent off.'],
        [[1, '900 riyals', 'lamp'], [3, 'ten percent off', 'lamp']], ['lamp 900 offered']],
    'eight is a count' => [['The lamp is 900 riyals.', 'them: That is a lot.', 'I have eight lamps here.'],
        [[1, '900 riyals', 'lamp'], [3, 'eight', 'lamp']], ['lamp 900 offered']],
]);

it('never lets the lost price take the place of the old one, also when its line says both numbers', function () {
    expect(lostPriceRows(lostPriceCall(['The garden is 28,000 riyals.', 'The palms are 1,200 riyals.', 'them: That is a lot.', 'Not 28,000, I can do it for 26,000 riyals.'],
        [[1, '28,000 riyals', 'garden'], [2, '1,200 riyals', 'palms'], [4, '26,000 riyals', 'garden']])))->toBe(['garden 28000 offered', 'palms 1200 offered', 'garden 26000 offered waits']);
});

const LOST_PRICE_TALK = ['The garden is 28,000 riyals.', 'The palms are 1,200 riyals.', 'them: That is a lot.', 'I can do it for 26,000 riyals.'];

const LOST_PRICE_SAYS = [[1, '28,000 riyals', 'garden'], [2, '1,200 riyals', 'palms'], [4, '26,000 riyals', 'garden']];

it('never makes the lost price a sure one because the line of the old price was corrected', function (string $now, array $rows) {
    $w = lostPriceCall(LOST_PRICE_TALK, LOST_PRICE_SAYS);
    expect(lostPriceRows($w))->toBe(['garden 28000 offered', 'palms 1200 offered', 'garden 26000 offered waits']);

    lostPriceCorrected($w, [$now, ...array_slice(LOST_PRICE_TALK, 1)]);
    expect(lostPriceRows($w))->toBe($rows);

    // The line is put back as it was, and so is the question. Nothing stands there twice.
    lostPriceCorrected($w, LOST_PRICE_TALK);
    expect(lostPriceRows($w))->toBe(['garden 28000 offered', 'palms 1200 offered', 'garden 26000 offered waits']);
})->with([
    'it was about another thing' => ['The fence is 28,000 riyals.', ['nothing 28000 offered', 'palms 1200 offered', 'nothing 26000 offered']],
    'it was an example' => ['For example the garden would be 28,000 riyals.', ['palms 1200 offered', 'nothing 26000 offered']],
    'it has no price' => ['The garden is nice.', ['palms 1200 offered', 'nothing 26000 offered']],
    'another price for the same' => ['The garden is 29,000 riyals.', ['garden 29000 offered', 'palms 1200 offered', 'garden 26000 offered waits']],
]);

it('asks about the lost price of a long call too, when the old one was read with the part before', function () {
    $far = CallReader::PART + 30;
    $said = [...array_fill(0, $far, 'them: Good.'), 'I can do it for 26,000 riyals.'];
    [$said[4], $said[$far - 3], $said[$far - 2]] = ['The garden is 28,000 riyals.', 'The palms are 1,200 riyals.', 'them: That is a lot.'];
    $w = lostPriceCall($said, [[5, '28,000 riyals', 'garden'], [$far - 2, '1,200 riyals', 'palms'], [$far + 1, '26,000 riyals', 'garden']]);

    expect(readJobSource($w)->state)->toBe('read')->and(lostPriceRows($w))->toBe(['garden 28000 offered', 'palms 1200 offered', 'garden 26000 offered waits']);
});

it('keeps the thing of a price that the person said is right, whatever is corrected in the old one', function (bool $hasYes) {
    $said = $hasYes ? [...LOST_PRICE_TALK, 'them: Okay, agreed.'] : LOST_PRICE_TALK;
    $w = lostPriceCall($said, $hasYes ? [...array_slice(LOST_PRICE_SAYS, 0, 2), [4, '26,000 riyals', 'garden', 5]] : LOST_PRICE_SAYS);
    readJobDoor($w)->confirm(ClientFact::acrossPeople()->where('client_id', $w['client']->id)->where('proof_state', 'changed')->sole()->id);
    $right = lostPriceRows($w);
    expect($right)->toContain($hasYes ? 'garden 26000 agreed' : 'garden 26000 offered');

    lostPriceCorrected($w, ['The fence is 28,000 riyals.', ...array_slice($said, 1)]);
    expect(lostPriceRows($w))->toContain($hasYes ? 'garden 26000 agreed' : 'garden 26000 offered')->not->toContain('nothing 26000 accepted')->not->toContain('nothing 26000 offered');

    lostPriceCorrected($w, $said);
    expect(lostPriceRows($w))->toBe($right);
})->with(['with a yes' => true, 'an offer' => false]);

it('keeps a day that the person said is right, and that was kept before its hour had a half of the day, when a word of its line is corrected', function (string $now, array $value) {
    $w = lostPriceCall(['The garden is 28,000 riyals.', 'We meet on 14 January at 7 pm in the big office.'], [[1, '28,000 riyals', 'garden']]);
    $line = $w['transcript']->fresh()->segments[1];
    $fact = ClientFact::acrossPeople()->where('client_id', $w['client']->id)->sole()->replicate()->forceFill(['fingerprint' => hash('sha256', 'an older reading'), 'topic_id' => null, 'kind' => 'date', 'status' => 'offered', 'verdict' => 'right', 'confirmed_at' => now(), 'segment_index' => 1,
        'value' => ['kind' => 'date', 'value' => '14-1', 'time' => 420], 'quote' => $line['text'], 'quote_start' => 0, 'quote_end' => strlen($line['text']), 'start_ms' => $line['start_ms'], 'end_ms' => $line['end_ms']]);
    $fact->save();

    lostPriceCorrected($w, ['The garden is 28,000 riyals.', $now]);
    $days = ClientFact::acrossPeople()->where('client_id', $w['client']->id)->where('kind', 'date')->where('proof_state', 'ok')->get();
    expect($days->map(static fn (ClientFact $day): array => [$day->verdict, $day->value])->all())->toEqual([$value]);
})->with([
    'the same hour' => ['We meet on 14 January at 7 pm in the new office.', ['right', ['kind' => 'date', 'value' => '14-1', 'time' => 420]]],
    'another hour' => ['We meet on 14 January at 8 pm in the new office.', [null, ['kind' => 'date', 'value' => '14-1', 'time' => 480, 'half' => 'pm']]],
]);
