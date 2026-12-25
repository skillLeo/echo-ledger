<?php

declare(strict_types=1);

use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\RelationManagers\ContactsRelationManager;
use App\Filament\Resources\Clients\RelationManagers\KeytermsRelationManager;
use App\Models\Client;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Admin\Support\AdminTestHelpers;

/*
| A project's two lists, Contacts and Keyterms, speak the console's words in the console's language: their tab, their
| columns, their dialogs and what they answer. Filament names a row after its class ("Client Keyterm") when nobody does.
*/

uses(AdminTestHelpers::class);

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->owner = $this->signInAsAdmin();
    $this->project = Client::factory()->create(['user_id' => $this->owner->id, 'workspace_id' => $this->owner->current_workspace_id, 'name' => 'Delta']);
});

/** The text of [$list] with one row in it and its "add" dialog open. */
function projectListText(string $list, Client $project): string
{
    $list === ContactsRelationManager::class
        ? $project->contacts()->create(['name' => 'ZARA', 'phone' => '+92 321 7654321', 'language' => 'ar'])
        : $project->keyterms()->create(['term' => 'ACMEPRO']);
    $page = Livewire::test($list, ['ownerRecord' => $project, 'pageClass' => EditClient::class]);
    // The dialog is not part of the page's own HTML: Filament hands it out separately.
    $html = $page->html().' '.$page->mountTableAction('create')->getMountedActionModalHtml();

    return (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('~<(script|style|svg)\b.*?</\1>~su', '', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

it('names a contact and a keyterm, never the class behind them', function () {
    $contacts = projectListText(ContactsRelationManager::class, $this->project);
    $keyterms = projectListText(KeytermsRelationManager::class, $this->project);

    expect($contacts)->toContain('Contacts')->toContain('Add contact')->not->toContain('Client Contact')->not->toContain('client contact')
        ->and($keyterms)->toContain('Keyterms')->toContain('Add keyterm')->not->toContain('Client Keyterm')->not->toContain('client keyterm');
});

it('says all of it in Urdu', function (string $list, array $urdu, array $english) {
    app()->setLocale('ur');
    $text = projectListText($list, $this->project);

    foreach ($urdu as $words) {
        expect($text)->toContain($words);
    }
    foreach ($english as $words) {
        expect($text)->not->toContain($words);
    }
    expect($list::getTitle($this->project, EditClient::class))->toBe($urdu[0]);
})->with([
    'contacts' => [ContactsRelationManager::class, ['رابطے', 'رابطہ شامل کریں', 'نام', 'فون', 'ای میل', 'زبان', 'عربی', 'پروجیکٹ کی زبان', 'WhatsApp کا نام'],
        ['Contact', 'Name', 'Phone', 'Email', 'Language', 'Arabic', 'As it shows', 'Any format', 'Matches', 'The project']],
    'keyterms' => [KeytermsRelationManager::class, ['اہم الفاظ', 'اہم لفظ شامل کریں', 'اہم لفظ', 'شامل', 'فہرست پیسٹ کریں', 'لائیو کیپشن پہلے 50 سے 100'],
        ['Keyterm', 'keyterm', 'Term', 'Added', 'Paste', 'Names, products']],
]);

it('answers in the page\'s language, and counts one as one', function (string $language, string $one, string $two, string $tooLong) {
    app()->setLocale($language);
    $list = fn () => Livewire::test(KeytermsRelationManager::class, ['ownerRecord' => $this->project, 'pageClass' => EditClient::class]);

    $list()->callTableAction('bulkAdd', data: ['terms' => 'Acme'])->assertNotified($one);
    $list()->callTableAction('bulkAdd', data: ['terms' => "Acme\nGlobex, Initech"])->assertNotified($two);
    $list()->callTableAction('create', data: ['term' => 'one two three four five six'])->assertHasTableActionErrors(['term' => $tooLong]);
    expect($this->project->keyterms()->pluck('term')->all())->toEqualCanonicalizing(['Acme', 'Globex', 'Initech']);
})->with([
    'English' => ['en', 'Added 1 keyterm', 'Added 2 keyterms', 'Keep keyterms to 5 words or fewer.'],
    // The number stands in direction marks, so it keeps its place in a right-to-left line.
    'Urdu' => ['ur', "\u{2068}1\u{2069} اہم لفظ شامل ہوا", "\u{2068}2\u{2069} اہم الفاظ شامل ہوئے", 'اہم لفظ میں زیادہ سے زیادہ 5 الفاظ رکھیں۔'],
]);
