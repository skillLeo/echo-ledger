<?php

declare(strict_types=1);

use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\Problem;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Reading\FactModel;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/Support/check_world.php';

/*
| "Check": every question of a line that has only one answer is answered with one tap. The answers stand on the screen before it, a tap
| counts for those alone, and a question without an answer, or with two, is asked by itself. All people, firms and prices are invented.
*/

beforeEach(function () {
    madadOpen(base_path('routes/madad'));
    madadFlag([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_PAGE], true);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(FactModel::class, new ReadCallJobModel);
    app()->instance(PageWriter::class, new PretendPageWriter);
    app()->instance(SecondReader::class, new PretendSecondReader);
    Queue::fake();
    $this->travelTo('2027-01-05 10:00:00');
});

const WHOLE_WHO = Problem::Who->value;
const WHOLE_DAY = Problem::TwoDays->value;
const WHOLE_FITS = Problem::Fits->value;
const WHOLE_MORE = Problem::MoreSaid->value;

/** A promise of which the day, who does it and the words are asked, each with one answer. */
function wholeTask(array $with = []): array
{
    return checkTask('l1', ['who' => null, 'asks' => [WHOLE_WHO, WHOLE_DAY, WHOLE_FITS], 'options' => [['date' => '2026-12-31'], ['date' => '2027-01-07'], ['date' => '2027-01-14']],
        'suggests' => [WHOLE_WHO => 'them', WHOLE_DAY => '2027-01-07', WHOLE_FITS => true], ...$with]);
}

/** What the button of the opened page says it stands for. */
function wholeSeen(array $w): string
{
    return Str::match('/name="do" value="right">.*?name="is" value="([0-9a-f]+)"/s', (string) checkOpen($w)->assertOk()->getContent());
}

it('answers every question of a line that has one answer with one tap', function () {
    $w = checkWorld([wholeTask()]);
    $page = checkOpen($w)->assertOk();

    // Each part that is not sure stands there with its question and its answer, and it is one question to the owner.
    $page->assertSee('1 of 1')->assertSee('Is all of this right?')->assertSeeInOrder([Problem::Who->words()['en'], 'James Miller', Problem::TwoDays->words()['en'], 'Thursday 7 January 2027', Problem::Fits->words()['en'], 'Sends the photos']);
    checkPress($w, 'right', 'l1', ['is' => wholeSeen($w)])->assertStatus(303)->assertSessionHasNoErrors();

    $did = checkDid($w)['lines']['l1'];
    expect($did['who'])->toBe('them')->and($did['value'])->toBe(['date' => '2027-01-07'])->and($did['done'])->toBe([WHOLE_WHO, WHOLE_DAY, WHOLE_FITS])->and($did['together'])->toBe([WHOLE_WHO, WHOLE_DAY, WHOLE_FITS]);
    checkNext($w)->assertStatus(303);
    expect(checkMade($w)['points'])->toHaveCount(1)->and(checkMade($w)['points'][0]['value'])->toBe(['date' => '2027-01-07'])->and(json_encode(checkMade($w)))->not->toContain('ask ')->not->toContain('suggest')->not->toContain('together');
});

it('asks a question without an answer, or with two, by itself and first', function (array $line, string $alone, array $answer, array $together) {
    $w = checkWorld([$line]);
    checkOpen($w)->assertOk()->assertSee('1 of 2')->assertSee(Problem::from($alone)->words()['en'])->assertDontSee('Is all of this right?');
    // No tap for the whole line answers it, neither before nor after.
    checkPress($w, 'right', 'l1', ['is' => 'x'])->assertStatus(422);
    checkPress($w, ...$answer)->assertStatus(303)->assertSessionHasNoErrors();
    expect(checkOpen($w)->assertOk()->assertSee('2 of 2')->assertSee('Is all of this right?')->getContent())->not->toContain(Problem::from($alone)->words()['en']);
    checkPress($w, 'right', 'l1', ['is' => wholeSeen($w)])->assertStatus(303)->assertSessionHasNoErrors();
    expect(checkDid($w)['lines']['l1']['done'])->toEqualCanonicalizing([$alone, ...$together])->and(checkDid($w)['lines']['l1']['together'])->toBe($together);
})->with([
    'no answer' => [fn () => wholeTask(['asks' => [WHOLE_MORE, WHOLE_WHO, WHOLE_DAY, WHOLE_FITS]]), WHOLE_MORE, ['yes', 'l1', ['ask' => WHOLE_MORE]], [WHOLE_WHO, WHOLE_DAY, WHOLE_FITS]],
    'two days are possible' => [fn () => wholeTask(['suggests' => [WHOLE_WHO => 'them', WHOLE_FITS => true]]), WHOLE_DAY, ['pick', 'l1', ['ask' => WHOLE_DAY, 'n' => '2']], [WHOLE_WHO, WHOLE_FITS]],
    // The day is not among those that were offered: nothing is taken over that nobody offered.
    'a day that is not offered' => [fn () => wholeTask(['suggests' => [WHOLE_WHO => 'them', WHOLE_DAY => '2027-03-01', WHOLE_FITS => true]]), WHOLE_DAY, ['pick', 'l1', ['ask' => WHOLE_DAY, 'n' => '1']], [WHOLE_WHO, WHOLE_FITS]],
]);

it('lets nothing out as long as one part is open, and says nothing of it to the other person', function () {
    $w = checkWorld([wholeTask(['asks' => [WHOLE_MORE, WHOLE_WHO, WHOLE_FITS]]), checkLine('l2')]);
    checkPress($w, 'right', 'l1', ['is' => wholeSeen(checkWorld([wholeTask()]))])->assertStatus(422);
    checkNext($w)->assertStatus(303);

    expect(array_column(checkMade($w)['points'], 'id'))->toBe(['l2']);
});

it('counts a tap only for what stood on the screen', function (Closure $between) {
    $w = checkWorld([wholeTask()]);
    $seen = wholeSeen($w);
    $between($w);
    checkPress($w, 'right', 'l1', ['is' => $seen])->assertStatus(422);

    expect(checkDid($w)['lines']['l1']['together'] ?? null)->toBeNull()->and(checkDid($w)['lines']['l1']['done'] ?? [])->not->toContain(WHOLE_FITS);
})->with([
    'the draft was made again with other words' => [fn (array $w) => $w['draft']->update(['body' => ['lines' => [wholeTask(['text' => ['en' => 'Sends the bill']])]] + $w['draft']->body])],
    'with another day' => [fn (array $w) => $w['draft']->update(['body' => ['lines' => [wholeTask(['suggests' => [WHOLE_DAY => '2027-01-14'] + wholeTask()['suggests']])]] + $w['draft']->body])],
    'with somebody else' => [fn (array $w) => $w['draft']->update(['body' => ['lines' => [wholeTask(['suggests' => [WHOLE_WHO => 'me'] + wholeTask()['suggests']])]] + $w['draft']->body])],
    'with one more question' => [fn (array $w) => $w['draft']->update(['body' => ['lines' => [wholeTask(['asks' => [WHOLE_WHO, WHOLE_DAY, WHOLE_FITS, Problem::Agreed->value], 'suggests' => [...wholeTask()['suggests'], Problem::Agreed->value => true]])]] + $w['draft']->body])],
    'its owner chose another day in another window' => [fn (array $w) => checkPress($w, 'pick', 'l1', ['ask' => WHOLE_DAY, 'n' => '2'])->assertStatus(303)],
    'the person has another name' => [fn (array $w) => checkPress($w, 'person', '', ['name' => 'Helen Ward'])->assertStatus(303)],
    'its owner wrote other words' => [fn (array $w) => checkPress($w, 'edit', 'l1', ['why' => 'said', 'text' => ['en' => 'Sends ten photos'], 'who' => 'me'])->assertStatus(303)],
]);

it('takes no tap that does not say what it saw, and none twice', function () {
    $w = checkWorld([wholeTask()]);
    foreach ([[], ['is' => ''], ['is' => ['x']], ['is' => str_repeat('0', 12)]] as $with) {
        checkPress($w, 'right', 'l1', $with)->assertStatus(422);
    }
    expect(checkDid($w)['lines'] ?? [])->toBe([]);
    $seen = wholeSeen($w);
    checkPress($w, 'right', 'l1', ['is' => $seen])->assertStatus(303);
    $did = checkDid($w);
    checkPress($w, 'right', 'l1', ['is' => $seen])->assertStatus(422);
    checkPress($w, 'right', 'l9', ['is' => $seen])->assertStatus(422);
    expect(checkDid($w))->toBe($did);
});

it('keeps what the owner typed for a part, and asks for the others', function () {
    $w = checkWorld([wholeTask()]);
    checkPress($w, 'who', 'l1', ['ask' => WHOLE_WHO, 'who' => 'me'])->assertStatus(303);
    checkOpen($w)->assertOk()->assertSee('Is all of this right?')->assertDontSee(Problem::Who->words()['en']);
    checkPress($w, 'right', 'l1', ['is' => wholeSeen($w)])->assertStatus(303);

    expect(checkDid($w)['lines']['l1']['who'])->toBe('me')->and(checkDid($w)['lines']['l1']['together'])->toBe([WHOLE_DAY, WHOLE_FITS]);
});

it('leaves a line with one question, and a draft from before, as they were', function (array $line) {
    $w = checkWorld([$line]);
    checkOpen($w)->assertOk()->assertDontSee('Is all of this right?')->assertSee(Problem::Who->words()['en']);
    checkPress($w, 'right', 'l1', ['is' => 'x'])->assertStatus(422);
})->with(['one question' => [fn () => wholeTask(['asks' => [WHOLE_WHO]])], 'a draft from before' => [fn () => array_diff_key(wholeTask(), ['suggests' => 0])]]);

it('counts "it is right like this" only for the words that were read', function (string $ask) {
    $line = checkLine('l1', ['text' => ['en' => 'With hosting'], 'value' => [], 'group' => 'terms', 'asks' => [$ask]]);
    $w = checkWorld([$line]);
    $seen = Str::match('/name="do" value="yes">.*?name="is" value="([0-9a-f]+)"/s', (string) checkOpen($w)->assertOk()->getContent());
    $w['draft']->update(['body' => ['lines' => [['text' => ['en' => 'Without hosting']] + $line]] + $w['draft']->body]);
    checkPress($w, 'yes', 'l1', ['ask' => $ask, 'is' => $seen])->assertStatus(422);

    expect(checkDid($w)['lines'] ?? [])->toBe([]);
})->with([WHOLE_FITS, Problem::Agreed->value, Problem::OneSide->value, Problem::BothLanguages->value]);

it('says it in the language of its owner', function (string $language, string $title) {
    $w = checkWorld([wholeTask(['text' => ['en' => 'Sends the photos', $language => 'x']])], row: ['languages' => "en,{$language}"]);
    checkOpen($w, "?lang={$language}")->assertOk()->assertSee($title)->assertSee(Problem::Who->words()[$language]);
})->with([['ar', 'هل كل هذا صحيح؟'], ['ur', 'کیا یہ سب درست ہے؟']]);

it('puts the minute on the side of the page where the words make room for it', function (string $see, string $dir, string $side) {
    // The minute speaks the language of the owner and the paper that of the other person: the two can run in opposite directions.
    $both = ['en' => 'Website', 'ar' => 'الموقع'];
    $w = checkWorld([checkLine('l1', ['label' => $both])], row: ['languages' => 'en,ar']);
    checkOpen($w, "?see={$see}")->assertOk()->assertSee('<article class="paper" lang="'.$see.'" dir="'.$dir.'">', false)->assertSee(".paper[dir=\"{$dir}\"] .beside { {$side}: 0; }", false)
        ->assertDontSee('.beside { position: absolute; top: 9px; inset-inline-end', false);
})->with([['en', 'ltr', 'right'], ['ar', 'rtl', 'left']]);

it('shows the amount in the answer itself, for that is what its owner says yes to', function () {
    $price = ['label' => ['en' => 'Banner'], 'value' => ['money' => 90000, 'unit' => 'SAR'], 'asks' => [Problem::OneSide->value, Problem::Fits->value], 'suggests' => [Problem::OneSide->value => true, Problem::Fits->value => true]];
    checkOpen(checkWorld([checkLine('l1', $price)]))->assertOk()->assertSee('Is all of this right?')->assertSee('<mark dir="auto">Banner: 900 SAR</mark>', false);
});

it('keeps the place for words while it is asked what goes with an amount', function () {
    $w = checkWorld([checkLine('l1', ['label' => ['en' => 'First part'], 'text' => ['en' => ''], 'value' => [], 'asks' => [Problem::MoreSaid->value, Problem::Agreed->value], 'suggests' => [Problem::Agreed->value => true]])]);
    $form = ['why' => 'said', 'label' => ['en' => 'First part'], 'text' => ['en' => ''], 'money' => '2500', 'unit' => 'SAR'];
    checkPress($w, 'edit', 'l1', $form)->assertStatus(303)->assertSessionHasNoErrors();
    expect(checkDid($w)['lines']['l1']['value'])->toBe(['money' => 250000, 'unit' => 'SAR']);
    checkOpen($w, '?edit=l1')->assertOk()->assertSee('name="text[en]"', false);
    checkPress($w, 'edit', 'l1', ['text' => ['en' => 'Half now']] + $form)->assertStatus(303)->assertSessionHasNoErrors();

    expect(checkDid($w)['lines']['l1']['text'])->toBe(['en' => 'Half now']);
});

it('takes a saved form in which nothing was changed as no change', function () {
    $w = checkWorld([checkLine('l1', ['label' => ['en' => 'Visit'], 'text' => ['en' => ''], 'value' => [], 'asks' => [WHOLE_DAY], 'options' => [['date' => '2027-01-08'], ['date' => '2027-01-15']]])]);
    checkPress($w, 'pick', 'l1', ['ask' => WHOLE_DAY, 'n' => '0'])->assertStatus(303);
    $did = checkDid($w)['lines'];
    checkPress($w, 'edit', 'l1', ['label' => ['en' => 'Visit'], 'text' => ['en' => ''], 'money' => '', 'unit' => 'SAR', 'date' => '2027-01-08', 'time' => ''])->assertStatus(303)->assertSessionHasNoErrors();

    expect(checkDid($w)['lines'])->toBe($did);
});

it('takes no picked day for words that were not on the screen', function () {
    $w = checkWorld([wholeTask(['asks' => [WHOLE_DAY], 'suggests' => []])]);
    preg_match('/name="do" value="pick">.*?<\/form>/s', (string) checkOpen($w)->assertOk()->getContent(), $form);
    preg_match_all('/name="(\w+)" value="([^"]*)"/', $form[0], $fields);
    $typed = array_diff_key(array_combine($fields[1], $fields[2]), ['do' => 0, 'id' => 0]);
    $w['draft']->update(['body' => ['lines' => [wholeTask(['asks' => [WHOLE_DAY], 'suggests' => [], 'text' => ['en' => 'Sends the bill']])]] + $w['draft']->body]);
    checkPress($w, 'pick', 'l1', $typed)->assertStatus(422);
    expect(checkDid($w)['lines'] ?? [])->toBe([]);
    $w['draft']->update(['body' => ['lines' => [wholeTask(['asks' => [WHOLE_DAY], 'suggests' => []])]] + $w['draft']->body]);

    checkPress($w, 'pick', 'l1', $typed)->assertStatus(303)->assertSessionHasNoErrors();
});

it('counts no yes to a part when the price it is a part of is another one now', function () {
    $half = ['label' => ['en' => 'First part'], 'value' => ['percent' => 50, 'of' => 'l1'], 'asks' => [Problem::OneSide->value, Problem::Fits->value], 'suggests' => [Problem::OneSide->value => true, Problem::Fits->value => true]];
    $w = checkWorld([checkLine('l1'), checkLine('l2', $half)]);
    $seen = wholeSeen($w);
    checkPress($w, 'edit', 'l1', ['why' => 'said', 'money' => '9,000', 'unit' => 'SAR'])->assertStatus(303)->assertSessionHasNoErrors();
    checkPress($w, 'right', 'l2', ['is' => $seen])->assertStatus(422);
    checkPress($w, 'right', 'l2', ['is' => wholeSeen($w)])->assertStatus(303);
});
