<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Services\Accounts\AccountDeletion;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\Avatars;
use App\Services\Assist\AssistPrepWork;
use App\Services\Assist\AssistRecords;
use App\Services\CallRules;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Deletions\DeletedKind;
use App\Services\Deletions\DeletedKinds;
use App\Services\Deletions\DeletionLine;
use App\Services\Deletions\DeletionList;
use App\Services\Deletions\RestoredAccounts;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Entitlements\TranscriptionKeys;
use App\Services\Library\SavedViews;
use App\Services\Lists\LabelLists;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Where;
use App\Services\Projects\FilingRules;
use App\Services\Projects\ProjectTree;
use App\Services\Screens\ScreenStore;
use App\Services\ShareLinks;
use App\Services\Sharing\LinkYes;
use App\Services\Sharing\RequestLinks;
use App\Services\Sharing\RequestSubmissionChanges;
use App\Services\Sharing\RequestSubmissionView;
use App\Services\Sharing\Teammates;
use App\Services\Storage\AudioBin;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Deletions\Support\DeletionWorld;
use Tests\Feature\Deletions\Support\SiteBackup;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Everything a person can delete, end or take back, one test each: it is done on the running site, the backup from before
| is put back, and after `echoledger:after-restore --apply` the copy is what the running site was, row by row and file by
| file. Someone else, who did nothing, keeps everything.
*/

beforeEach(fn () => Fx::fakeRecordingsDisk());
afterEach(fn () => Fx::cleanupDisks());

/**
 * What each kind stands for, as the app does it.
 *
 * @return array<string, Closure(DeletionWorld): mixed>
 */
function deletedByThePerson(): array
{
    $workspaces = fn (): Workspaces => app(Workspaces::class);
    $change = fn (string $class): object => app($class);

    return [
        'account' => fn (DeletionWorld $w) => $change(AccountEraser::class)->erase($w->person),
        'workspace' => function (DeletionWorld $w) use ($workspaces, $change): void {
            $workspaces()->removeMember($w->team, $w->mate);
            $change(WorkspaceEraser::class)->erase($w->team, $w->person);
        },
        'project' => fn (DeletionWorld $w) => $change(ProjectTree::class)->delete($w->project, $w->person),
        'recording' => function (DeletionWorld $w): void {
            $w->recording->delete();
            $w->recording->purgeMedia();
        },
        'recording_trash' => fn (DeletionWorld $w) => $w->recording->delete(),
        'audio' => function (DeletionWorld $w) use ($change): void {
            $change(AudioBin::class)->trash($w->recording);
            $change(AudioBin::class)->purge($w->recording);
        },
        'audio_trash' => fn (DeletionWorld $w) => $change(AudioBin::class)->trash($w->recording),
        'screen' => fn (DeletionWorld $w) => $change(ScreenStore::class)->delete($w->screen),
        'file' => fn (DeletionWorld $w) => $change(ClientWorkspace::class)->deleteFile($w->file),
        'request_message' => fn (DeletionWorld $w) => $change(RequestSubmissionChanges::class)->delete($w->message, $w->person),
        'part_unfiled' => fn (DeletionWorld $w) => $change(RequestSubmissionChanges::class)->move($w->message, null, [$w->part->id], $w->person),
        'text_unfiled' => fn (DeletionWorld $w) => $change(RequestSubmissionChanges::class)->move($w->message, null, [RequestSubmissionView::MESSAGE_PART], $w->person),
        'part_gone' => function (DeletionWorld $w) use ($change): void {
            // Its stored original is lost, so nothing of it can go back to its message.
            Storage::disk('recordings')->delete((string) $w->partFile->path);
            $change(ClientWorkspace::class)->deleteFile($w->partFile);
        },
        'request_part' => fn (DeletionWorld $w) => $change(RequestSubmissionChanges::class)->removePart($w->message, $w->part->id, $w->person),
        'request_text' => fn (DeletionWorld $w) => $change(RequestSubmissionChanges::class)->removePart($w->message, RequestSubmissionView::MESSAGE_PART, $w->person),
        'prep' => fn (DeletionWorld $w) => AssistRecords::erasePrep($w->prep),
        'prep_item' => fn (DeletionWorld $w) => $change(AssistPrepWork::class)->deleteItem($w->prepItem),
        'saved_cv' => fn (DeletionWorld $w) => $change(AssistPrepWork::class)->deleteLibraryFile($w->cv),
        'assist_session' => fn (DeletionWorld $w) => AssistRecords::eraseSession($w->callAssistant),
        'picture' => fn (DeletionWorld $w) => $change(Avatars::class)->remove($w->person),
        'receipt' => fn (DeletionWorld $w) => $change(PaymentProofs::class)->remove($w->receipt),
        'contact' => fn (DeletionWorld $w) => $w->contact->delete(),
        'key_term' => fn (DeletionWorld $w) => $w->keyTerm->delete(),
        'memory_line' => fn (DeletionWorld $w) => $w->memoryLine->delete(),
        'own_rule' => fn (DeletionWorld $w) => ProjectFacts::of($w->project->id, (int) $w->project->workspace_id, $w->person->id)->removeRule($w->ownRule->id),
        'topic' => fn (DeletionWorld $w) => $w->topic->delete(),
        'fact' => fn (DeletionWorld $w) => $w->fact->delete(),
        'agreement' => fn (DeletionWorld $w) => ProjectFacts::of($w->project->id, (int) $w->project->workspace_id, $w->person->id)->takeBack($w->agreement->id),
        'place' => fn (DeletionWorld $w) => Where::say($w->project, null),
        'agreement_deleted' => fn (DeletionWorld $w) => $w->agreement->delete(),
        'filing_rule' => fn (DeletionWorld $w) => $change(FilingRules::class)->remove($w->filingRule),
        'label_list' => fn (DeletionWorld $w) => $change(LabelLists::class)->delete($w->list->workspace_id, $w->person->id, $w->list->label_key),
        'saved_view' => fn (DeletionWorld $w) => CurrentWorkspace::runAs($w->view->workspace_id, fn () => app(SavedViews::class)->delete($w->view->workspace_id, $w->person->id, $w->view->id), $w->person->id),
        'bookmark' => fn (DeletionWorld $w) => $w->bookmark->delete(),
        'call_rule' => fn (DeletionWorld $w) => $change(CallRules::class)->delete($w->person, $w->callRule->id),
        'declined_offers' => fn (DeletionWorld $w) => $change(CallRules::class)->forgetDeclined($w->person),
        'app_feedback' => fn (DeletionWorld $w) => $w->appFeedback->delete(),
        'ai_feedback' => fn (DeletionWorld $w) => $w->aiFeedback->delete(),
        'device' => fn (DeletionWorld $w) => $w->device->delete(),
        'passkey' => fn (DeletionWorld $w) => $w->passkey->delete(),
        'own_key' => fn (DeletionWorld $w) => $change(TranscriptionKeys::class)->forget($w->person),
        'sent_item' => fn (DeletionWorld $w) => $change(Teammates::class)->stopSharing($w->sent),
        'share_link' => fn (DeletionWorld $w) => $change(ShareLinks::class)->revoke($w->shareLink),
        'link_yes' => fn (DeletionWorld $w) => $change(LinkYes::class)->say($w->project, false),
        'request_link' => fn (DeletionWorld $w) => $change(RequestLinks::class)->revoke($w->requestLink),
        'invite_link' => fn (DeletionWorld $w) => $w->inviteLink->forceFill(['revoked_at' => now()])->save(),
        'agreement_link' => fn (DeletionWorld $w) => $change(AgreementLinks::class)->takeBack($w->agreement->id, (int) $w->project->workspace_id, $w->person->id),
        'invitation' => fn (DeletionWorld $w) => $w->invitation->delete(),
        'member' => fn (DeletionWorld $w) => $workspaces()->removeMember($w->team, $w->mate),
        'role_owner' => fn (DeletionWorld $w) => $workspaces()->setRole($w->team, $w->mate, WorkspaceRole::Owner),
        'role_admin' => fn (DeletionWorld $w) => $workspaces()->transfer($w->team, $w->person, $w->mate),
        'role_member' => function (DeletionWorld $w) use ($workspaces): void {
            $workspaces()->setRole($w->team, $w->mate, WorkspaceRole::Owner);
            $workspaces()->setRole($w->team, $w->person, WorkspaceRole::Member);
        },
        'role_viewer' => fn (DeletionWorld $w) => $workspaces()->setRole($w->team, $w->mate, WorkspaceRole::Viewer),
        'password' => fn (DeletionWorld $w) => $w->person->forceFill(['password' => Hash::make('a new one')])->save(),
        'google' => fn (DeletionWorld $w) => $w->person->forceFill(['google_id' => null])->save(),
        'staff' => fn (DeletionWorld $w) => $w->person->forceFill(['is_super_admin' => false])->save(),
        'support_access' => fn (DeletionWorld $w) => $w->person->forceFill(['support_access_until' => null])->save(),
        'email' => fn (DeletionWorld $w) => $w->person->forceFill(['email' => 'new@example.test'])->save(),
        'two_step' => fn (DeletionWorld $w) => $w->person->forceFill(['app_authentication_secret' => 'ANOTHERSECRET234'])->save(),
        'two_step_off' => fn (DeletionWorld $w) => $w->person->forceFill(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null])->save(),
        'recovery_codes' => fn (DeletionWorld $w) => $w->person->forceFill(['app_authentication_recovery_codes' => ['second hash']])->save(),
        'suspended' => fn (DeletionWorld $w) => $w->person->forceFill(['suspended_at' => now()])->save(),
        // The owner of a team cannot ask for it.
        'account_asked' => fn (DeletionWorld $w) => $change(AccountDeletion::class)->schedule($w->mate),
    ];
}

/**
 * Every row that is not the same in both, in words. Left out: what an update writes anyhow, what the end of every sign-in
 * changes, what the restore writes itself (the audit log, what waits for a speech company, which accounts stay closed), and
 * a list's minute for Undo.
 *
 * @param  array<string, list<array<string, mixed>>>  $site
 * @param  array<string, list<array<string, mixed>>>  $copy
 * @return list<string>
 */
function rowsThatDiffer(array $site, array $copy, DeletedKind $kind): array
{
    $tables = ['audit_events', 'personal_access_tokens', 'provider_deletions', 'jobs', 'migrations', 'label_list_undos'];
    $columns = ['updated_at', 'remember_token', 'signed_out_at', 'signed_out_by', 'storage_counted_at', ...match ($kind->key) {
        // Nobody knows the new one: the old one is ended, or the account stays closed until it is known whose it is.
        'password' => ['password', 'has_password'],
        'recovery_codes' => ['app_authentication_recovery_codes', 'recovery_codes_generated_at'],
        'email' => ['email', 'email_verified_at', 'suspended_at', 'suspended_reason'],
        'two_step' => ['app_authentication_secret', 'suspended_at', 'suspended_reason'],
        // What is left of a deleted one is an empty row.
        'prep' => ['delete_after', 'items_version'],
        default => [],
    }];
    $copy['settings'] = array_values(array_filter($copy['settings'], static fn (array $row): bool => $row['key'] !== RestoredAccounts::SETTING));
    $same = static function (string $column, mixed $there, mixed $here) use ($kind): bool {
        // In Trash the time counts on from the first time. What is gone for good only has to be gone.
        // Done again, a deletion is noted for the packs of the calls that run at that moment.
        if (($kind->back === null && str_ends_with($column, '_at')) || $column === 'facts_saved_ms') {
            return ($there === null) === ($here === null);
        }

        return unnamed($there) === unnamed($here);
    };
    $differ = [];
    foreach ($site as $table => $rows) {
        if (in_array($table, $tables, true)) {
            continue;
        }
        $key = static fn (array $row): string => (string) ($row['id'] ?? $row['key'] ?? json_encode($row));
        $there = collect($rows)->keyBy($key);
        $here = collect($copy[$table])->keyBy($key);
        // An Activity item about it was written the first time; nobody is told again.
        foreach ($table === 'notifications' ? [] : $there->diffKeys($here)->keys() as $id) {
            $differ[] = "{$table} {$id} is missing in the copy";
        }
        foreach ($here->diffKeys($there)->keys() as $id) {
            $differ[] = "{$table} {$id} is still in the copy";
        }
        foreach ($there->intersectByKeys($here) as $id => $row) {
            foreach ($row as $column => $value) {
                if (! in_array($column, $columns, true) && ! $same($column, $value, $here[$id][$column])) {
                    $differ[] = "{$table} {$id} {$column}: ".json_encode($value).' on the site, '.json_encode($here[$id][$column]).' in the copy';
                }
            }
        }
    }

    return $differ;
}

/** Without what is new each time it is written: a sealed file's own name (`<id>.<16 letters>.elr`), and when the call settings changed. */
function unnamed(mixed $value): mixed
{
    return is_string($value) ? preg_replace(['/\.[0-9a-f]{16}\.elr$/', '/"updated_at":"[^"]*"/'], ['.elr', ''], $value) : $value;
}

it('knows how to do every kind', function () {
    expect(array_values(array_diff(array_keys(DeletedKinds::all()), array_keys(deletedByThePerson()))))->toBe([], 'Add to deletedByThePerson() in this file how the app deletes or ends one of each of these kinds, and one to Support/DeletionWorld.')
        ->and(array_values(array_diff(array_keys(deletedByThePerson()), array_keys(DeletedKinds::all()))))->toBe([], 'App\Services\Deletions\DeletedKinds::all() does not have these kinds.');
});

it('is done again after a restore', function (string $kind) {
    $w = DeletionWorld::of('Ada');
    if ($kind === 'staff') {
        $w->person->forceFill(['is_super_admin' => true])->save();
    }
    $other = DeletionWorld::of('Ben');
    $backup = SiteBackup::make();

    $this->travel(3)->hours();
    CurrentWorkspace::bypass(fn () => deletedByThePerson()[$kind]($w));
    $this->artisan('storage:recount'); // as each night: a row that goes with another is not counted off at once
    [$site, $files] = [SiteBackup::rows(), SiteBackup::files()];
    $lines = collect(app(DeletionList::class)->files())->flatMap(fn (string $path): array => DeletionList::split((string) file_get_contents($path)))
        ->map(fn (string $line): ?DeletionLine => DeletionLine::parse($line));
    expect($lines->contains(null))->toBeFalse()->and($lines->pluck('kind')->all())->toContain($kind);

    $this->travel(1)->hours();
    $backup->restore();
    expect(SiteBackup::closed())->toBeTrue()->and(SiteBackup::rows())->not->toEqual($site);

    $this->artisan('echoledger:after-restore', ['--apply' => true, '--force' => true])->assertSuccessful();
    $this->artisan('storage:recount');

    expect(SiteBackup::closed())->toBeFalse()
        ->and(rowsThatDiffer($site, SiteBackup::rows(), DeletedKinds::all()[$kind]))->toBe([])
        ->and(array_map(unnamed(...), array_keys(SiteBackup::files())))->toEqualCanonicalizing(array_map(unnamed(...), array_keys($files)))
        ->and(User::query()->whereKey($other->person->id)->exists())->toBeTrue();
})->with(fn (): array => array_keys(deletedByThePerson()));
