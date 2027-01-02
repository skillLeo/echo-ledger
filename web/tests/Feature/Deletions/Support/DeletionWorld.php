<?php

declare(strict_types=1);

namespace Tests\Feature\Deletions\Support;

use App\Enums\WorkspaceRole;
use App\Models\AiFeedback;
use App\Models\AppFeedback;
use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\CallDeclinedOffer;
use App\Models\CallRule;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientAgreementAnswer;
use App\Models\ClientAgreementLink;
use App\Models\ClientContact;
use App\Models\ClientFact;
use App\Models\ClientFile;
use App\Models\ClientKeyterm;
use App\Models\ClientMemoryItem;
use App\Models\ClientRule;
use App\Models\ClientTopic;
use App\Models\Device;
use App\Models\FilingRule;
use App\Models\LabelList;
use App\Models\Passkey;
use App\Models\RequestLink;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\SavedView;
use App\Models\Screen;
use App\Models\SentItem;
use App\Models\SessionMarker;
use App\Models\ShareLink;
use App\Models\Transcript;
use App\Models\UpgradeRequest;
use App\Models\UpgradeRequestProof;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceInviteLink;
use App\Services\Accounts\Avatars;
use App\Services\Library\SavedViews;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\Where;
use App\Services\ShareLinks;
use App\Services\Sharing\RequestLinks;
use App\Services\Storage\RecordingFiles;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__, 2).'/Facts/Support/fact_world.php';

/** One person with one of everything a person can delete, end or take back, and the team they own. */
final class DeletionWorld
{
    public User $person;

    public Device $device;

    public Client $project;

    public ClientContact $contact;

    public ClientKeyterm $keyTerm;

    public ClientMemoryItem $memoryLine;

    /** What the project knows: a topic with a fact of the recording and one of the file, a rule of the person's own, an agreement a client answered through its link, and where the other side is. */
    public ClientTopic $topic;

    public ClientFact $fact;

    public ClientRule $ownRule;

    public ClientAgreement $agreement;

    public ClientAgreementLink $agreementLink;

    public FilingRule $filingRule;

    public ClientFile $file;

    public CaptureSession $recording;

    public Screen $screen;

    public SessionMarker $bookmark;

    public LabelList $list;

    public SavedView $view;

    public ShareLink $shareLink;

    public RequestLink $requestLink;

    public RequestSubmission $message;

    public RequestUpload $part;

    public ClientFile $partFile;

    public SentItem $sent;

    public UpgradeRequestProof $receipt;

    public AssistPrep $prep;

    public AssistPrepItem $prepItem;

    public AssistLibraryFile $cv;

    public AssistSession $callAssistant;

    public CallRule $callRule;

    public AppFeedback $appFeedback;

    public AiFeedback $aiFeedback;

    public Passkey $passkey;

    /** A workspace of the person's own beside their first, with a recording and a project in it. */
    public Workspace $team;

    /** Someone in the team who joined after the person. */
    public User $mate;

    public WorkspaceInvitation $invitation;

    public WorkspaceInviteLink $inviteLink;

    public static function of(string $name): self
    {
        $w = new self;
        $w->person = Fx::user(['name' => $name]);
        $w->person->forceFill(['google_id' => 'google-'.$name, 'avatar_version' => now()->getTimestamp(), 'support_access_until' => now()->addDays(30),
            'transcription_key' => 'gsk_'.str_repeat('a', 30), 'transcription_key_provider' => 'groq', 'transcription_key_last4' => 'aaaa',
            'app_authentication_secret' => Fx::STAFF_TOTP_SECRET, 'app_authentication_recovery_codes' => ['first hash', 'second hash']])->save();
        foreach (Avatars::paths($w->person->id, (int) $w->person->avatar_version) as $path) {
            Storage::disk('recordings')->put($path, 'picture');
        }
        [$id, $ws] = [$w->person->id, (int) $w->person->current_workspace_id];
        $w->device = Fx::device($w->person);
        Fx::token($w->device);

        $w->project = Fx::client($w->person, $name.'\'s project');
        $w->project->forceFill(['link_yes_at' => now()])->save();
        $w->contact = ClientContact::query()->create(['client_id' => $w->project->id, 'name' => 'Omar', 'phone' => '+923001234567']);
        $w->keyTerm = ClientKeyterm::query()->create(['client_id' => $w->project->id, 'term' => 'Nightingale']);
        $w->memoryLine = ClientMemoryItem::query()->create(['workspace_id' => $ws, 'client_id' => $w->project->id, 'kind' => 'decision', 'text' => 'Launch in May', 'happened_on' => '2026-12-01', 'source_type' => 'user']);
        $w->filingRule = FilingRule::query()->create(['workspace_id' => $ws, 'user_id' => $id, 'client_id' => $w->project->id, 'kind' => 'title', 'value' => 'shipment', 'match_value' => 'shipment']);
        $w->file = self::file($w, 'notes.pdf');

        $w->recording = Fx::session($w->person, $w->device, ['title' => $name.'\'s call', 'client_id' => $w->project->id]);
        Fx::readyRecording($w->recording, $name.' audio');
        $transcript = Fx::transcript($w->recording, $name.' said this');
        self::knownOf($w, $transcript);
        $w->screen = Screen::query()->create(['workspace_id' => $ws, 'capture_session_id' => $w->recording->id, 'at_ms' => 1000, 'width' => 1, 'height' => 1,
            'trigger' => 'manual', 'sha256' => str_repeat('b', 64), 'mime' => 'image/png', 'bytes' => 1]);
        $w->screen->forceFill(['image_path' => 'screens/'.$w->screen->id.'.elr', 'thumb_path' => 'screens/'.$w->screen->id.'-thumb.elr'])->save();
        Storage::disk('recordings')->put((string) $w->screen->image_path, 'screen');
        Storage::disk('recordings')->put((string) $w->screen->thumb_path, 'thumb');
        $w->bookmark = SessionMarker::query()->create(['capture_session_id' => $w->recording->id, 'at_ms' => 1000, 'note' => 'Here', 'source' => 'device']);
        $w->list = LabelList::query()->create(['workspace_id' => $ws, 'user_id' => $id, 'label_key' => 'clients', 'name' => 'Clients', 'color' => '#e15f5f', 'position' => 0]);
        $view = app(SavedViews::class)->create($ws, $id, ['name' => 'Long calls', 'filters' => ['labels' => ['op' => 'is', 'values' => ['clients']]]])['view'];
        $w->view = $view instanceof SavedView ? $view : SavedView::query()->withoutGlobalScopes()->findOrFail($view['id']);

        $w->shareLink = app(ShareLinks::class)->create($w->recording, 7 * 86_400, null, false, $name)['link'];
        $w->requestLink = app(RequestLinks::class)->create($ws, $id, $w->project, 'Send me the order', null, 20, 100)['link'];
        $w->message = RequestSubmission::acrossPeople()->create(['request_link_id' => $w->requestLink->id, 'workspace_id' => $ws, 'user_id' => $id,
            'client_id' => $w->project->id, 'sender_name' => 'Ahmed', 'message_html' => '<p>The order</p>', 'message_text' => 'The order', 'message_chars' => 9]);
        $w->partFile = self::file($w, 'order.pdf', $w->message);
        $w->part = RequestUpload::query()->create(['request_link_id' => $w->requestLink->id, 'request_submission_id' => $w->message->id, 'kind' => 'file', 'part' => 'document',
            'name' => 'order.pdf', 'size_bytes' => 9, 'sha256' => str_repeat('a', 64), 'status' => 'ready', 'mime' => 'application/pdf', 'client_file_id' => $w->partFile->id]);
        $messageFile = self::file($w, 'Message from Ahmed.txt', $w->message);
        $w->message->forceFill(['message_file_id' => $messageFile->id])->save();
        $w->sent = SentItem::query()->create(['workspace_id' => $ws, 'from_user_id' => $id, 'to_user_id' => Fx::user()->id, 'kind' => 'session',
            'capture_session_id' => $w->recording->id, 'title' => 'For you', 'sent_at' => now()]);

        $request = UpgradeRequest::query()->create(['user_id' => $id, 'workspace_id' => $ws, 'plan' => 'pro', 'status' => UpgradeRequest::PENDING]);
        $w->receipt = UpgradeRequestProof::query()->create(['upgrade_request_id' => $request->id, 'user_id' => $id, 'kind' => 'image', 'mime' => 'image/webp', 'name' => 'receipt.png',
            'bytes' => 1, 'sha256' => str_repeat('c', 64), 'path' => "payment-proofs/{$id}.elr", 'thumb_path' => "payment-proofs/{$id}-thumb.elr"]);
        Storage::disk('recordings')->put("payment-proofs/{$id}.elr", 'receipt');
        Storage::disk('recordings')->put("payment-proofs/{$id}-thumb.elr", 'thumb');

        $w->prep = AssistPrep::query()->create(['workspace_id' => $ws, 'user_id' => $id, 'meeting_type' => 'interview', 'title' => 'Interview', 'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
        $w->prepItem = AssistPrepItem::query()->create(['assist_prep_id' => $w->prep->id, 'workspace_id' => $ws, 'user_id' => $id, 'section' => 'job', 'kind' => 'text', 'text' => 'The job', 'status' => 'ready']);
        $w->cv = AssistLibraryFile::query()->create(['workspace_id' => $ws, 'user_id' => $id, 'name' => 'cv.txt', 'mime' => 'text/plain', 'size_bytes' => 10, 'text' => 'My CV', 'status' => 'ready']);
        $w->callAssistant = AssistSession::query()->create(['workspace_id' => $ws, 'user_id' => $id, 'device_id' => $w->device->id, 'mode' => 'fast', 'platform' => 'android',
            'status' => 'ended', 'started_at' => now()->subHour(), 'ended_at' => now(), 'summary' => 'They agreed']);
        AssistTurn::query()->create(['assist_session_id' => $w->callAssistant->id, 'client_ref' => $name.'-1', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 10, 'text' => 'Can you start in May?']);

        $w->callRule = CallRule::query()->create(['user_id' => $id, 'kind' => 'contact', 'match_key' => '+923009990001', 'number' => '+923009990001', 'name' => 'Omar', 'action' => 'dont_record']);
        CallDeclinedOffer::query()->create(['user_id' => $id, 'kind' => 'contact', 'number' => '+923009990002', 'name' => 'Sara', 'match_key' => '+923009990002', 'declined_at' => now()]);
        $w->appFeedback = AppFeedback::query()->create(['user_id' => $id, 'kind' => 'problem', 'message' => 'It stops', 'platform' => 'web']);
        $w->aiFeedback = AiFeedback::query()->create(['user_id' => $id, 'surface' => 'ask', 'client' => 'android', 'rating' => 'up']);
        $w->passkey = Passkey::query()->create(['user_id' => $id, 'name' => 'Phone', 'credential_id' => 'credential-'.$name, 'credential' => '{}']);

        $w->team = app(Workspaces::class)->createFor($w->person, $name.'\'s team');
        $w->mate = Fx::user();
        app(Workspaces::class)->addMember($w->team, $w->mate, WorkspaceRole::Member);
        $w->invitation = WorkspaceInvitation::query()->create(['workspace_id' => $w->team->id, 'email' => 'later-'.strtolower($name).'@example.test', 'role' => 'member',
            'token_hash' => hash('sha256', 'invitation-'.$name), 'invited_by' => $id, 'expires_at' => now()->addMonth()]);
        $w->inviteLink = WorkspaceInviteLink::query()->create(['workspace_id' => $w->team->id, 'role' => 'member', 'token_hash' => hash('sha256', 'join-'.$name),
            'created_by' => $id, 'expires_at' => now()->addMonth()]);
        // In the team too, so its end has something to erase.
        Fx::readyRecording(CaptureSession::factory()->create(['user_id' => $id, 'workspace_id' => $w->team->id, 'title' => 'In the team']), $name.' team audio');
        Client::query()->create(['user_id' => $id, 'workspace_id' => $w->team->id, 'name' => 'Team project', 'color' => '#8B5CF6']);
        $w->person->refresh();

        return $w;
    }

    private static function knownOf(self $w, Transcript $transcript): void
    {
        Where::say($w->project, ['country' => 'AE', 'city' => null]);
        $of = ['client' => $w->project, 'session' => $w->recording, 'transcript' => $transcript, 'file' => $w->file];
        $w->topic = factsTopic($of);
        $w->fact = factsFact($of, ['topic_id' => $w->topic->id]);
        factsDocumentFact($of, ['topic_id' => $w->topic->id]);
        factsFact($of, ['source_type' => 'user', 'made_by' => 'user', 'confirmed_at' => now(), 'capture_session_id' => null, 'transcript_id' => null]);
        factsSource($of);
        $w->ownRule = factsRule($of, ['topic_id' => $w->topic->id]);
        $w->agreement = factsAgreement($of, ['status' => 'sent', 'sent_at' => now()]);
        $w->agreementLink = app(AgreementLinks::class)->make($w->agreement->id, $w->project->id, (int) $w->project->workspace_id, $w->person->id)['link'];
        ClientAgreementAnswer::query()->create(['link_id' => $w->agreementLink->id, 'agreement_id' => $w->agreement->id, 'version' => 1, 'fingerprint' => $w->agreement->text_hash,
            'answer' => 'different', 'line' => 0, 'words' => 'Not 5,000', 'code_hash' => hash('sha256', 'answer-'.$w->person->id)]);
    }

    private static function file(self $w, string $name, ?RequestSubmission $from = null): ClientFile
    {
        $file = ClientFile::query()->create(['workspace_id' => (int) $w->person->current_workspace_id, 'user_id' => $w->person->id, 'client_id' => $w->project->id, 'name' => $name,
            'mime' => 'application/pdf', 'size_bytes' => 9, 'status' => 'ready', 'text' => 'Words of '.$name]);
        $path = 'client-files/'.$w->project->id.'/'.$file->id.'.elr';
        $plain = RecordingFiles::tempPath('deletions-test');
        file_put_contents($plain, 'Words of '.$name);
        app(RecordingFiles::class)->encryptInto($plain, $path, $file->id);
        @unlink($plain);
        $file->forceFill(['path' => $path, 'request_submission_id' => $from?->id])->save();

        return $file;
    }
}
