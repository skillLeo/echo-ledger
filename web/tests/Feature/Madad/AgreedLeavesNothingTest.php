<?php

declare(strict_types=1);

use App\Filament\Support\SharingActions;
use App\Models\Client;
use App\Models\ClientAgreementFile;
use App\Services\Madad\Agreed\AgreedDays;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\Papers\AgreedPapers;
use App\Services\Projects\ProjectTree;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/Support/agreed_world.php';
require_once __DIR__.'/Support/page_files.php';

/*
| Deleting a person (a project) takes everything that both agreed on with it: the pages, their presses, links, codes, files, PDFs
| and bells, and what Madad knew from them. The recordings stay, as the question before it says (AG-12).
*/

beforeEach(function (): void {
    Livewire::flushState();
    Mail::fake();
    Storage::fake('recordings');
    madadOpen(base_path('routes/madad'));
    pageSwitch(true);
    test()->travelTo(packTime('2027-01-05 15:00'));
});

/** @return array<string, int> the rows of every table in which [$id] stands, as the raw text the database keeps */
function agreedLeftOf(string ...$ids): array
{
    $found = [];
    foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false) as $table) {
        foreach (DB::table($table)->get() as $row) {
            $text = implode("\n", array_map(strval(...), array_filter((array) $row, is_scalar(...))));
            if (array_any($ids, fn (string $id): bool => str_contains($text, $id))) {
                $found[$table] = ($found[$table] ?? 0) + 1;
            }
        }
    }
    ksort($found);

    return $found;
}

/** One person with a page that James opened, asked to change with a file, and then said yes to: with its PDF, and its day today. */
function agreedFull(): array
{
    app('auth')->forgetGuards();
    $w = pageWorld();
    $token = pageLink($w);
    $list = filePage($token);
    $file = fileSend($token, pageForm($list)['code'], 'Plan.pdf', FILE_PDF);
    pageTap($token, fileAdd($token, $list, $file), 'answer', 'changes', ['name' => 'James'])->assertOk();
    $w['door']->press($w['page'], fn ($page, int $at) => $page->reply(array_fill_keys(array_column($page->answerOf('james')['data']['changes'], 'id'), 'accept'), $page->standing(), $at));
    $paper = app(AgreedPapers::class)->make($w['page'], $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);

    return [...$w, 'token' => $token, 'paper' => $paper, 'file' => $file];
}

it('deletes everything that was agreed with the person, from the store and the bell too, and nothing of anybody else', function () {
    [$gone, $stays] = [agreedFull(), agreedFull()];
    $due = Known::of(Client::acrossPeople()->findOrFail($gone['client']->id))->agreed->lines;
    expect($gone['paper'])->not->toBeNull()->and($due)->not->toBe([]);
    $day = collect($due)->pluck('due')->filter()->min();
    expect($day)->not->toBeNull();
    test()->travelTo(packTime("{$day} 11:00"));
    app(AgreedDays::class)->ring();

    $all = agreedLeftOf($gone['page'], $gone['client']->id);
    $others = agreedLeftOf($stays['page'], $stays['client']->id);
    // The search finds what is there, in each table that a page fills.
    expect($all)->toHaveKeys(['client_agreements', 'client_agreement_events', 'client_agreement_files', 'client_agreement_links', 'client_agreement_papers', 'capture_sessions', 'notifications']);
    $paths = filesKept();

    app(ProjectTree::class)->delete(Client::acrossPeople()->findOrFail($gone['client']->id), $gone['user']);

    expect(agreedLeftOf($gone['page'], $gone['client']->id))->toBe([])
        ->and(agreedLeftOf($stays['page'], $stays['client']->id))->toBe($others)
        ->and(ClientAgreementFile::acrossPeople()->pluck('id')->all())->toBe([$stays['file']])
        ->and(count(filesKept()))->toBeLessThan(count($paths))
        ->and($gone['session']->fresh())->not->toBeNull()->client_id->toBeNull();
    // James opens the page no more; the other one still opens.
    app('auth')->forgetGuards();
    $this->get("/m/a/{$gone['token']}")->assertNotFound();
    $this->get("/m/a/{$stays['token']}")->assertOk();
});

it('says before it that the people with a link cannot open their page any more, and only then', function () {
    $full = agreedFull();
    $plain = factsWorld($full['user']);
    $this->actingAs($full['user'], 'web');
    $asks = fn (string $id): string => (string) SharingActions::deleteProject()->record(Client::acrossPeople()->findOrFail($id))->getModalDescription();
    expect($asks($full['client']->id))->toContain('cannot open it any more. A PDF that they saved stays with them.')
        ->and($asks($plain['client']->id))->toContain('are deleted.')->not->toContain('PDF');
});

it('forgets in the next call what a deleted person agreed to', function () {
    ['file' => $file, 'calls' => $calls, 'person' => $person] = agreedStory();
    $third = $calls['third'];
    expect(CallPack::of($file))->toHaveKeys(['due', 'confirmed']);
    app(ProjectTree::class)->delete($file->fresh(), $person);

    $new = Client::factory()->create(['user_id' => $person->id, 'workspace_id' => $file->workspace_id]);
    $third->fresh()->update(['client_id' => $new->id]);
    $pack = CallPack::of($new->fresh());
    // The recording is filed again; nothing that stood on a page comes back with it.
    expect(json_encode($pack))->not->toContain('"page_id"')->not->toContain('"closed_by":"page"')
        ->and(Known::of($new->fresh())->pages)->toBe([]);
});
