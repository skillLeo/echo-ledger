<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\ClientAgreement;
use App\Models\ClientAgreementLink;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountEraser;
use App\Services\Deletions\DeletionLine;
use App\Services\Deletions\DeletionList;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\ProjectFacts;
use App\Services\Projects\ProjectTree;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Deletions\Support\SiteBackup;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/fact_world.php';

/*
| Deleting a project, a person or a workspace leaves nothing of what was known about them. The database's own list of
| tables decides what has to be answered here: a table added later that points to a project fails the first test until
| it says what happens to its rows.
*/

/** Goes with the project, every row, by the database itself. */
const GOES_WITH_PROJECT = ['assist_prep_documents', 'call_notes', 'client_agreement_answers', 'client_agreement_codes', 'client_agreement_events', 'client_agreement_files', 'client_agreement_links', 'client_agreement_papers', 'client_agreement_signatures', 'client_agreement_signed_papers', 'client_agreement_signings', 'client_agreement_voices', 'client_agreements', 'client_briefs', 'client_contacts', 'client_fact_sources', 'client_facts', 'client_files',
    'client_keyterms', 'client_memory_items', 'client_page_drafts', 'client_places', 'client_rules', 'client_sentences', 'client_topic_covers', 'client_topics', 'filing_rules', 'sent_items', 'share_link_views', 'share_links'];

/** Stays, and why: the person is told before they delete that their recordings stay. */
const STAYS_WITHOUT_PROJECT = [
    'capture_sessions' => 'the recordings stay in All recordings, with no project',
    'assist_preps' => 'a prepared meeting is the person\'s own, with no project',
    'clients' => 'subprojects move up a level',
    'madad_calls' => 'what a call with captions was allowed and what it cost: ids, times, rights and cents, no word of the project; it goes with the person\'s account',
    'request_links' => 'a request link is the person\'s own, with no project',
    'request_submissions' => 'what was sent through a request link stays with the link',
    'request_uploads' => 'what was sent through a request link stays with the link',
    'usage_ledger' => 'what was spent stays on the bill: ids and amounts, no words',
];

/** `client_id` there is a connected app, not a project. */
const NO_PROJECT_THERE = ['connected_apps', 'oauth_access_tokens', 'oauth_auth_codes', 'oauth_refresh_tokens'];

/**
 * Every table that points to a project, straight or through something that goes with it, with what the database does to
 * its rows; and every table with a column named like one.
 *
 * @return array<string, list<string>> table => its rules on delete (`cascade`, `set null`), `no key` for a plain column
 */
function leaveNothingPointers(): array
{
    $keys = collect(Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false))->mapWithKeys(fn (string $table): array => [$table => Schema::getForeignKeys($table)]);
    $goes = ['clients'];
    $pointers = [];
    do {
        $before = count($goes);
        foreach ($keys as $table => $foreign) {
            foreach ($foreign as $key) {
                if (in_array($key['foreign_table'], $goes, true)) {
                    $pointers[$table][implode(',', $key['columns'])] = (string) $key['on_delete'];
                    if ($key['on_delete'] === 'cascade' && ! in_array($table, $goes, true)) {
                        $goes[] = $table;
                    }
                }
            }
        }
    } while (count($goes) > $before);
    foreach ($keys->keys() as $table) {
        foreach (Schema::getColumnListing($table) as $column) {
            if (in_array($column, ['client_id', 'project_id'], true)) {
                $pointers[$table][$column] ??= 'no key';
            }
        }
    }
    ksort($pointers);

    return array_map(fn (array $rules): array => array_values(array_unique($rules)), $pointers);
}

/**
 * The tables with a row that holds one of [$words], searched as the raw text the database keeps.
 *
 * @param  list<string>  $words
 * @return list<string>
 */
function leaveNothingFound(array $words): array
{
    $found = [];
    foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false) as $table) {
        foreach (DB::table($table)->get() as $row) {
            $text = implode("\n", array_map(strval(...), array_filter((array) $row, is_scalar(...))));
            if (collect($words)->contains(fn (string $word): bool => str_contains($text, $word))) {
                $found[] = $table;
                break;
            }
        }
    }
    sort($found);

    return $found;
}

/** The ids of a filled project and of everything it knows. */
function leaveNothingIds(array $w): array
{
    return [$w['client']->id, $w['file']->id, ...$w['topics'], ...$w['facts'], ...$w['rules'], ...$w['agreements'], ...$w['sources']];
}

it('has an answer for every table that points to a project', function () {
    $pointers = array_diff_key(leaveNothingPointers(), array_flip(NO_PROJECT_THERE));
    $answered = [...GOES_WITH_PROJECT, ...array_keys(STAYS_WITHOUT_PROJECT)];
    sort($answered);

    expect(array_keys($pointers))->toBe($answered, 'Say in this file what happens to the rows of a new table when its project is deleted');
    foreach (GOES_WITH_PROJECT as $table) {
        expect($pointers[$table])->toContain('cascade');
    }
    foreach (array_keys(STAYS_WITHOUT_PROJECT) as $table) {
        expect($pointers[$table])->not->toContain('cascade');
    }
});

it('leaves nothing of a deleted project, and touches no other one', function () {
    $files = factsTwoOfEverything();
    $gone = $files['A1X'];
    $ids = leaveNothingIds($gone);
    $others = array_map(fn (array $w): array => factsCounts($w['client']->id), array_diff_key($files, ['A1X' => true]));
    // The search finds what is there: the project in every table it fills.
    expect(leaveNothingFound($ids))->toBe(['capture_sessions', 'client_agreements', 'client_fact_sources', 'client_facts', 'client_files', 'client_places', 'client_rules', 'client_sentences', 'client_topic_covers', 'client_topics', 'clients']);

    app(ProjectTree::class)->delete($gone['client'], $gone['user']);

    expect(leaveNothingFound($ids))->toBe([])
        ->and(array_map(fn (array $w): array => factsCounts($w['client']->id), array_diff_key($files, ['A1X' => true])))->toBe($others)
        ->and($gone['session']->fresh()->client_id)->toBeNull()
        ->and($gone['session']->transcripts()->count())->toBe(1);
});

it('leaves nothing of a person or a workspace that is deleted, and touches nobody else', function () {
    $files = factsTwoOfEverything();
    $of = fn (string $start): array => array_filter($files, fn (string $name): bool => str_starts_with($name, $start), ARRAY_FILTER_USE_KEY);
    $ids = fn (array $some): array => array_merge(...array_values(array_map(leaveNothingIds(...), $some)));
    $counts = fn (array $some): array => array_map(fn (array $w): array => factsCounts($w['client']->id), $some);
    [$b1, $b2] = [$counts($of('B1')), $counts($of('B2'))];

    app(AccountEraser::class)->erase($files['A1X']['user']);
    expect(leaveNothingFound($ids($of('A'))))->toBe([])
        ->and($counts($of('B1')))->toBe($b1)
        ->and($counts($of('B2')))->toBe($b2);

    app(WorkspaceEraser::class)->erase(Workspace::query()->findOrFail($files['B2X']['client']->workspace_id), $files['B2X']['user']->fresh());
    expect(leaveNothingFound($ids($of('B2'))))->toBe([])
        ->and($counts($of('B1')))->toBe($b1);
});

it('leaves nothing deleted before a restore that came back with it: a project, one rule of another, one link of a third', function () {
    Fx::fakeRecordingsDisk();
    $files = factsTwoOfEverything();
    [$x, $y, $z] = [$files['A1X'], $files['A1Y'], $files['B1X']];
    $door = fn (array $w): ProjectFacts => ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $kept = factsRule($y, ['text' => 'MARKRULEA1Y keep this one']);
    $links = array_map(function () use ($z): array {
        $agreement = factsAgreement($z, ['status' => 'sent', 'sent_at' => now(), 'shown' => ['en' => ['from' => 'Khalid', 'when' => 'Tuesday', 'points' => [['MARKDEALB1X hosting', '900 SAR']]]]]);

        return ['agreement' => $agreement, ...app(AgreementLinks::class)->make($agreement->id, $z['client']->id, (int) $z['client']->workspace_id, (int) $z['user']->id)];
    }, [0, 1]);
    $over = fn (array $link): bool => ! $link['link']->fresh()->isOpen();
    $backup = SiteBackup::make();

    $this->travel(3)->hours();
    app(ProjectTree::class)->delete($x['client'], $x['user']);
    $door($y)->removeRule($y['rules'][0]);
    app(AgreementLinks::class)->takeBack($links[0]['agreement']->id, (int) $z['client']->workspace_id, (int) $z['user']->id);
    $counts = fn (): array => array_map(fn (array $w): array => factsCounts($w['client']->id), $files);
    $site = $counts();

    $this->travel(1)->hours();
    $backup->restore();
    // The copy has all of it again, and nobody gets in.
    expect(SiteBackup::closed())->toBeTrue()->and($counts())->not->toBe($site)->and($over($links[0]))->toBeFalse();
    $this->artisan('echoledger:after-restore', ['--apply' => true, '--force' => true])->assertSuccessful();

    expect(SiteBackup::closed())->toBeFalse()
        ->and(leaveNothingFound(leaveNothingIds($x)))->toBe([])
        ->and($counts())->toBe($site)
        ->and(array_column($door($y)->privateRules(), 'id'))->toBe([$kept->id])
        ->and(array_map($over, $links))->toBe([true, false])
        ->and($door($z)->agreements())->toHaveCount(4);

    // The list that did it names kinds, ids and times, and not one word.
    $list = implode("\n", array_map(fn (string $path): string => (string) file_get_contents($path), app(DeletionList::class)->files()));
    $kinds = array_map(fn (string $line): ?string => DeletionLine::parse($line)?->kind, DeletionList::split($list));
    expect($kinds)->toContain('project', 'own_rule', 'agreement_link')->not->toContain(null)
        ->and($list)->toContain($x['client']->id)->not->toContain('MARK')->not->toContain($x['client']->name);
});

it('opens no link again after a restore of somebody who handed their workspace to one who came later, and left', function () {
    Fx::fakeRecordingsDisk();
    $z = factsTwoOfEverything()['B2X'];
    $team = Workspace::query()->findOrFail($z['client']->workspace_id);
    $agreement = factsAgreement($z, ['status' => 'sent', 'sent_at' => now(), 'shown' => ['en' => ['from' => 'Khalid', 'when' => 'Tuesday', 'points' => [['Hosting', '900 SAR']]]]]);
    $link = app(AgreementLinks::class)->make($agreement->id, $z['client']->id, $team->id, (int) $z['user']->id)['link'];
    $backup = SiteBackup::make();

    $this->travel(3)->hours();
    $later = User::factory()->create();
    $team->members()->attach($later->id, ['role' => WorkspaceRole::Member->value]);
    app(Workspaces::class)->transfer($team, $z['user']->fresh(), $later);
    app(Workspaces::class)->leave($team->fresh(), $z['user']->fresh());
    expect($link->fresh()->isOpen())->toBeFalse();

    $this->travel(1)->hours();
    $backup->restore();
    expect($link->fresh()->isOpen())->toBeTrue();
    $this->artisan('echoledger:after-restore', ['--apply' => true, '--force' => true])->assertSuccessful();

    // The copy has nobody else for the workspace, so they stay in it. Their link stays shut.
    expect(SiteBackup::closed())->toBeFalse()
        ->and($team->fresh()->roleOf($z['user']->fresh()))->toBe(WorkspaceRole::Owner)
        ->and($link->fresh()->isOpen())->toBeFalse();
});

it('shows no client the price before the last one after a restore: the link is shut when a newer version was sent since', function (bool $sentLater) {
    Fx::fakeRecordingsDisk();
    $z = factsTwoOfEverything()['B1X'];
    $ids = [$z['client']->id, (int) $z['client']->workspace_id, (int) $z['user']->id];
    $version = fn (string $price, array $more = []): ClientAgreement => factsAgreement($z, ['shown' => ['en' => ['from' => 'Khalid', 'when' => 'Tuesday', 'points' => [['Hosting', $price]]]], ...$more]);
    $sent = ['status' => 'sent', 'sent_at' => now()];
    [$first, $other] = [$version('4,000 SAR', $sent), $version('700 SAR', $sent)];
    [$link, $kept] = array_map(fn (ClientAgreement $agreement): ClientAgreementLink => app(AgreementLinks::class)->make($agreement->id, ...$ids)['link'], [$first, $other]);
    $backup = SiteBackup::make();

    $this->travel(3)->hours();
    $second = $version('5,000 SAR', ['version' => 2, 'root_id' => $first->id, 'previous_id' => $first->id, ...$sentLater ? [] : $sent]);
    if ($sentLater) {
        $second->update($sent);
    }
    $page = fn (ClientAgreement $agreement): ?array => ProjectFacts::onPage($agreement->id, ...$ids)?->shown['en']['points'];
    expect($page($first))->toBe([['Hosting', '5,000 SAR']])->and($link->fresh()->isOpen())->toBeTrue();

    $this->travel(1)->hours();
    $backup->restore();
    expect($page($first))->toBe([['Hosting', '4,000 SAR']]);
    $this->artisan('echoledger:after-restore', ['--apply' => true, '--force' => true])->assertSuccessful();

    expect($link->fresh()->isOpen())->toBeFalse()->and($kept->fresh()->isOpen())->toBeTrue();
})->with(['made and sent at once' => false, 'a draft first' => true]);
