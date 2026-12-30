<?php

declare(strict_types=1);

use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Pages\LiveAssist\AssistPreps;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\RelationManagers\ContactsRelationManager;
use App\Filament\Resources\Clients\RelationManagers\KeytermsRelationManager;
use App\Filament\Support\HintLine;
use App\Models\AssistPrep;
use App\Models\Client;
use App\Models\ClientContact;
use App\Services\Assist\PrepKeyTerms;
use App\Services\TranscriptEditor;
use App\Stt\KeytermPolicy;
use App\Stt\SttManager;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\App;
use Livewire\Livewire;
use Tests\Feature\Admin\Support\AdminTestHelpers;

require_once __DIR__.'/../Assist/Support/assist_helpers.php';

uses(AdminTestHelpers::class);

/*
| No number goes to a speech engine (KeytermPolicy::forEngines). Where a name is typed, a quiet line says what is listened
| for; the name is saved as it was typed. The desktop (hintWords.test.ts) and the phone (HintWordsTest.kt) have the same rows
| ("Khalid Three", without a line on all three, stands in the test behind them here).
*/

const HINT_NOTHING = 'Numbers are never suggested to the engine. This is saved, but not used for listening.';

function hintFor(string $name): string
{
    return "We listen for “{$name}”. Numbers are never suggested to the engine.";
}

beforeEach(function (): void {
    checkNumbers();
    Filament::setCurrentPanel('app');
});

it('says what is listened for, and it is what the engines get', function (string $typed, ?string $heard): void {
    $sent = KeytermPolicy::forEngines([$typed]);

    expect(HintLine::for($typed))->toBe($heard === null ? null : ($heard === '' ? HINT_NOTHING : hintFor($heard)))
        ->and($sent)->toBe($heard === null ? [$typed] : ($heard === '' ? [] : [$heard]));
})->with([
    ['Studio 54', 'Studio'], ['Omar 0500000000', 'Omar'], ['Khalid (2)', 'Khalid'], ['Al Noor ٥', 'Al Noor'],
    ['10Pearls', ''], ['5,000', ''], ['٥٠٠٠', ''], ['Farah Khan', null],
]);

it('says nothing about a day, a month, a price or a small number word, though no engine gets it', function (string $typed, array $sent): void {
    expect(HintLine::for($typed))->toBeNull()->and(HintLine::forMany([$typed, 'Farah Khan']))->toBeNull()
        ->and(KeytermPolicy::forEngines([$typed]))->toBe($sent);
})->with([
    ['Khalid Three', ['Khalid']], ['Monday', []], ['April Johnson', ['Johnson']], ['Half Price Store', ['Store']],
]);

it('says nothing about an empty field, spaces alone, or a name that is too long with or without its number', function (?string $typed): void {
    expect(HintLine::for($typed))->toBeNull();
})->with([null, '', '   ', '  Farah   Khan ', 'Al Noor Al Sharqi Real Estate 7', str_repeat('a', 60).' 7']);

it('says it in Urdu, the name kept apart from the sentence', function (): void {
    App::setLocale('ur');

    expect(HintLine::for('Studio 54'))->toStartWith('ہم “')->toContain("\u{2068}Studio\u{2069}")->not->toContain('54')
        ->and(HintLine::for('5,000'))->toStartWith('نمبر انجن کو')->not->toContain('5,000');
});

it('shows the line under a project\'s word and saves the word as typed', function (): void {
    $client = Client::factory()->create(['user_id' => $this->signInAsAdmin()->id]);
    $page = $this->panelComponent(KeytermsRelationManager::class, ['ownerRecord' => $client, 'pageClass' => EditClient::class])
        ->mountAction(TestAction::make('create')->table())->assertMountedActionModalSee('Names, products, places or jargon');

    $page->fillForm(['term' => 'Studio 54'])->assertMountedActionModalSee(hintFor('Studio'))->assertMountedActionModalDontSee('Names, products, places or jargon')
        ->fillForm(['term' => '10Pearls'])->assertMountedActionModalSee(HINT_NOTHING)
        ->fillForm(['term' => 'Farah Khan'])->assertMountedActionModalDontSee('Numbers are never suggested')
        ->fillForm(['term' => 'Studio 54'])->callMountedAction()->assertHasNoFormErrors();

    expect($client->keytermList())->toBe(['Studio 54'])->and(app(SttManager::class)->keytermsFor($client->fresh()))->toContain('Studio')->not->toContain('Studio 54');
});

it('shows the line under a contact\'s name and saves the name as typed', function (): void {
    $client = Client::factory()->create(['user_id' => $this->signInAsAdmin()->id]);
    $this->panelComponent(ContactsRelationManager::class, ['ownerRecord' => $client, 'pageClass' => EditClient::class])
        ->mountAction(TestAction::make('create')->table())->assertMountedActionModalSee('As it shows on calls')
        ->fillForm(['name' => 'Omar 0500000000'])->assertMountedActionModalSee(hintFor('Omar'))->assertMountedActionModalDontSee('As it shows on calls')
        ->callMountedAction()->assertHasNoFormErrors();

    expect(ClientContact::query()->where('client_id', $client->id)->pluck('name')->all())->toBe(['Omar 0500000000'])
        ->and(app(SttManager::class)->keytermsFor($client->fresh()))->toContain('Omar')->not->toContain('Omar 0500000000');
});

it('shows the line under the names of a meeting, and saves them as typed', function (): void {
    assistRelaySetUp();
    $me = assistPerson('pro')->user->fresh();
    $this->actingAs($me, 'web');
    Livewire::test(AssistPreps::class)->mountAction('create')
        ->fillForm(['meeting_type' => 'boss', 'title' => 'Room 12', 'hint_level' => 'outline', 'language_help' => 'off', 'counterpart' => 'Khalid (2)', 'company' => 'Studio 54'])
        ->assertMountedActionModalSee([hintFor('Khalid'), hintFor('Studio')])->assertMountedActionModalDontSee('We listen for “Room”')
        ->callMountedAction()->assertHasNoFormErrors();
    $prep = AssistPrep::query()->withoutGlobalScopes()->where('user_id', $me->id)->sole();
    expect([$prep->counterpart, $prep->company])->toBe(['Khalid (2)', 'Studio 54']);

    Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->assertSeeHtml('wire:model.live.blur="myName"') // .blur alone never asks the server
        ->set('myName', 'Sana')->assertSee('How you introduce yourself in the call.')
        ->set('myName', 'Sana 7')->assertSee(hintFor('Sana'))->assertDontSee('How you introduce yourself in the call.');
    $prep->forceFill(['my_name' => 'Sana 7'])->save();
    expect(app(PrepKeyTerms::class)->forPrep($prep->refresh()))->toContain('Studio', 'Khalid', 'Sana')->and(implode(' ', app(PrepKeyTerms::class)->forPrep($prep)))->not->toMatch('/\d/');
});

it('says it once for a pasted list', function (string $terms, string $title, ?string $body): void {
    $client = Client::factory()->create(['user_id' => $this->signInAsAdmin()->id]);
    $page = $this->panelComponent(KeytermsRelationManager::class, ['ownerRecord' => $client, 'pageClass' => EditClient::class])
        ->callAction(TestAction::make('bulkAdd')->table(), ['terms' => $terms]);

    $page->assertNotified($title);
    expect(HintLine::forMany($client->keytermList()))->toBe($body);
})->with([
    'names alone' => ["Farah Khan\nFalcon", 'Added 2 keyterms', null],
    'some with a number' => ["Farah Khan\nStudio 54\nOmar 0500000000", 'Added 3 keyterms', 'In 2 of them only the name is used, not the number.'],
    'only a number' => ["10Pearls\nFarah Khan", 'Added 2 keyterms', 'Saved, but not used for listening: 1.'],
    'both' => ["10Pearls\nStudio 54\n1984", 'Added 3 keyterms', 'In 1 of them only the name is used, not the number. Saved, but not used for listening: 2.'],
]);

it('offers a new name after an edit, never a number and never a rule with one', function (): void {
    [$before, $after] = ['the price is 4,000 for you', 'the price is 5,000 for Farah'];

    expect(TranscriptEditor::newTerms($before, $after))->toBe(['Farah'])
        ->and(TranscriptEditor::learnable([0 => 'the price is 4,000'], [0 => 'the price is 5,000']))->toBe([])
        ->and(TranscriptEditor::learnable([0 => 'قیمت ٤٠٠٠ ہے'], [0 => 'قیمت ٥٠٠٠ ہے']))->toBe([])
        ->and(TranscriptEditor::learnable([0 => 'it is fifteen now'], [0 => 'it is 50 now']))->toBe([])
        ->and(TranscriptEditor::learnable([0 => 'with fara khan at 5'], [0 => 'with Farah Khan at 5']))->toBe([['from' => 'fara khan', 'to' => 'Farah Khan']]);
});
