<?php

declare(strict_types=1);

use App\Models\ClientAgreement;
use App\Models\User;
use App\Services\Madad\AgreementOnPage;
use App\Services\Madad\ProjectFacts;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

require_once __DIR__.'/Support/fact_world.php';

/*
| What two people agreed stays word for word what they said yes to: the text of a version never changes, the yes carries
| the fingerprint of the text it was said to, and the client's page gets that text and one answer, nothing else.
*/

/** A version that went to the client. */
function agreementSent(array $w, array $attributes = []): ClientAgreement
{
    return factsAgreement($w, ['status' => 'sent', 'sent_at' => now(), ...$attributes]);
}

/** What the page behind the client's link gets, with the ids of the link's own row. */
function agreementPage(array $w, ClientAgreement $first): ?AgreementOnPage
{
    return ProjectFacts::onPage($first->id, $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
}

/** Straight into the table, past the class: true when the database refused it. */
function agreementRefused(string $id, array $columns): bool
{
    try {
        DB::transaction(fn () => DB::table('client_agreements')->where('id', $id)->update($columns));

        return false;
    } catch (QueryException) {
        return true;
    }
}

it('freezes the exact text of a version in all its languages, under a fingerprint nobody can guess', function () {
    $w = factsWorld();
    $agreement = factsAgreement($w, ['points' => [['topic' => 'T1', 'value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR']], ['topic' => 'T2']]])->fresh();

    expect($agreement->text_hash)->toBe(hash('sha256', $agreement->text))
        ->and($agreement->yes_hash)->toBe($agreement->text_hash)
        ->and($agreement->languages)->toBe('en,ar')
        ->and($agreement->shown())->toBe(factsShown())
        ->and($agreement->points()[0]['value']['value'])->toBe(5000)
        ->and($agreement->fits())->toBeTrue()
        // The same words again: another fingerprint, so a stolen table does not tell which price fits it.
        ->and(factsAgreement($w, ['points' => $agreement->points()])->text_hash)->not->toBe($agreement->text_hash)
        // A draft nobody said yes to carries none.
        ->and(factsAgreement($w, ['status' => 'draft', 'agreed_at' => null])->yes_hash)->toBeNull();
});

it('refuses a version that does not say the same in each of its languages', function () {
    $w = factsWorld();
    $shown = factsShown();
    $broken = [
        'no language' => [],
        'four languages' => [...$shown, 'ur' => $shown['en'], 'hi' => $shown['en']],
        'a language that is none' => ['english' => $shown['en']],
        'a list' => [$shown['en']],
        'one point less in Arabic' => [...$shown, 'ar' => [...$shown['ar'], 'points' => array_slice($shown['ar']['points'], 0, 1)]],
        'no point' => ['en' => [...$shown['en'], 'points' => []]],
        'a point without its value' => ['en' => [...$shown['en'], 'points' => [['Website', ' ']]]],
        'a point with a third word' => ['en' => [...$shown['en'], 'points' => [['Website', '5,000 SAR', 'not shown']]]],
        'a point that is one text' => ['en' => [...$shown['en'], 'points' => ['Website 5,000 SAR']]],
        'nobody it is from' => ['en' => [...$shown['en'], 'from' => '']],
        'no time of the call' => ['en' => ['from' => 'Khalid', 'points' => $shown['en']['points']]],
    ];
    foreach ($broken as $what => $text) {
        expect(fn () => factsAgreement($w, ['shown' => $text]))->toThrow(LogicException::class, null, $what);
    }
    // The text of version 1 under the number 2.
    expect(fn () => factsAgreement($w, ['text' => ClientAgreement::exactText(1, $shown), 'version' => 2]))->toThrow(LogicException::class)
        ->and(fn () => ClientAgreement::query()->create(['client_id' => $w['client']->id]))->toThrow(LogicException::class)
        ->and(DB::table('client_agreements')->count())->toBe(0);
});

it('never changes a version: another text, number or order of versions is refused, and a yes is not taken back or moved', function () {
    $w = factsWorld();
    $v1 = agreementSent($w, ['lines' => ['yes' => ['quote' => 'yes that works']], 'client_answer' => 'yes', 'client_answered_at' => now()]);
    $other = ClientAgreement::exactText(1, factsShown('6,000'));
    $before = DB::table('client_agreements')->get()->toArray();

    foreach (['text' => $other, 'version' => 2, 'root_id' => factsAgreement($w, ['status' => 'draft'])->id, 'lines' => ['yes' => ['quote' => 'no']], 'agreed_at' => null, 'yes_hash' => null,
        'text_hash' => str_repeat('0', 64), 'languages' => 'en', 'client_answer' => 'different', 'client_answered_at' => now()->addDay()] as $column => $value) {
        expect(fn () => $v1->fresh()->forceFill([$column => $value])->save())->toThrow(LogicException::class, null, $column);
    }
    // A text nobody said yes to yet stays what it is as well.
    $draft = factsAgreement($w, ['status' => 'draft', 'agreed_at' => null]);
    $fingerprint = $draft->text_hash;
    expect(fn () => $draft->fresh()->update(['text' => $other]))->toThrow(LogicException::class)
        ->and(DB::table('client_agreements')->where('id', $v1->id)->get()->toArray())->toEqual($before)
        // What does happen to a version: it is read back, agreed, sent, answered, taken back.
        ->and($draft->fresh()->update(['status' => 'agreed', 'agreed_at' => now(), 'lines' => ['yes' => ['quote' => 'yes']]]))->toBeTrue()
        ->and($draft->fresh()->yes_hash)->toBe($fingerprint)
        ->and($draft->fresh()->update(['status' => 'withdrawn', 'withdrawn_at' => now()]))->toBeTrue();
});

it('says of a version only what happened to it', function () {
    $w = factsWorld();
    $nothing = ['agreed_at' => null, 'sent_at' => null, 'withdrawn_at' => null, 'client_answer' => null];
    $needs = ['agreed' => ['agreed_at' => now()], 'sent' => ['sent_at' => now()], 'confirmed' => ['client_answer' => 'yes'], 'different' => ['client_answer' => 'different'], 'withdrawn' => ['withdrawn_at' => now()]];

    expect(array_keys($needs))->toBe(array_values(array_diff(ClientAgreement::STATUSES, ['draft', 'read_back'])))
        ->and(factsAgreement($w, ['status' => 'draft', ...$nothing])->status)->toBe('draft')
        ->and(factsAgreement($w, ['status' => 'read_back', ...$nothing])->status)->toBe('read_back');
    foreach ($needs as $status => $happened) {
        // Everything else happened, but not that; then only that.
        $rest = array_replace(array_merge(...array_values($needs)), array_fill_keys(array_keys($happened), null));
        expect(fn () => factsAgreement($w, ['status' => $status, ...$rest]))->toThrow(LogicException::class, null, $status)
            ->and(factsAgreement($w, ['status' => $status, ...$nothing, ...$happened])->status)->toBe($status);
    }
    expect(fn () => factsAgreement($w, ['status' => 'confirmed', ...$nothing, 'client_answer' => 'different']))->toThrow(LogicException::class)
        ->and(fn () => factsAgreement($w)->fresh()->update(['status' => 'sent']))->toThrow(LogicException::class);
});

it('refuses another text under a yes in the database too, and a yes without its text', function () {
    $w = factsWorld();
    $agreed = factsAgreement($w)->fresh();
    $draft = factsAgreement($w, ['status' => 'draft', 'agreed_at' => null])->fresh();
    $confirmed = agreementSent($w, ['agreed_at' => null])->fresh();
    $confirmed->update(['client_answer' => 'yes', 'status' => 'confirmed']);
    $other = ClientAgreement::exactText(1, factsShown('6,000'));
    $text = ['text' => Crypt::encryptString($other), 'text_hash' => hash('sha256', $other)];

    foreach ([$agreed, $confirmed] as $version) {
        expect(agreementRefused($version->id, $text))->toBeTrue()
            ->and(agreementRefused($version->id, ['yes_hash' => null]))->toBeTrue()
            ->and(agreementRefused($version->id, ['yes_hash' => $text['text_hash']]))->toBeTrue()
            ->and($version->fresh()->shown())->toBe(factsShown());
    }
    // The yes itself: it cannot go and leave its fingerprint behind.
    expect(agreementRefused($agreed->id, ['agreed_at' => null]))->toBeTrue()
        ->and(agreementRefused($confirmed->id, ['client_answer' => 'different']))->toBeTrue()
        ->and(agreementRefused($confirmed->id, ['client_answer' => null]))->toBeTrue();
    // A yes that does not say to which text, in the call or on the page.
    expect(agreementRefused($draft->id, ['agreed_at' => now()]))->toBeTrue()
        ->and(agreementRefused($draft->id, ['client_answer' => 'yes']))->toBeTrue()
        ->and(agreementRefused($draft->id, ['client_answer' => 'different']))->toBeFalse()
        ->and(agreementRefused($draft->id, ['agreed_at' => now(), 'yes_hash' => $draft->text_hash]))->toBeFalse()
        ->and(agreementRefused($agreed->id, ['status' => 'withdrawn', 'withdrawn_at' => now()]))->toBeFalse();
});

it('gives out no version whose text was exchanged past the class, and reports it', function () {
    Exceptions::fake();
    $w = factsWorld();
    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $agreement = agreementSent($w);
    $theirs = factsAgreement(factsWorld(), ['shown' => factsShown('9,000')]);
    expect($door->agreements())->toHaveCount(1)->and(agreementPage($w, $agreement))->not->toBeNull();

    // The database cannot read the sealed text, so it takes another one: a new text, a sealed text of somebody else, rubbish.
    foreach ([Crypt::encryptString(ClientAgreement::exactText(1, factsShown('6,000'))), DB::table('client_agreements')->where('id', $theirs->id)->value('text'), 'x'] as $text) {
        expect(agreementRefused($agreement->id, ['text' => $text]))->toBeFalse()
            ->and($door->agreements())->toBe([])
            ->and(agreementPage($w, $agreement))->toBeNull();
    }
    Exceptions::assertReported(fn (LogicException $e): bool => $e->getMessage() === "The text of agreement {$agreement->id} is not the one it was made with.");
});

it('keeps version 1 with its own yes after version 2, and shows the client the newest one that was sent', function () {
    $w = factsWorld();
    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $v1 = agreementSent($w);
    expect(agreementPage($w, $v1)->answer($v1->text_hash, 'yes'))->toBeTrue();
    $yes = DB::table('client_agreements')->where('id', $v1->id)->first();

    $v2 = factsAgreement($w, ['root_id' => $v1->id, 'previous_id' => $v1->id, 'version' => 2, 'shown' => factsShown('4,500')]);
    // Agreed in a call and not sent yet: the page still shows version 1.
    expect(agreementPage($w, $v1)->version)->toBe(1);
    $v2->update(['status' => 'sent', 'sent_at' => now()]);
    $page = agreementPage($w, $v1);

    expect($page->version)->toBe(2)
        ->and($page->shown)->toBe(factsShown('4,500'))
        ->and($page->answer)->toBeNull()
        ->and(DB::table('client_agreements')->where('id', $v1->id)->first())->toEqual($yes)
        ->and(array_column($door->agreements(), 'client_answer', 'version'))->toEqual([2 => null, 1 => 'yes'])
        ->and($door->agreements()[1]['shown'])->toBe(factsShown());

    // Taken back: nothing is shown, also not the version before it.
    $v2->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
    expect(agreementPage($w, $v1))->toBeNull()->and($page->answer($v2->text_hash, 'yes'))->toBeFalse();
});

it('gives the page one version and nothing else of the file, and nothing for ids that do not belong together', function () {
    $w = factsWorld();
    $other = factsWorld($w['user']);
    $stranger = factsWorld();
    foreach ([$w, $other, $stranger] as $i => $file) {
        factsFill($file, "F{$i}");
    }
    $sent = agreementSent($w, ['points' => [['topic' => 'TOPIC-ID', 'fact' => 'FACT-ID', 'value' => ['kind' => 'amount', 'value' => 5000]], []], 'lines' => ['yes' => ['quote' => 'MARKLINE']], 'client_note' => 'MARKNOTE']);
    $page = agreementPage($w, $sent);

    expect(json_decode((string) json_encode($page), true))->toBe(['id' => $sent->id, 'version' => 1, 'shown' => factsShown(), 'fingerprint' => $sent->text_hash, 'answer' => null]);

    [$client, $workspace, $person] = [$w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id];
    foreach ([[(string) Str::ulid(), $client, $workspace, $person], [$sent->id, $other['client']->id, $workspace, $person], [$sent->id, $client, (int) $stranger['client']->workspace_id, $person],
        [$sent->id, $client, $workspace, (int) $stranger['user']->id], ['', $client, $workspace, $person]] as $ids) {
        expect(ProjectFacts::onPage(...$ids))->toBeNull();
    }
    // Agreed in a call but never sent, and a draft: the client's page has nothing to show.
    expect(agreementPage($w, factsAgreement($w)))->toBeNull()
        ->and(agreementPage($w, factsAgreement($w, ['status' => 'draft', 'agreed_at' => null])))->toBeNull();
});

it('takes one answer, only to the text that stood on the page, whoever is signed in', function () {
    $w = factsWorld();
    $v1 = agreementSent($w);
    $page = agreementPage($w, $v1);
    $row = fn (): object => DB::table('client_agreements')->where('id', $v1->id)->first(['status', 'client_answer', 'client_answered_at']);

    foreach (['', 'x', str_repeat('0', 64), strtoupper($v1->text_hash)] as $fingerprint) {
        expect($page->answer($fingerprint, 'yes'))->toBeFalse();
    }
    expect(fn () => $page->answer($v1->text_hash, 'maybe'))->toThrow(LogicException::class)
        ->and(fn () => $page->answer($v1->text_hash, 'different', str_repeat('ا', 501)))->toThrow(LogicException::class)
        ->and((array) $row())->toBe(['status' => 'sent', 'client_answer' => null, 'client_answered_at' => null]);

    // A client who has an own account and is signed in to it.
    $this->actingAs(User::factory()->create(), 'web');
    expect($page->answer($v1->text_hash, 'different', str_repeat('ا', 500)))->toBeTrue()
        ->and($v1->refresh()->client_note)->toBe(str_repeat('ا', 500))
        ->and($row()->status)->toBe('different');

    // The same version, later: yes. What they wrote before stays with it, and the yes carries the fingerprint.
    expect(agreementPage($w, $v1)->answer($v1->text_hash, 'yes', 'words with a yes are not kept'))->toBeTrue()
        ->and([$v1->refresh()->status, $v1->client_answer, $v1->client_note, $v1->yes_hash])->toBe(['confirmed', 'yes', str_repeat('ا', 500), $v1->text_hash])
        ->and(agreementPage($w, $v1)->answer)->toBe('yes');

    // The first yes stays with its time: pressed again it changes nothing, and who has the link later cannot take it away.
    $at = $v1->client_answered_at;
    $this->travel(3)->days();
    expect(agreementPage($w, $v1)->answer($v1->text_hash, 'yes'))->toBeTrue()
        ->and($v1->refresh()->client_answered_at->equalTo($at))->toBeTrue()
        ->and(agreementPage($w, $v1)->answer($v1->text_hash, 'different', 'the app is missing'))->toBeTrue()
        ->and([$v1->refresh()->status, $v1->client_answer, $v1->client_note])->toBe(['different', 'yes', 'the app is missing'])
        ->and($v1->client_answered_at->equalTo($at))->toBeTrue()
        ->and(agreementPage($w, $v1)->answer)->toBe('different');
});

it('keeps the text, its fingerprint and the yes when everything is sealed again with a new key', function () {
    $keys = function (string $key, array $previous = []): void {
        config(['app.key' => $key, 'app.previous_keys' => $previous]);
        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    };
    [$old, $new] = array_map(fn (): string => 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc')), range(1, 2));
    $keys($old);
    $w = factsWorld();
    $agreement = agreementSent($w)->fresh();

    $keys($new, [$old]);
    $this->artisan('echoledger:reseal-secrets', ['--apply' => true])->expectsOutputToContain('client_agreements.text: 0 current key, 1 old key (1 sealed again), 0 unreadable')->assertExitCode(0);
    $keys($new);

    expect(agreementPage($w, $agreement)?->shown)->toBe(factsShown())
        ->and($agreement->fresh()->yes_hash)->toBe($agreement->text_hash)
        ->and(DB::table('client_agreements')->value('text'))->not->toBe($agreement->getRawOriginal('text'))
        ->and(agreementRefused($agreement->id, ['text_hash' => str_repeat('0', 64)]))->toBeTrue();
});
