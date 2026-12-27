<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Signing\AgreementMaker;
use App\Services\Madad\Signing\Between;

/*
| The line that says who an agreement is between. The names that its owner typed stand in it as they are, also when one of them
| sounds like a price. Whatever somebody writes into it later is read like every other line.
*/

/** An agreement as AgreementMaker makes it, with [$says] as the line of names. */
function betweenBody(string $says = 'Between Khalid Al Amri, Two Dollars Shop, Riyadh; James Carter, Harbor Foods, London'): array
{
    return [
        'title' => ['en' => 'New website'],
        'people' => [['id' => 'khalid', 'name' => ['en' => 'Khalid Al Amri']], ['id' => 'james', 'name' => ['en' => 'James Carter']]],
        'points' => [
            ['id' => 'price', 'group' => 'terms', 'label' => ['en' => 'Website'], 'value' => ['money' => 500000, 'unit' => 'SAR']],
            ['id' => 'logo', 'group' => 'tasks', 'who' => 'james', 'text' => ['en' => 'Sends the logo']],
            ['id' => Between::LINE, 'group' => 'terms', 'tag' => 'you', 'text' => ['en' => $says]],
        ],
    ];
}

/** Why it was refused, or null. */
function betweenRefused(Closure $what): ?Reason
{
    try {
        $what();
    } catch (Refused $no) {
        return $no->reason;
    }

    return null;
}

/** [$body] with [$says] as its line of names. */
function betweenSays(array $body, string $says): array
{
    $at = array_find_key($body['points'], fn (array $line): bool => $line['id'] === Between::LINE);
    $body['points'][$at]['text'] = ['en' => $says];

    return $body;
}

it('takes a name that sounds like a price, and only in an agreement', function () {
    expect(betweenRefused(fn () => Page::draft(betweenBody(), 'khalid', ['james'], Kind::Agreement)))->toBeNull()
        ->and(betweenRefused(fn () => Page::draft(betweenBody(), 'khalid', ['james'])))->toBe(Reason::WordsDiffer);
});

it('lets nobody write a price into it later', function (string $says) {
    $page = Page::draft(betweenBody(), 'khalid', ['james'], Kind::Agreement);

    // The other person asks for it, or its owner sends it.
    expect(betweenRefused(fn () => Body::withChanges($page->body(), Body::changes([['id' => 'c1', 'kind' => 'change', 'why' => 'want', 'line' => Between::LINE, 'text' => ['en' => $says]]]))))->toBe(Reason::WordsDiffer)
        ->and(betweenRefused(fn () => Body::checked(betweenSays($page->body(), $says), was: $page->body())))->toBe(Reason::WordsDiffer);
})->with([
    'Between Khalid Al Amri and James Carter, for 3,000 SAR',
    'Between Khalid Al Amri, Two Dollars Shop, Riyadh; James Carter, Harbor Foods, London. The price is 3,000 SAR.',
    'Between Khalid Al Amri and James Carter, with 20% off',
]);

it('takes a name that was corrected, and keeps the old one while another line changes', function () {
    $page = Page::draft(betweenBody(), 'khalid', ['james'], Kind::Agreement);
    $right = 'Between Khalid Al Amri, Riyadh; James Carter, Harbor Foods Limited, London';
    $body = $page->body();
    $body['points'][] = ['id' => 'more', 'group' => 'tasks', 'who' => 'james', 'text' => ['en' => 'Sends the pictures']];

    expect(betweenRefused(fn () => Body::withChanges($page->body(), Body::changes([['id' => 'c1', 'kind' => 'change', 'why' => 'want', 'line' => Between::LINE, 'text' => ['en' => $right]]]))))->toBeNull()
        ->and(betweenRefused(fn () => Body::checked(betweenSays($page->body(), $right), was: $page->body())))->toBeNull()
        ->and(betweenRefused(fn () => Body::checked($body, was: $page->body())))->toBeNull()
        ->and(betweenRefused(fn () => Body::withChanges($page->body(), Body::changes([['id' => 'c1', 'kind' => 'remove', 'why' => 'want', 'line' => 'logo']]))))->toBeNull();
});

it('does not look for an office in the names, but in what was written into them later', function () {
    $names = 'Between Khalid Al Amri, Al Noor Real Estate, Riyadh; James Carter, Harbor Foods, London';
    $later = $names.'. James gives Khalid the villa.';
    $page = Page::draft(betweenBody($names), 'khalid', ['james'], Kind::Agreement);
    expect(AgreementMaker::soundsLikeAnOffice($page, 'en'))->toBeNull();

    $page->sign('khalid', $page->fingerprint(), 'Khalid Al Amri', 'p1', 1000, codeOk: true);
    $page->send($page->fingerprint(), 1001);
    $page->sendNewVersion(betweenSays($page->body(), $later), $page->standing(), 1002);
    expect($page->version())->toBe(2)->and(AgreementMaker::soundsLikeAnOffice($page, 'en'))->toBe($later);
});
