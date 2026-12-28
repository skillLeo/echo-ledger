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
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/Support/check_world.php';

/*
| What is in doubt, from the finished call to the page (AG-03b): it stands on the owner's draft with a question, one tap answers it, and
| before that tap nothing of it is on the page of the other person. The models are stand-ins. All people and prices are invented.
*/

beforeEach(function () {
    madadOpen(base_path('routes/madad'));
    madadFlag([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_PAGE], true);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(FactModel::class, new ReadCallJobModel);
    app()->instance(PageWriter::class, $this->writer = new PretendPageWriter);
    app()->instance(SecondReader::class, $this->second = new PretendSecondReader);
    Queue::fake();
    $this->travelTo('2027-01-05 10:00:00');
});

const DOUBT_LOGO = [['Me', 'The logo is seven hundred riyals.'], ['Client', 'Yes, agreed.']];

/** A finished call with its draft, and "Check" open for it. */
function doubtWorld(array $said, array $languages = ['en']): array
{
    $w = draftCall($said, ['caller_name' => 'James Miller', 'caller_source' => 'phone']);
    $w['at'] = '/madad/calls/'.$w['session']->id.'/page';
    draftWanted($w, $languages);
    draftRun();
    $w['draft'] = draftRow($w);

    return $w;
}

/** Answers every question of the line but the last kind, which is given back when it is there. */
function answerAllBut(array $w, array $line, string $but): void
{
    foreach (array_diff($line['asks'], [$but]) as $ask) {
        checkPress($w, $line['options'] === [] ? 'yes' : 'pick', $line['id'], ['ask' => $ask, 'n' => '0'])->assertStatus(303)->assertSessionHasNoErrors();
    }
}

it('puts what only the second reader found on the page after the owner wrote the amount, and not before', function () {
    $this->second->missing = [['line' => 'L5', 'quote' => 'The logo is seven hundred riyals', 'kind' => 'price', 'agreed' => true, 'words' => ['label' => 'Logo', 'text' => '']]];
    $w = doubtWorld([...DRAFT_CALL, ...DOUBT_LOGO]);
    $lines = draftSeen($w)['page']['lines'];
    $logo = array_find($lines, static fn (array $line): bool => $line['label'] === ['en' => 'Logo']);

    expect($lines)->toHaveCount(3)->and($logo['asks'])->toBe([Problem::MoreSaid->value, Problem::Agreed->value])->and($logo['value'])->toBe([])->and($logo['proof'][0])->toBe(['L5', 'The logo is seven hundred riyals']);
    foreach ($lines as $line) {
        answerAllBut($w, $line, Problem::Agreed->value);
    }
    checkOpen($w)->assertOk()->assertSee(Problem::Agreed->words()['en'], false);
    checkNext($w);
    expect(array_column(checkMade($w)['points'], 'id'))->not->toContain($logo['id'])->toHaveCount(2);

    checkPress($w, 'edit', $logo['id'], ['why' => 'said', 'label' => ['en' => 'Logo'], 'money' => '700', 'unit' => 'SAR'])->assertStatus(303)->assertSessionHasNoErrors();
    checkPress($w, 'yes', $logo['id'], ['ask' => Problem::Agreed->value])->assertStatus(303)->assertSessionHasNoErrors();
    checkNext($w)->assertStatus(303);
    expect(array_column(array_column(checkMade($w)['points'], 'value', 'id'), 'money'))->toContain(70000);
    $made = json_encode(checkMade($w), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    // The other person gets the line, and nothing of our question or of how it was found.
    expect(array_column(checkMade($w)['points'], 'id'))->toContain($logo['id'])->and($made)->not->toContain('ask ')->not->toContain('L5')->not->toContain('seven hundred')->not->toContain('second');
});

it('lets the owner answer in words what has no amount', function (string $said, string $label, string $text) {
    $this->second->missing = [['line' => 'L5', 'quote' => $said, 'kind' => 'payment', 'agreed' => true, 'words' => ['label' => $label, 'text' => '']]];
    $w = doubtWorld([...DRAFT_CALL, ['Me', "{$said}."], ['Client', 'Yes, agreed.']]);
    $line = array_find(draftSeen($w)['page']['lines'], static fn (array $line): bool => $line['label'] === ['en' => $label]);
    checkPress($w, 'edit', $line['id'], ['why' => 'said', 'label' => ['en' => $label], 'text' => ['en' => $text], 'money' => '', 'unit' => 'SAR'])->assertStatus(303)->assertSessionHasNoErrors();

    expect(checkDid($w)['lines'][$line['id']]['text'])->toBe(['en' => $text]);
})->with([
    'a half' => ['You pay half now', 'First part', 'Half now'], 'a part and an amount' => ['You pay 30 percent now and 500 riyals later', 'First part', '30 percent now'], 'parts' => ['You pay it in 3 parts', 'Payment', 'In 3 parts'],
]);

it('lets the owner write nothing but the amount when the price was said without its money', function (string $said) {
    $this->second->missing = [['line' => 'L5', 'quote' => $said, 'kind' => 'price', 'agreed' => true, 'words' => ['label' => 'Logo', 'text' => '']]];
    $w = doubtWorld([...DRAFT_CALL, ['Me', "{$said}."], ['Client', 'Yes, agreed.']]);
    $line = array_find(draftSeen($w)['page']['lines'], static fn (array $line): bool => $line['label'] === ['en' => 'Logo']);
    checkPress($w, 'edit', $line['id'], ['why' => 'said', 'label' => ['en' => 'Logo'], 'money' => '700', 'unit' => 'SAR'])->assertStatus(303)->assertSessionHasNoErrors();

    expect(checkDid($w)['lines'][$line['id']]['value'])->toBe(['money' => 70000, 'unit' => 'SAR']);
})->with(['a number' => 'The logo is 700', 'in words' => 'The logo is seven hundred', 'to pay now' => 'You pay 700 now', 'a small one' => 'The logo is 15', 'for several' => 'The logo is 700 for 3 sizes',
    'a small one to pay now' => 'You pay 15 now', 'a small one, and more words' => 'The logo is 15 with the colours']);

it('keeps the place for words on every price without an amount, whatever was said', function (string $said, string $text) {
    $this->second->missing = [['line' => 'L5', 'quote' => $said, 'kind' => 'payment', 'agreed' => true, 'words' => ['label' => 'Payment', 'text' => '']]];
    $w = doubtWorld([...DRAFT_CALL, ['Me', "{$said}."], ['Client', 'Yes, agreed.']]);
    $line = array_find(draftSeen($w)['page']['lines'], static fn (array $line): bool => $line['label'] === ['en' => 'Payment']);
    checkOpen($w, '?edit='.$line['id'])->assertOk()->assertSee('name="text[en]"', false)->assertSee('name="money"', false);
    // Neither words nor an amount: the line would say nothing.
    checkPress($w, 'edit', $line['id'], ['why' => 'said', 'label' => ['en' => 'Payment'], 'text' => ['en' => ' '], 'money' => '', 'unit' => 'SAR'])->assertStatus(422);
    checkPress($w, 'edit', $line['id'], ['why' => 'said', 'label' => ['en' => 'Payment'], 'text' => ['en' => $text], 'money' => '', 'unit' => 'SAR'])->assertStatus(303)->assertSessionHasNoErrors();

    expect(checkDid($w)['lines'][$line['id']]['text'])->toBe(['en' => $text]);
})->with(['many parts' => ['You pay it in 24 parts', 'In 24 parts'], 'only an amount' => ['You pay 700 now', 'Now, all of it'], 'a small amount' => ['You pay 15 now', 'Now, all of it']]);

it('sends the amount alone when the words stayed empty, in both languages and without a question to anybody', function () {
    $this->second->missing = [['line' => 'L5', 'quote' => 'The logo is 700', 'kind' => 'price', 'agreed' => true, 'words' => ['label' => 'Logo', 'text' => '']]];
    $w = doubtWorld([...DRAFT_CALL, ['Me', 'The logo is 700.'], ['Client', 'Yes, agreed.']], ['en', 'ar']);
    $logo = array_find(draftSeen($w)['page']['lines'], static fn (array $line): bool => $line['label'] === ['en' => 'Logo']);
    checkPress($w, 'edit', $logo['id'], ['why' => 'said', 'label' => ['en' => 'Logo', 'ar' => 'الشعار'], 'text' => ['en' => '', 'ar' => ''], 'money' => '700', 'unit' => 'SAR'])->assertStatus(303)->assertSessionHasNoErrors();
    foreach ($logo['asks'] as $ask) {
        in_array($ask, checkDid($w)['lines'][$logo['id']]['done'] ?? [], true) ? null : checkPress($w, 'yes', $logo['id'], ['ask' => $ask])->assertStatus(303);
    }
    checkNext($w)->assertStatus(303);
    $made = array_find(checkMade($w)['points'], static fn (array $one): bool => $one['id'] === $logo['id']);

    expect($made['value'])->toBe(['money' => 70000, 'unit' => 'SAR'])->and($made['text'] ?? [])->toBe([])->and(checkDid($w)['lines'][$logo['id']]['written'] ?? [])->toBe([]);
});

it('takes a price out that keeps neither a day nor words', function () {
    $this->second->missing = [['line' => 'L5', 'quote' => 'The visit is on Friday', 'kind' => 'date', 'agreed' => true, 'words' => ['label' => 'Visit', 'text' => '']]];
    $w = doubtWorld([...DRAFT_CALL, ['Me', 'The visit is on Friday.'], ['Client', 'Yes, agreed.']]);
    $line = array_find(draftSeen($w)['page']['lines'], static fn (array $line): bool => $line['label'] === ['en' => 'Visit']);
    checkPress($w, 'no_day', $line['id'], ['ask' => Problem::TwoDays->value])->assertStatus(303)->assertSessionHasNoErrors();

    expect(checkDid($w)['lines'][$line['id']]['out'] ?? false)->toBeTrue();
});

it('lets the owner write another amount on a price that has only its name', function () {
    $w = doubtWorld(DRAFT_CALL);
    [$price] = draftSeen($w)['page']['lines'];
    checkPress($w, 'edit', $price['id'], ['why' => 'said', 'label' => $price['label'], 'money' => '4,000', 'unit' => 'SAR'])->assertStatus(303)->assertSessionHasNoErrors();

    expect(checkDid($w)['lines'][$price['id']]['value'])->toBe(['money' => 400000, 'unit' => 'SAR']);
});

it('asks about a line that the second reader is not sure of, and one tap brings it back', function () {
    $this->second->different = ['photos'];
    $w = doubtWorld(DRAFT_CALL);
    [$price, $photos] = draftSeen($w)['page']['lines'];
    expect($photos['asks'])->toContain(Problem::Agreed->value);
    answerAllBut($w, $price, '');
    answerAllBut($w, $photos, Problem::Agreed->value);
    checkNext($w);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe([$price['id']]);

    checkPress($w, 'yes', $photos['id'], ['ask' => Problem::Agreed->value])->assertStatus(303);
    checkNext($w)->assertStatus(303);
    expect(array_column(checkMade($w)['points'], 'id'))->toBe([$price['id'], $photos['id']]);
});

/** The one open question as it stands on "Check". */
function doubtQuestion(TestResponse $page): string
{
    return Str::between((string) $page->getContent(), 'data-question', '</section>');
}

it('shows both languages in no other question, and writes them as words and never as a part of the page', function () {
    $task = checkTask('l0000000000000001', ['label' => ['en' => 'Doors <i>', 'ar' => 'الأبواب'], 'text' => ['en' => 'Paint two doors', 'ar' => 'دهان باب واحد']]);
    $asked = static fn (Problem $ask): string => doubtQuestion(checkOpen(checkWorld([[...$task, 'asks' => [$ask->value]]], row: ['languages' => 'en,ar']))->assertOk());

    expect($asked(Problem::BothLanguages))->toContain('Doors &lt;i&gt;')->toContain('Paint two doors')->toContain('دهان باب واحد')->not->toContain('<i>')
        ->and($asked(Problem::Agreed))->not->toContain('Paint two doors')->not->toContain('دهان باب واحد');
});

it('holds a line in two languages until its owner says that both are the same', function () {
    $this->second->apart = ['photos'];
    $w = doubtWorld([DRAFT_CALL[0], DRAFT_CALL[1], ['Me', 'I will send the photos.'], DRAFT_CALL[3]], ['en', 'ar']);
    $photos = array_find(draftSeen($w)['page']['lines'], static fn (array $line): bool => $line['group'] === 'tasks');
    $ask = Problem::BothLanguages->value;

    expect(array_keys($photos['label']))->toBe(['en', 'ar'])->and($photos['asks'])->toBe([$ask]);
    answerAllBut($w, array_find(draftSeen($w)['page']['lines'], static fn (array $line): bool => $line['group'] === 'price_dates'), $ask);
    // The page shows one language at a time, and one tap lets both out: so both stand in the question, whatever language is looked at.
    foreach (['', '?see=en', '?see=ar'] as $see) {
        $asked = doubtQuestion(checkOpen($w, $see)->assertOk());
        expect($asked)->toContain(Problem::BothLanguages->words()['en']);
        foreach (['label', 'text'] as $field) {
            foreach (array_filter($photos[$field]) as $language => $words) {
                expect($asked)->toMatch('/<p[^>]* lang="'.$language.'" dir="'.($language === 'en' ? 'ltr' : 'rtl').'"[^>]*>(?:(?!<\/p>).)*'.preg_quote($words, '/').'/su');
            }
        }
    }
    checkNext($w);
    expect(array_column(checkMade($w)['points'] ?? [], 'id'))->not->toContain($photos['id']);

    checkPress($w, 'yes', $photos['id'], ['ask' => $ask])->assertStatus(303)->assertSessionHasNoErrors();
    checkNext($w)->assertStatus(303);
    expect(array_column(checkMade($w)['points'], 'id'))->toContain($photos['id'])->and(json_encode(checkMade($w)))->not->toContain('ask ');
});

it('looks once at a call of which nothing was read, and pays nothing for small talk', function (array $said, int $asked) {
    $w = doubtWorld($said);

    expect(draftSeen($w))->toMatchArray(['state' => 'ready'])->and($this->writer->asked)->toBe(0)->and($this->second->asked)->toBe($asked)->and(draftSeen($w)['page']['lines'])->toBe([]);
})->with([
    'a price' => [DOUBT_LOGO, 1],
    'a day' => [[['Me', 'We meet on Thursday.'], ['Client', 'Yes, agreed.']], 1],
    'small talk' => [[['Me', 'How is the family?'], ['Client', 'All fine, thank you.']], 0],
]);

it('marks a summary to confirm when only the second reader found a price', function () {
    $this->second->missing = [['line' => 'L1', 'quote' => 'The logo is seven hundred riyals', 'kind' => 'price', 'agreed' => true, 'words' => ['label' => 'Logo', 'text' => '']]];
    $w = doubtWorld(DOUBT_LOGO);

    expect(draftSeen($w)['page']['now'][0])->toBe('confirm');
});
