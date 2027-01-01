<?php

declare(strict_types=1);

use App\Models\AccountExport;
use App\Models\AdminNote;
use App\Models\AiExport;
use App\Models\AppRelease;
use App\Models\AssistRelayCheck;
use App\Models\AssistSuggestion;
use App\Models\AssistTurn;
use App\Models\AssistUncharged;
use App\Models\AssistUsage;
use App\Models\AuditEvent;
use App\Models\CallDeclinedOffer;
use App\Models\CallNote;
use App\Models\ClientAgreementAnswer;
use App\Models\ClientAgreementCode;
use App\Models\ClientAgreementEvent;
use App\Models\ClientAgreementFile;
use App\Models\ClientAgreementPaper;
use App\Models\ClientAgreementSignature;
use App\Models\ClientAgreementSignedPaper;
use App\Models\ClientAgreementSigning;
use App\Models\ClientAgreementVoice;
use App\Models\ClientBrief;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\ClientPageCheck;
use App\Models\ClientPageDraft;
use App\Models\ClientRule;
use App\Models\ClientSentences;
use App\Models\ClientTopic;
use App\Models\ConnectedApp;
use App\Models\Credential;
use App\Models\DevicePairingCode;
use App\Models\DeviceReport;
use App\Models\DeviceSignInCode;
use App\Models\EmailCode;
use App\Models\EngineRun;
use App\Models\FreemiusLicense;
use App\Models\InterfaceFlag;
use App\Models\KnownBrowser;
use App\Models\LabelColor;
use App\Models\LabelListUndo;
use App\Models\LiveTokenAnswer;
use App\Models\MadadCall;
use App\Models\MadadCheckNumber;
use App\Models\MadadNumber;
use App\Models\MadadScreenNumber;
use App\Models\MissedRecording;
use App\Models\Plan;
use App\Models\PracticeSpeechGrant;
use App\Models\PromoCode;
use App\Models\PromoCodeUse;
use App\Models\ProviderDeletion;
use App\Models\ProviderRequest;
use App\Models\Recording;
use App\Models\RequestSend;
use App\Models\RetranscribeJob;
use App\Models\SessionLabel;
use App\Models\SessionOpen;
use App\Models\Setting;
use App\Models\ShareCheckResult;
use App\Models\ShareLinkView;
use App\Models\StaffRole;
use App\Models\StorageAddon;
use App\Models\StorageBonus;
use App\Models\StorageDeletion;
use App\Models\SttGrant;
use App\Models\SttRefusal;
use App\Models\Transcript;
use App\Models\TranscriptLineRecords;
use App\Models\TranscriptRevision;
use App\Models\UnsavedCall;
use App\Models\UpgradeRequest;
use App\Models\UsageLedgerEntry;
use App\Models\UserAddon;
use App\Models\WebhookEvent;
use App\Services\Backup\Backups;
use App\Services\Deletions\DeletedKind;
use App\Services\Deletions\DeletedKinds;
use Illuminate\Database\Eloquent\Model;
use Tests\Feature\Deletions\Support\BulkQueries;

/*
| Red here? You added something people can delete, end or take back, or a new way to do it. After a restore from a backup it
| would be there again, unless the list of deletions knows it. One entry in App\Services\Deletions\DeletedKinds::all() is
| all it takes: the model, and how one is deleted (DeletedKind::deleted()) or ended (DeletedKind::ended()). AfterRestoreKindsTest
| then asks for an example. Something nobody deletes alone gets its reason here instead.
*/

/**
 * Models without a kind of their own, and why.
 *
 * @return array<class-string<Model>, string>
 */
function modelsWithoutAKind(): array
{
    $sameContent = 'part of something that has a kind: it goes with it, and nobody deletes it alone';
    $signIn = 'a way in: after a restore everyone is signed out and every code is ended';
    $byDate = 'kept for a time only, then cleared by its own date, in a restored copy too';
    $server = 'the server\'s own: settings, prices and counts, nothing of a person';
    $books = 'what was used, paid or given: kept, and erased only with its account';

    return [
        AssistSuggestion::class => $sameContent,
        AssistTurn::class => $sameContent,
        CallNote::class => $sameContent,
        ClientAgreementAnswer::class => $sameContent.' (what a client answered through a link)',
        ClientAgreementEvent::class => $sameContent.' (what was pressed on a page after a call; it is only added to)',
        ClientAgreementCode::class => $sameContent.' (the mark of a code to sign, over after ten minutes)',
        ClientAgreementSignature::class => $sameContent.' (a signature; it is only added to)',
        ClientAgreementSigning::class => $sameContent.' (what an agreement to sign was made from)',
        ClientAgreementPaper::class => $sameContent.' (the PDF of an agreed page; it is made once and never changed)',
        ClientAgreementSignedPaper::class => $sameContent.' (the PDF of a signed agreement; it is made once and never changed)',
        ClientBrief::class => $sameContent,
        ClientFactSource::class => $sameContent.' (that a call or a file was read for facts)',
        ClientAgreementFile::class => 'goes with the project of its page, which is erased again; one that was never sent is cleared by its date, in a restored copy too',
        ClientAgreementVoice::class => 'goes with the project of its page, which is erased again; its sound is cleared within the hour and its words after two days, in a restored copy too',
        ClientPageDraft::class => $sameContent.' (a page after a call while it is prepared, made from the words of the call)',
        ClientPageCheck::class => 'the same row as ClientPageDraft: the column that only its owner writes',
        ClientSentences::class => $sameContent.' (what to begin a call with, made from the facts of the project)',
        EngineRun::class => $sameContent.' (a run of “Compare engines”, beside its recording)',
        Recording::class => $sameContent.' (its audio alone is the kind `audio`)',
        Transcript::class => $sameContent.' (a second version holds the same words again)',
        TranscriptLineRecords::class => $sameContent.' (the last record of each line of a call)',
        TranscriptRevision::class => $sameContent,
        ShareLinkView::class => $sameContent,
        CallDeclinedOffer::class => 'forgotten all at once: the kind `declined_offers`, by its person',
        LabelColor::class => 'the colour of a label, no more',
        SessionLabel::class => 'a label taken off a recording is a change of it; a deleted list is the kind `label_list`',
        SessionOpen::class => 'whether a recording was opened, no more',

        ConnectedApp::class => $signIn,
        DevicePairingCode::class => $signIn,
        DeviceSignInCode::class => $signIn,
        EmailCode::class => $signIn,
        KnownBrowser::class => 'only decides whether a sign-in is told by email',

        AccountExport::class => $byDate,
        AiExport::class => $byDate,
        DeviceReport::class => $byDate,
        LabelListUndo::class => $byDate,
        MadadCall::class => $byDate.' (ids, times and cents of a call with captions)',
        MissedRecording::class => $byDate,
        PracticeSpeechGrant::class => $byDate,
        RequestSend::class => $byDate,
        RetranscribeJob::class => $byDate,
        ShareCheckResult::class => $byDate,
        UnsavedCall::class => $byDate.' (that a call read without saving was running: nothing of the call)',

        AdminNote::class => $books,
        AssistUncharged::class => $books,
        AssistUsage::class => $books,
        AuditEvent::class => $books,
        FreemiusLicense::class => $books,
        PromoCodeUse::class => $books,
        StorageBonus::class => $books,
        SttGrant::class => $books,
        UpgradeRequest::class => $books.' (a receipt taken back is the kind `receipt`)',
        UsageLedgerEntry::class => $books,
        UserAddon::class => $books,

        AppRelease::class => $server,
        AssistRelayCheck::class => $server,
        Credential::class => $server,
        InterfaceFlag::class => $server,
        LiveTokenAnswer::class => $server,
        MadadCheckNumber::class => $server,
        MadadNumber::class => $server,
        MadadScreenNumber::class => $server,
        Plan::class => $server,
        PromoCode::class => $server,
        ProviderRequest::class => $server,
        Setting::class => $server,
        StaffRole::class => $server.' (one that someone has cannot be deleted; taking it from them is the kind `staff`)',
        StorageAddon::class => $server,
        SttRefusal::class => $server,
        WebhookEvent::class => $server,
        ProviderDeletion::class => 'a delete still to be done: done again, it finds nothing',
        StorageDeletion::class => 'a delete still to be done: done again, it finds nothing',
    ];
}

/** @return list<class-string<Model>> the models that have a kind */
function modelsWithAKind(): array
{
    return array_values(array_unique(array_map(static fn (DeletedKind $kind): string => $kind->model, array_values(DeletedKinds::all()))));
}

it('has a kind for every model, or a reason why it needs none', function () {
    $models = array_map(static fn (string $file): string => 'App\\Models\\'.basename($file, '.php'), glob(app_path('Models/*.php')) ?: []);
    $known = [...modelsWithAKind(), ...array_keys(modelsWithoutAKind())];

    expect(array_values(array_diff($models, $known)))->toBe([], 'Add one entry for each of these models to App\Services\Deletions\DeletedKinds::all(), DeletedKind::deleted() if people '
        .'delete one or DeletedKind::ended() if one is ended or taken back, or write in modelsWithoutAKind() in this file why it needs none.')
        ->and(array_values(array_diff($known, $models)))->toBe([], 'These models are gone: take them out of modelsWithoutAKind() in this file or out of App\Services\Deletions\DeletedKinds::all().')
        ->and(array_values(array_intersect(modelsWithAKind(), array_keys(modelsWithoutAKind()))))->toBe([], 'These have a kind after all: take them out of modelsWithoutAKind() in this file.');
});

it('writes only kinds it can do again', function () {
    $written = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
        preg_match_all('/DeletionList::note(?:Id)?\(\'([^\']*)\'/', (string) file_get_contents((string) $file), $found);
        $written = [...$written, ...$found[1]];
    }

    expect($written)->not->toBe([])
        ->and(array_values(array_diff(array_unique($written), array_keys(DeletedKinds::all()))))->toBe([], 'The app writes lines of these kinds: add each to App\Services\Deletions\DeletedKinds::all(), or a restore stops at them.');
});

it('has a kind for every folder of stored files', function () {
    $folders = (new ReflectionClassConstant(Backups::class, 'ENCRYPTED_FOLDERS'))->getValue();
    $kinds = [
        'files/' => 'audio', 'screens/' => 'screen', 'client-files/' => 'file', 'payment-proofs/' => 'receipt', 'avatars/' => 'picture',
        'assist-library/' => 'saved_cv', 'assist-prep/' => 'prep_item', 'request-held/' => 'request_message', 'page-files/' => 'project',
    ];

    expect(array_diff($kinds, array_keys(DeletedKinds::all())))->toBe([])
        ->and(array_values(array_diff($folders, array_keys($kinds))))->toBe([], 'A new folder of stored files: name the kind of App\Services\Deletions\DeletedKinds::all() that erases them in this test.');
});

it('writes a line where rows are deleted by a query, which tells no model event', function () {
    $withTheAccount = 'goes with the account, which is erased again';
    $what = 'A query that deletes rows tells nobody: write the line beside it with App\Services\Deletions\DeletionList::note() or noteId(), then add the place here with a word on who writes the line, or why none is needed.';

    expect(BulkQueries::deleting(modelsWithAKind()))->toEqual(array_map(count(...), [
        'Services/Accounts/AccountEraser.php: AiFeedback' => [$withTheAccount],
        'Services/Accounts/AccountEraser.php: AppFeedback' => [$withTheAccount],
        'Services/Accounts/AccountEraser.php: AssistSession' => [$withTheAccount],
        'Services/Accounts/AccountEraser.php: CallRule' => [$withTheAccount],
        'Services/Accounts/AccountEraser.php: ClientMemoryItem' => [$withTheAccount],
        'Services/Accounts/AccountEraser.php: LabelList' => [$withTheAccount],
        'Services/Accounts/AccountEraser.php: WorkspaceInvitation' => [$withTheAccount],
        'Services/Accounts/ErasedPeople.php: WorkspaceInvitation' => ['accepted, so read by nobody, in a restored copy too; its person\'s account is gone'],
        'Services/Assist/AssistRecords.php: ClientMemoryItem' => ['goes with the session, which is erased again'],
        'Services/Assist/AssistReport.php: ClientMemoryItem' => ['made anew from the same call'],
        'Services/CallRules.php: CallRule' => ['a rule that got this one\'s name takes its place'],
        'Services/ClientAi/ClientWorkspace.php: ClientMemoryItem' => ['made anew from the same call'],
        'Services/Madad/ProjectFacts.php: ClientFact' => ['what an earlier reading of these words found and nobody answered: the next reading takes its place, nobody deleted it'],
        'Services/Madad/ProjectFacts.php: ClientTopic' => ['named by nothing but a call that went to another file: a restored copy has the call, and what was read in it, where they were'],
        'Services/Screens/ScreenStore.php: Screen' => ['delete() writes the line', 'eraseFor() goes with the recording'],
        'Services/TempFileSweeper.php: RequestUpload' => ['never sent: cleared by its date, in a restored copy too'],
        'Services/Workspaces/WorkspaceEraser.php: WorkspaceMember' => ['goes with the workspace, which is erased again'],
        'Services/Workspaces/Workspaces.php: WorkspaceMember' => ['removeMember() writes the line'],
    ]), $what);
});

it('sees a query behind a class\'s own way to its rows, and no row that is there as a model', function () {
    $code = <<<'PHP'
        <?php
        $this->rows(ClientFact::class)->whereNull('seen_at')->delete();
        $this->rows(\App\Models\ClientRule::class)->where('text', '')->delete();
        $this->rows(ClientTopic::class)->firstOrFail()->delete();
        $this->one(ClientTopic::class, $id)->delete();
        $this->rows(Client::class)->delete();
        PHP;

    expect(BulkQueries::deleting([ClientFact::class, ClientRule::class, ClientTopic::class], ['Door.php' => $code]))->toBe(['Door.php: ClientFact' => 1, 'Door.php: ClientRule' => 1]);
});

it('writes a line where something ends by a query or a quiet save, which tell no model event', function () {
    $told = 'a model of its own: its event tells it';
    $again = 'DeletedKinds itself, putting a restored copy right';
    $what = 'A query that ends something, or a quiet save, tells nobody: write the line beside it with App\Services\Deletions\DeletionList::note() or noteId(), then add the place here with a word on who writes the line, or why none is needed.';

    expect(BulkQueries::changing([
        ...array_merge(...array_map(static fn (DeletedKind $kind): array => $kind->columns, array_values(DeletedKinds::all()))),
        'deleted_at', 'media_erased_at', 'avatar_version', 'role',
    ]))->toEqual(array_map(count(...), [
        'Models/CaptureSession.php: media_erased_at' => ['purgeMedia() writes the line'],
        'Services/Accounts/AccountEraser.php: revoked_at' => ['the invite links the account made: it is erased again'],
        'Services/Accounts/Avatars.php: avatar_version' => ['remove() writes the line', 'a new picture'],
        'Services/Deletions/DeletedKinds.php: audio_deleted_at' => [$again],
        'Services/Deletions/DeletedKinds.php: deleted_at' => [$again],
        'Services/Deletions/DeletedKinds.php: message_removed_at' => [$again, $again],
        'Services/Deletions/DeletedKinds.php: removed_at' => [$again, $again],
        'Services/Madad/AgreementLinks.php: withdrawn_at' => [$told],
        'Services/Madad/PageLinks.php: withdrawn_at' => [$told],
        'Services/Madad/ProjectFacts.php: withdrawn_at' => [$told],
        'Services/Madad/Sending/SendPage.php: email' => ['the address the owner typed is kept, and none is ever taken away'],
        'Services/RetentionPolicy.php: audio_deleted_at' => ['moveGuarded() writes the line'],
        'Services/RetentionPolicy.php: deleted_at' => ['moveGuarded() tells the model\'s events itself'],
        'Services/ShareLinks.php: revoked_at' => [$told],
        'Services/Sharing/RequestLinks.php: client_file_id' => ['into a project, for the first time'],
        'Services/Sharing/RequestLinks.php: revoked_at' => [$told],
        'Services/Sharing/RequestSubmissionFiling.php: client_file_id' => ['into a project; store() writes the line when it had left one'],
        'Services/Sharing/RequestSubmissionFiling.php: message_file_id' => ['into a project; storeMessage() writes the line when it had left one'],
        'Services/Workspaces/Workspaces.php: revoked_at' => [$told, $told],
        'Services/Workspaces/Workspaces.php: role' => ['setRole() writes the line', 'ownerAfter() writes the new owner\'s', 'the other one\'s account is erased again',
            'transfer() writes the new owner\'s', 'and the old one\'s'],
        'Services/Workspaces/Workspaces.php: withdrawn_at' => [$told],
    ]), $what);
});
