<?php

declare(strict_types=1);

use App\Jobs\ReadForFactsJob;
use App\Models\ClientFact;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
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
        $things = array_values(array_unique(array_column($this->says, 2)));
        $text = static fn (int $n): string => array_find($lines, static fn (Line $line): bool => $line->ref === "L{$n}")->text;

        return new Claims(array_map(static fn (array $one): Claim => new Claim("L{$one[0]}", $one[1], 'price', 'offered', topic: $one[2], yesRef: isset($one[3]) ? "L{$one[3]}" : null, yesQuote: isset($one[3]) ? $text($one[3]) : null), $this->says),
            array_filter(array_combine($things, array_map(static fn (string $thing): ?NamedTopic => NamedTopic::fresh('price', LOST_PRICE_NAMES[$thing], [], $lines), $things))));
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
 * @return list<string> the prices of the file in the order they were said, with "waits" where the person is asked and "behind" where another one took the place
 */
function lostPriceRows(array $said, array $says): array
{
    test()->model = new LostPriceModel($says);
    app()->instance(FactModel::class, test()->model);
    $w = readJobCall(readJobFile(), array_map(static fn (string $line): array => str_starts_with($line, 'them: ') ? ['Client', substr($line, 6)] : ['Me', $line], $said));
    readJobNext($w);
    readJobRun();
    $slugs = array_column(readJobDoor($w)->topics(), 'slug', 'id');

    return ClientFact::acrossPeople()->where('client_id', $w['client']->id)->orderBy('happened_at')->orderBy('id')->get()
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
    expect(lostPriceRows($said, $says))->toBe($right);
})->with([
    'en' => [['The garden is 28,000 riyals.', 'them: And the palms?', 'The palms are 1,200 riyals.', 'them: That is a lot.', 'I can do it for 26,000 riyals.'],
        [[1, '28,000 riyals', 'garden'], [3, '1,200 riyals', 'palms'], [5, '26,000 riyals', 'garden']], ['garden 28000 offered', 'palms 1200 offered', 'garden 26000 offered waits']],
    'ar, with a yes' => [['الحديقة بثمانية وعشرين ألف ريال.', 'them: والنخل؟', 'النخل بألف وميتين ريال.', 'them: كثير يا أخي.', 'أنزل لك إلى ستة وعشرين ألف ريال.', 'them: تمام، اتفقنا.'],
        [[1, 'ثمانية وعشرين ألف ريال', 'garden'], [3, 'ألف وميتين ريال', 'palms'], [5, 'ستة وعشرين ألف ريال', 'garden', 6]], ['garden 28000 offered', 'palms 1200 offered', 'garden 26000 accepted waits']],
    'ur' => [['باغ 28000 روپے کا ہے۔', 'them: اور کھجور؟', 'کھجور 1200 روپے کی ہے۔', 'them: بہت زیادہ ہے۔', '26000 روپے کر دیتا ہوں۔'],
        [[1, '28000 روپے', 'garden'], [3, '1200 روپے', 'palms'], [5, '26000 روپے', 'garden']], ['garden 28000 offered', 'palms 1200 offered', 'garden 26000 offered waits']],
]);

it('gives a number to no thing that the talk does not lead back to', function (array $said, array $says, array $right) {
    expect(lostPriceRows($said, $says))->toBe($right);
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

it('never lets the lost price take the place of the old one, also when its line says both numbers', function () {
    expect(lostPriceRows(['The garden is 28,000 riyals.', 'The palms are 1,200 riyals.', 'them: That is a lot.', 'Not 28,000, I can do it for 26,000 riyals.'],
        [[1, '28,000 riyals', 'garden'], [2, '1,200 riyals', 'palms'], [4, '26,000 riyals', 'garden']]))->toBe(['garden 28000 offered', 'palms 1200 offered', 'garden 26000 offered waits']);
});
