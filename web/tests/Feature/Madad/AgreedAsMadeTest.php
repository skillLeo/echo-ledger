<?php

declare(strict_types=1);

use App\Models\ClientAgreement;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\Draft\OtherWords;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\Reading\FactModel;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/Support/check_world.php';
require_once __DIR__.'/Support/other_words.php';
require_once __DIR__.'/Support/agreed_world.php';

/*
| The whole way of a line (AG-12): from the prepared page through "Check", to the page that goes out, to the yes of the other side, to
| what is known before the next call. Only what code wrote from words of the call, and nobody touched, gives a price or a day there.
*/

beforeEach(function () {
    madadOpen(base_path('routes/madad'));
    madadFlag([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_PAGE], true);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(FactModel::class, new ReadCallJobModel);
    app()->instance(PageWriter::class, new PretendPageWriter);
    app()->instance(SecondReader::class, new PretendSecondReader);
    app()->instance(OtherWords::class, new PretendOtherWords);
    Queue::fake();
    $this->travelTo('2027-01-05 10:00:00');
});

/** @param  list<array<string, mixed>>  $more */
function asMadeWorld(array $line = [], array $more = [], ?string $fact = 'a-fact-of-the-call'): array
{
    $w = checkWorld([]);
    $w['topic'] = packTopic($w['client'], 'website', 'price', ['en' => 'Website']);
    $w['draft']->update(['body' => [...$w['draft']->body, 'lines' => [checkLine('l1', ['topic' => $w['topic']->id, 'fact' => $fact, ...$line]), ...$more]]]);

    return $w;
}

/** The page that "Next: send" makes, sent and said yes to: its id. */
function asMadeAgreed(array $w): string
{
    checkNext($w)->assertSessionHasNoErrors();
    $id = checkDid($w)['page']['id'];
    test()->travel(1)->minutes();
    agreedDoor($w['client'])->press($id, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    test()->travel(1)->minutes();
    agreedAnswer($w['client'], $id, 'yes');
    test()->travel(1)->minutes();

    return $id;
}

/** @return array<string, mixed>|null */
function asMadeDeal(array $w): ?array
{
    return Known::of($w['client']->refresh())->deals[$w['topic']->id] ?? null;
}

it('is sure of a price that went from the call to the page and that nobody touched', function (array $line, array $value) {
    $w = asMadeWorld($line);
    $page = asMadeAgreed($w);
    expect(asMadeDeal($w))->toMatchArray(['agreed_page' => ['id' => $page, 'line' => 'l1', 'version' => 1]])->and(array_intersect_key(asMadeDeal($w)['value'], $value))->toEqual($value);

    // Only what it was made from is in the page beside the words, and it says nothing about the call.
    $sent = agreedDoor($w['client'])->page($page)->body()['points'][0];
    expect($sent['made'])->toMatch('/^[0-9a-f]{64}$/')->and(json_encode($sent))->not->toContain('a-fact-of-the-call');
})->with([
    'as it is' => [[], ['value' => 5000, 'unit' => 'SAR']],
    'with more in its name' => [['label' => ['en' => 'Website, 8 pages']], ['value' => 5000]],
    'each month' => [['note' => ['en' => 'each month']], ['value' => 5000, 'per' => 'month']],
]);

it('only quotes it as soon as a person did something to the line', function (Closure $does, string $quote, array $line = []) {
    $w = asMadeWorld($line);
    $does($w);
    $page = asMadeAgreed($w);
    $open = CallPack::of($w['client']->refresh())['open'];
    expect(asMadeDeal($w))->toBeNull()->and(array_column($open, 'text'))->toBe([$quote])->and($open[0])->toMatchArray(['look' => true])->and(json_encode($open[0]))->toContain($page)
        ->and(json_encode($open))->not->toContain('confirmed');
})->with([
    'another name' => [fn (array $w) => checkPress($w, 'edit', 'l1', ['why' => 'said', 'label' => ['en' => 'Hosting'], 'money' => '5,000', 'unit' => 'SAR'])->assertStatus(303), 'Hosting: 5,000 SAR'],
    'another price' => [fn (array $w) => checkPress($w, 'edit', 'l1', ['why' => 'want', 'label' => ['en' => 'Website'], 'money' => '4,500', 'unit' => 'SAR'])->assertStatus(303), 'Website: 4,500 SAR'],
    'its "each month" is gone' => [fn (array $w) => checkPress($w, 'edit', 'l1', ['why' => 'said', 'label' => ['en' => 'Website price'], 'money' => '5,000', 'unit' => 'SAR'])->assertStatus(303), 'Website price: 5,000 SAR', ['note' => ['en' => 'each month']]],
]);

it('has no sure price from a line that was not made from words of the call', function () {
    $w = asMadeWorld(fact: null);
    asMadeAgreed($w);
    expect(asMadeDeal($w))->toBeNull();
});

it('is sure of nothing older once the person adds a price to the next page', function () {
    $w = asMadeWorld();
    asMadeAgreed($w);
    expect(asMadeDeal($w)['value']['value'])->toBe(5000);

    $logo = packTopic($w['client'], 'logo', 'price', ['en' => 'Logo']);
    $next = agreedYesPage($w['client'], null, [agreedLine('l', $logo, agreedMoney(500), 'Logo')], now()->addHour()->timezone('Asia/Riyadh')->format('Y-m-d H:i'));
    test()->travel(3)->hours();
    expect(asMadeDeal($w)['value']['value'])->toBe(5000);

    // The same page, and the person had written "Total: 4,500" on it.
    ClientAgreement::query()->whereKey($next)->delete();
    agreedYesPage($w['client'], null, [agreedLine('l', $logo, agreedMoney(500), 'Logo'), agreedLine('t', null, agreedMoney(4500), 'Total')], now()->addHour()->timezone('Asia/Riyadh')->format('Y-m-d H:i'));
    test()->travel(3)->hours();
    expect(asMadeDeal($w))->toBeNull()->and(Known::of($w['client'])->deals)->toHaveKey($logo->id);
});

it('takes a mark from nobody: not from a browser, and not from a later version of the page', function () {
    $was = ['title' => ['en' => 'New website'], 'call' => ['day' => '2026-12-01', 'time' => '15:12', 'zone' => 'Asia/Riyadh'], 'people' => [['id' => 'me', 'name' => ['en' => 'Khalid']], ['id' => 'them', 'name' => ['en' => 'James']]],
        'points' => [agreedLine('a', Str::random(26), agreedMoney(5000)), array_diff_key(agreedLine('b', Str::random(26), agreedMoney(300), 'Hosting'), ['made' => 0])]];
    $was = Body::checked($was);
    $now = $was;
    $now['points'][0] = [...$now['points'][0], 'value' => agreedMoney(4500)];
    $now['points'][0]['made'] = Body::mark($now['points'][0]);
    $now['points'][1]['made'] = Body::mark($now['points'][1]);
    $now['points'][2] = agreedLine('c', Str::random(26), agreedMoney(100), 'Logo');
    $now = Body::checked($now, was: $was);
    expect(array_column($now['points'], 'made'))->toBe([])->and(array_map(fn (array $line): bool => Body::isAsMade($now, $line), $now['points']))->toBe([false, false, false])
        ->and(Body::isAsMade($was, $was['points'][0]))->toBeTrue();
});

it('is counted from an untouched line only', function () {
    $price = agreedLine('p', 'topic-of-the-price', agreedMoney(5000));
    $half = agreedLine('h', 'topic-of-the-half', ['percent' => 50, 'of' => 'p'], 'First payment');
    expect(Body::isAsMade(['points' => [$price, $half]], $half))->toBeTrue()
        // Code writes the money that it comes to, and that is no change.
        ->and(Body::isAsMade(['points' => [$price, $half]], [...$half, 'value' => [...$half['value'], ...agreedMoney(2500)]]))->toBeTrue()
        ->and(Body::isAsMade(['points' => [agreedTyped($price, ['value' => agreedMoney(4500)]), $half]], $half))->toBeFalse();
});
