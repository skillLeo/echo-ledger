<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\WorkspaceRole;
use App\Filament\Pages\Madad\People;
use App\Filament\Pages\Madad\Person;
use App\Filament\Support\ConsoleV2Nav;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\SpeakTo;
use App\Services\Madad\Where;
use App\Services\Storage\RecordingFiles;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| People & projects on the website: the list, one file, a label, where the person is and calls that stand in no file. All
| of it comes from the services that answer the apps; here is what the pages say, for whom they open and what they write.
*/

require_once __DIR__.'/Support/pack_world.php';
require_once __DIR__.'/Support/page_pdf.php';

beforeEach(function (): void {
    ['user' => $this->person, 'file' => $this->file, 'calls' => $this->calls, 'paper' => $this->paper] = packStory();
    packDoor();
    $this->actingAs($this->person, 'web');
    Filament::setCurrentPanel('app');
});

/** The words of a page, without tags, styles, scripts and the marks around a value. */
function peoplePageWords(string $html): string
{
    return trim((string) preg_replace(['/[\x{2066}-\x{2069}]/u', '/[\s\x{a0}]+/u'], ['', ' '], html_entity_decode(strip_tags((string) preg_replace(['#<(style|script)\b.*?</\1>#s', '#<#'], ['', ' <'], $html)), ENT_QUOTES)));
}

function peoplePageLoose(User $user, array $call = []): CaptureSession
{
    return CaptureSession::factory()->create(['user_id' => $user->id, 'workspace_id' => $user->current_workspace_id, 'client_id' => null, 'source_app' => SourceApp::WhatsApp,
        'status' => SessionStatus::Completed, 'title' => 'Loose call', 'started_at' => now()->subHour(), 'ended_at' => now(), 'duration_ms' => 600_000, ...$call]);
}

it('opens for the person whose file it is, and is an unknown address for everybody else and while it is off', function (): void {
    $one = "/app/people/{$this->file->id}";
    foreach (['/app/people', $one] as $address) {
        expect($this->get($address)->assertOk()->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    }
    $this->get('/app/people/01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();

    config(['madad.open' => false]);
    $this->get('/app/people')->assertNotFound();
    $this->get($one)->assertNotFound();
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], []);
    $this->get('/app/people')->assertNotFound();
    $this->get($one)->assertNotFound();
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');

    $this->actingAs(User::factory()->create(), 'web')->get($one)->assertNotFound();
});

it('shows the owner of a workspace nothing of a colleague\'s people, and moves nothing of theirs', function (): void {
    $member = User::factory()->create();
    $workspace = $this->person->current_workspace_id;
    app(Workspaces::class)->addMember($this->person->currentWorkspace, $member, WorkspaceRole::Member);
    $member->forceFill(['current_workspace_id' => $workspace])->save();
    $theirs = Client::factory()->create(['user_id' => $member->id, 'workspace_id' => $workspace, 'name' => 'MARKERCOLLEAGUE']);
    $loose = peoplePageLoose($member, ['workspace_id' => $workspace, 'title' => 'MARKERCALL']);

    expect((string) $this->get('/app/people')->assertOk()->getContent())->toContain('James · Harbor Foods')->not->toContain('MARKERCOLLEAGUE')->not->toContain('MARKERCALL');
    $this->get("/app/people/{$theirs->id}")->assertNotFound();
    Livewire::test(People::class)->callAction('choose', ['calls' => [$loose->id], 'project' => $this->file->id])->assertHasActionErrors(['calls.0']);
    expect($loose->refresh()->client_id)->toBeNull();
});

it('has the menu lead to it only while it is open', function (): void {
    $menu = static fn (): ?string => array_column(ConsoleV2Nav::modules(), 'url', 'key')['projects'];
    expect($menu())->toEndWith('/app/people');
    config(['madad.open' => false]);
    expect($menu())->toEndWith('/app/clients');
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], []);
    expect($menu())->toEndWith('/app/clients');
});

it('lists a person with what was agreed last and what is still to settle', function (): void {
    Client::factory()->create(['user_id' => $this->person->id, 'name' => 'New warehouse', 'kind' => 'project']);
    $html = Livewire::test(People::class)->assertOk()->html();

    expect(peoplePageWords($html))
        ->toContain('People & projects')->toContain('Everyone you talk with, in one place. Madad remembers what was said and reminds you in the next call.')
        ->toContain('All 2')->toContain('Clients 1')->toContain('Projects 1')->not->toContain('Suppliers')
        ->toContain('James · Harbor Foods Client · 3 calls · 1 document')->toContain('Last call Tuesday 15 December')
        ->toContain('Last agreed Website: 5,000 riyals plus VAT')->toContain('To settle Logo payment:')->toContain('1 agreed')->toContain('2 still open')
        ->toContain('New warehouse Project · 0 calls · 0 documents No call yet')->toContain('Nothing open')
        ->not->toContain('Client file')->not->toContain('4,321')
        ->and($html)->toContain('/app/people/'.$this->file->id);
});

it('shows a new person three steps, and one name makes their first file', function (): void {
    $new = User::factory()->create();
    $this->actingAs($new, 'web');
    $page = Livewire::test(People::class)->assertOk();
    expect(peoplePageWords($page->html()))->toContain('Everything about one person or project, in one place.')->toContain('Put calls, voice notes and files inside.')
        ->toContain('Madad reads them before your call.')->toContain('In the call, Madad reminds you, with proof.')->toContain('Add a person or project');

    $page->callAction('add', ['name' => ' Ahmed · Falcon Trading ', 'kind' => 'supplier']);
    $made = Client::query()->withoutGlobalScopes()->where('user_id', $new->id)->sole();
    expect([$made->name, $made->kind, $made->workspace_id])->toBe(['Ahmed · Falcon Trading', 'supplier', $new->current_workspace_id]);
    $page->assertRedirect(Person::getUrl(['project' => $made->id], panel: 'app'));

    Livewire::test(People::class)->callAction('add', ['name' => 'ahmed · falcon trading', 'kind' => null])->assertHasActionErrors(['name']);
    expect(Client::query()->withoutGlobalScopes()->where('user_id', $new->id)->count())->toBe(1);
});

it('puts the calls that name somebody into their file, and takes them out again', function (): void {
    $named = peoplePageLoose($this->person, ['caller_number' => '+44 20 7946 0000']);
    $page = Livewire::test(People::class);
    expect(peoplePageWords($page->html()))->toContain('1 call is not in a file yet')->toContain('Put in James’s file')->toContain('Choose myself');

    $page->call('putIn', $this->file->id, $named->id);
    expect($named->refresh()->client_id)->toBe($this->file->id)->and(peoplePageWords($page->html()))->toContain('Now in James’s file')->toContain('Undo');
    $page->call('putBack');
    expect($named->refresh()->client_id)->toBeNull();

    $page->callAction('choose', ['calls' => [$named->id], 'project' => $this->file->id]);
    expect($named->refresh()->client_id)->toBe($this->file->id);
});

it('moves only the calls it had asked about, into the file it had named', function (): void {
    $shown = peoplePageLoose($this->person, ['caller_number' => '+44 20 7946 0000']);
    $page = Livewire::test(People::class);
    expect($page->html())->toContain("putIn('{$this->file->id}', '{$shown->id}')");
    // Before the press another call of the same number came, so the question on the page is an old one.
    $later = peoplePageLoose($this->person, ['caller_number' => '+44 20 7946 0000', 'started_at' => now()->subMinute()]);

    $page->call('putIn', $this->file->id, $shown->id);
    expect([$shown->refresh()->client_id, $later->refresh()->client_id])->toBe([null, null])->and(peoplePageWords($page->html()))->toContain('2 calls are not in a file yet');
});

it('never moves a call of somebody else, one that has a file, or into a file of somebody else', function (): void {
    $other = User::factory()->create();
    $theirs = peoplePageLoose($other);
    $their = Client::factory()->create(['user_id' => $other->id]);
    $mine = peoplePageLoose($this->person);
    $second = Client::factory()->create(['user_id' => $this->person->id]);

    foreach ([[$theirs, $this->file, 'calls.0'], [$mine, $their, 'project'], [$this->calls['first'], $second, 'calls.0']] as [$call, $file, $wrong]) {
        Livewire::test(People::class)->callAction('choose', ['calls' => [$call->id], 'project' => $file->id])->assertHasActionErrors([$wrong]);
    }

    expect($theirs->refresh()->client_id)->toBeNull()->and($mine->refresh()->client_id)->toBeNull()->and($this->calls['first']->refresh()->client_id)->toBe($this->file->id);
});

it('says what is known about one person, each with its proof and the way to it', function (): void {
    $other = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'Sara']);
    packSaid(packCall($other, '2026-12-10 10:00'), packTopic($other, 'secret', 'price', ['en' => 'Clinic page']), 1000, 'MARKEROTHER three thousand.');
    $html = Livewire::test(Person::class, ['project' => $this->file->id])->assertOk()->html();
    $words = peoplePageWords($html);

    expect($words)->toContain('James · Harbor Foods')->toContain('Everything about James in one place.')->toContain('Madad reads in this order')
        ->toContain('Website 5,000 riyals plus VAT')->toContain('“Five thousand for the website is fine.”')
        ->toContain('Call · Tue 1 Dec 2026, 3:12 PM · minute 14:32')->toContain('Both agreed')
        ->toContain('Quotation-v2.pdf · page 2')->toContain('From a document')
        ->toContain('James promised it, 2 times')->toContain('Still open')
        ->toContain('London')->not->toContain('MARKEROTHER')->not->toContain('4,321')
        ->and(html_entity_decode($html))->toContain('/'.$this->calls['first']->id.'?t=872000"')
        // "Open" at the paper leads to its page and no longer to the list of files.
        ->toContain("mountAction('paper', { file: '{$this->paper->id}', page: 2 })")->not->toContain('/app/clients/'.$this->file->id.'?tab=files');

    $tab = fn (string $name): string => peoplePageWords(Livewire::withQueryParams(['tab' => $name])->test(Person::class, ['project' => $this->file->id])->html());
    expect($tab('calls'))->toContain('Zoom · Tue 15 Dec 2026')->and($tab('documents'))->toContain('Quotation-v2.pdf 2 pages · added 20 Nov 2026')->and($tab('nonsense'))->toContain('Both agreed');
});

it('changes the label and the name, and asks once where the person is', function (): void {
    $page = Livewire::test(Person::class, ['project' => $this->file->id])->call('label', 'supplier');
    expect($this->file->refresh()->kind)->toBe('supplier');
    $page->call('label', 'boss')->assertStatus(404);
    Livewire::test(Person::class, ['project' => $this->file->id])->call('label', null);
    expect($this->file->refresh()->kind)->toBeNull();
    Livewire::test(Person::class, ['project' => $this->file->id])->callAction('renameProject', ['name' => 'James · Harbor']);
    expect($this->file->refresh()->name)->toBe('James · Harbor');

    $page = Livewire::test(Person::class, ['project' => $this->file->id])->callAction('where', ['place' => 'SA/riyadh']);
    expect(Where::of($this->file))->toBe(['country' => 'SA', 'city' => 'riyadh', 'tz' => 'Asia/Riyadh'])->and(peoplePageWords($page->html()))->toContain('Riyadh, Saudi Arabia');
    $page->callAction('where', ['place' => 'SA/london'])->assertHasActionErrors(['place']);
    $page->call('takeAway');
    expect(Where::of($this->file))->toBeNull();
});

it('asks of each of its people whether they are a man or a woman, and takes the answer and its end', function (): void {
    $asked = Client::factory()->create(['user_id' => $this->person->id, 'name' => "O'Neil & Sons", 'kind' => 'client']);
    $asked->contacts()->create(['name' => "Sara O'Neil", 'language' => 'ar']);
    $page = Livewire::test(Person::class, ['project' => $asked->id]);
    expect(peoplePageWords($page->html()))->toContain("Is Sara O'Neil a man or a woman?")->toContain('Arabic and Urdu have different words for each.');
    $page->call('speakOf', "Sara O'Neil", 'her');
    expect(peoplePageWords($page->html()))->toContain("Sara O'Neil : Woman")->not->toContain('have different words for each')
        ->and(SpeakTo::people($asked->refresh()))->toBe([['name' => "Sara O'Neil", 'spoken_to_as' => 'her']]);
    $page->call('speakOf', 'Somebody else', 'him')->call('speakOf', "Sara O'Neil", null);
    expect(SpeakTo::people($asked->refresh()))->toBe([['name' => "Sara O'Neil", 'spoken_to_as' => null]]);
    $page->call('speakOf', "Sara O'Neil", 'both')->assertStatus(404);

    $team = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'Website', 'kind' => 'project']);
    expect(peoplePageWords(Livewire::test(Person::class, ['project' => $team->id])->html()))->not->toContain('man or a woman');
});

it('takes a yes only for the place it had asked about', function (): void {
    $asked = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'Omar', 'kind' => 'client']);
    $asked->contacts()->create(['name' => 'Omar', 'phone' => '+966 11 000 0000', 'language' => 'ar']);
    $page = Livewire::test(Person::class, ['project' => $asked->id]);
    expect(peoplePageWords($page->html()))->toContain('Where is Omar?')->toContain('Saudi Arabia?');
    $page->call('sayYes', 'AE');
    expect(Where::of($asked))->toBeNull();
    $page->call('sayYes', 'SA');
    expect(Where::of($asked)['country'])->toBe('SA');
});

it('writes nothing for somebody who lost the switch while the page was open', function (): void {
    $page = Livewire::test(Person::class, ['project' => $this->file->id]);
    config(['madad.open' => false]);
    $page->call('label', 'supplier')->assertStatus(404);
    expect($this->file->refresh()->kind)->toBe('client');
});

it('speaks Urdu and Arabic from right to left', function (string $language, array $says): void {
    app()->setLocale($language);
    $list = Livewire::test(People::class)->html();
    $one = Livewire::test(Person::class, ['project' => $this->file->id])->html();
    expect($list)->toContain('lang="'.$language.'" dir="rtl"')->and($one)->toContain('lang="'.$language.'" dir="rtl"');
    foreach ($says as $text) {
        expect(peoplePageWords($list.$one))->toContain($text);
    }
})->with([
    'ur' => ['ur', ['لوگ اور پروجیکٹ', 'ویب سائٹ']],
    'ar' => ['ar', ['الأشخاص والمشاريع', 'الموقع', 'الثلاثاء 1 ديسمبر 2026']],
]);

it('keeps a number and its word in their own order in a line of Arabic, and says a topic only once', function (): void {
    $pages = packTopic($this->file, 'pages', 'quantity', ['en' => 'Pages', 'ar' => 'عدد الصفحات']);
    packDeal($this->calls['second'], $pages, 9_000, 'Eight pages.', 8, ['value' => ['kind' => 'number', 'value' => 8, 'unit' => 'pages']]);
    app()->setLocale('ar');

    expect(Livewire::test(People::class)->html())->toContain("عدد الصفحات: \u{2068}8\u{a0}pages\u{2069}");
    $offer = Livewire::test(Person::class, ['project' => $this->file->id])->html();
    expect($offer)->toContain('الدفعة الأولى')->not->toContain("\u{2068}الدفعة الأولى\u{2069}: ");
});

describe('a paper at its page', function (): void {
    beforeEach(function (): void {
        Storage::fake('recordings');
        pretendPoppler(['pdftotext' => 'echo "pdftotext version 26.12.0" >&2', 'pdftoppm' => "printf '\\211PNG a page'"]);
        $plain = (string) tempnam(sys_get_temp_dir(), 'el-test-');
        file_put_contents($plain, '%PDF-1.7');
        app(RecordingFiles::class)->encryptInto($plain, $path = "client-files/{$this->file->id}/{$this->paper->id}.elr", $this->paper->id);
        @unlink($plain);
        $this->paper->forceFill(['path' => $path])->save();
        $this->page = Livewire::test(Person::class, ['project' => $this->file->id]);
    });

    it('opens in a window that names it, with the way to all files, and its picture stands in nothing that is kept', function (string $lang, string $title): void {
        app()->setLocale($lang);
        $page = Livewire::test(Person::class, ['project' => $this->file->id])->mountAction('paper', ['file' => $this->paper->id, 'page' => 2])
            ->assertMountedActionModalSeeHtml(['data-paper', '/app/clients/'.$this->file->id.'?tab=files']);
        $heading = (string) $page->instance()->getMountedAction()->getModalHeading();
        expect(peoplePageWords($heading))->toBe($title)->and($heading)->toContain($lang === 'ur' ? 'dir="rtl"' : 'dir="ltr"');

        $page->call('paperPage', $this->paper->id, 2)->assertReturned(['picture' => 'data:image/png;base64,'.base64_encode("\x89PNG a page")]);
        expect($page->html().json_encode($page->snapshot))->not->toContain(base64_encode("\x89PNG a page"));
    })->with([['en', 'Quotation-v2.pdf · page 2'], ['ur', 'Quotation-v2.pdf · صفحہ 2']]);

    it('shows a name with signs as it was written', function (): void {
        $this->paper->forceFill(['name' => '<b>Offer</b> & "more".pdf'])->save();
        $heading = (string) $this->page->mountAction('paper', ['file' => $this->paper->id, 'page' => 2])->instance()->getMountedAction()->getModalHeading();
        expect($heading)->not->toContain('<b>')->and(peoplePageWords($heading))->toBe('<b>Offer</b> & "more".pdf · page 2');
    });

    it('says in plain words why it cannot be shown', function (Closure $change, string $says): void {
        $change($this->paper);
        $this->page->call('paperPage', $this->paper->id, 2)->assertOk()->assertReturned(['why' => $says]);
    })->with([
        'its file is gone' => [fn (ClientFile $paper) => Storage::disk('recordings')->delete((string) $paper->path), 'Nothing is lost. Try again in a moment.'],
        'it is no PDF' => [fn (ClientFile $paper) => $paper->forceFill(['mime' => 'text/plain'])->save(), 'Nothing is lost. Try again in a moment.'],
        'the server draws no pages' => [fn () => pretendPoppler([]), 'Nothing is lost. Try again in a moment.'],
        'twenty in this minute' => [fn (ClientFile $paper) => array_map(fn () => RateLimiter::hit('madad-page-picture:'.$paper->user_id), range(1, 20)), 'That was a lot in a short time. Try again later.'],
    ]);

    it('is an unknown address when it is not theirs, or not of this file', function (): void {
        $other = Client::factory()->create(['user_id' => $this->person->id, 'workspace_id' => $this->file->workspace_id]);
        $elsewhere = Livewire::test(Person::class, ['project' => $other->id]);
        $elsewhere->call('paperPage', $this->paper->id, 2)->assertReturned(['why' => 'Nothing is lost. Try again in a moment.']);
        $elsewhere->call('mountAction', 'paper', ['file' => $this->paper->id, 'page' => 2])->assertStatus(404);

        app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], []);
        $this->page->call('paperPage', $this->paper->id, 2)->assertStatus(404);
    });
});
