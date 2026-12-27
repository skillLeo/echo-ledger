<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientAgreementAnswer;
use App\Models\ClientAgreementEvent;
use App\Models\ClientAgreementFile;
use App\Models\ClientAgreementLink;
use App\Models\ClientAgreementSignature;
use App\Models\ClientAgreementSigning;
use App\Models\ClientAgreementVoice;
use App\Models\ClientFact;
use App\Models\ClientRule;
use App\Models\ClientTopic;
use Closure;
use LogicException;
use Throwable;

/**
 * What is known about somebody, for "Export my data" (AccountExporter): the facts with the words they stand on and what they
 * are about, the person's own rules, and the agreements with their links and what the client answered. The rows of the
 * project's maker only.
 *
 * It asks for no switch: what is stored belongs to the person, whatever is switched on today. A fact from a call in Trash
 * waits with that call. No secret, fingerprint or address of a link is in it.
 */
final class KnownForExport
{
    /** @var array<string, true> the files with a row that could not be opened */
    private array $closed = [];

    private function __construct(private readonly Client $project) {}

    /** @return array{files: array<string, array<string, mixed>|list<array<string, mixed>>>, closed: list<string>} only files with something in them */
    public static function of(Client $project): array
    {
        $known = new self($project);
        $topics = $known->topics();
        $facts = $known->facts();
        $agreements = $known->agreements();
        $links = $known->links();
        $presses = $known->presses();
        $signings = $known->signings();
        $files = array_filter([
            'facts.json' => $topics === [] && $facts === [] ? [] : ['topics' => $topics, 'facts' => $facts],
            'rules.json' => $known->rules(),
            'agreements.json' => $agreements === [] && $links === [] ? [] : ['agreements' => $agreements, 'links' => $links, ...($presses === [] ? [] : ['presses' => $presses]), ...($signings === [] ? [] : ['to_sign' => $signings])],
        ]);

        return ['files' => $files, 'closed' => array_keys($known->closed)];
    }

    /** @return list<array<string, mixed>> */
    private function topics(): array
    {
        $rows = ClientTopic::acrossPeople()->where('client_id', $this->project->id)->where('user_id', $this->project->user_id)
            ->with(['covers' => fn ($covered) => $covered->withoutGlobalScopes()])->orderBy('created_at')->orderBy('id')->get();

        return $this->open('facts.json', $rows, fn (ClientTopic $topic): array => [
            'id' => $topic->id,
            'kind' => $topic->kind,
            'names' => $topic->names,
            'words' => $topic->words,
            'holds' => $topic->covers->modelKeys(),
            'named_by' => $topic->made_by,
            'confirmed_at' => $topic->confirmed_at?->toAtomString(),
            'answered_at' => $topic->answered_at?->toAtomString(),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function facts(): array
    {
        $calls = CaptureSession::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('user_id', $this->project->user_id)->select('id');
        $rows = ClientFact::acrossPeople()->ofProjectMaker($this->project)
            ->where(fn ($facts) => $facts->whereNull('capture_session_id')->orWhereIn('capture_session_id', $calls))
            ->orderBy('happened_at')->orderBy('start_ms')->orderBy('id')->get();

        return $this->open('facts.json', $rows, fn (ClientFact $fact): array => [
            'id' => $fact->id,
            'topic_id' => $fact->topic_id,
            'kind' => $fact->kind,
            'value' => $fact->value,
            'other_reading' => $fact->second,
            'status' => $fact->status,
            'closed_by' => $fact->closed_by,
            'outcome' => $fact->outcome,
            'outcome_at' => $fact->outcome_at?->toAtomString(),
            'quote' => $fact->quote,
            'said_by' => $fact->said_by,
            'speaker' => $fact->speaker,
            'yes' => $fact->answer,
            'language' => $fact->language,
            'happened_at' => $fact->happened_at?->toAtomString(),
            'source' => $fact->source_type,
            'recording_id' => $fact->capture_session_id,
            'start_ms' => $fact->start_ms,
            'end_ms' => $fact->end_ms,
            'file_id' => $fact->client_file_id,
            'page' => $fact->page,
            'line' => $fact->line_ref,
            'web_page' => $fact->source_url,
            'made_by' => $fact->made_by,
            'proof' => $fact->proof_state,
            'your_answer' => $fact->verdict,
            // False: a program read it, and the person has not looked at it yet.
            'checked' => $fact->isChecked(),
            'confirmed_at' => $fact->confirmed_at?->toAtomString(),
            'replaced_at' => $fact->replaced_at?->toAtomString(),
            'replaced_by' => $fact->replaced_by,
            'agreement_id' => $fact->agreement_id,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function rules(): array
    {
        $rows = ClientRule::acrossPeople()->where('client_id', $this->project->id)->where('user_id', $this->project->user_id)->orderBy('created_at')->orderBy('id')->get();

        return $this->open('rules.json', $rows, fn (ClientRule $rule): array => [
            'id' => $rule->id,
            'topic_id' => $rule->topic_id,
            'kind' => $rule->kind,
            'op' => $rule->op,
            'value' => $rule->value,
            'text' => $rule->text,
            'private' => $rule->private,
            'language' => $rule->language,
            'created_at' => $rule->created_at->toAtomString(),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function agreements(): array
    {
        $rows = ClientAgreement::acrossPeople()->where('client_id', $this->project->id)->where('user_id', $this->project->user_id)->orderBy('created_at')->orderBy('version')->orderBy('id')->get();

        return $this->open('agreements.json', $rows, fn (ClientAgreement $agreement): array => [
            'id' => $agreement->id,
            'first_version_id' => $agreement->root_id ?? $agreement->id,
            'version' => $agreement->version,
            'status' => $agreement->status,
            // A page both sides answer after a call: which kind, and on its first version where it stands.
            'page' => $agreement->kind,
            'page_state' => $agreement->page_state,
            'recording_id' => $agreement->capture_session_id,
            // What the card and the client's page show, in each language.
            'text' => $agreement->shown(),
            'about' => $agreement->points(),
            'lines' => $agreement->lines,
            'agreed_at' => $agreement->agreed_at?->toAtomString(),
            'sent_at' => $agreement->sent_at?->toAtomString(),
            'withdrawn_at' => $agreement->withdrawn_at?->toAtomString(),
            'client_answer' => $agreement->client_answer,
            'client_note' => $agreement->client_note,
            'client_answered_at' => $agreement->client_answered_at?->toAtomString(),
            'created_at' => $agreement->created_at->toAtomString(),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function links(): array
    {
        $rows = ClientAgreementLink::acrossPeople()->where('client_id', $this->project->id)->where('user_id', $this->project->user_id)
            ->with(['answers' => fn ($answers) => $answers->orderBy('created_at')->orderBy('id'), 'files' => fn ($files) => $files->withoutGlobalScopes()->whereNotNull('press')->orderBy('id')])->orderBy('created_at')->orderBy('id')->get();

        return $this->open('agreements.json', $rows, fn (ClientAgreementLink $link): array => [
            'first_version_id' => $link->agreement_id,
            'created_at' => $link->created_at->toAtomString(),
            'last_sent_at' => $link->last_sent_at->toAtomString(),
            'ends_at' => $link->ends_at->toAtomString(),
            'withdrawn_at' => $link->withdrawn_at?->toAtomString(),
            // Of a page after a call: whose link it is.
            'person' => $link->person,
            'language' => $link->language,
            'email' => $link->email,
            'phone_ends_in' => $link->last4,
            'asks_for_digits' => $link->locks,
            'sent_by' => $link->sent_by?->value,
            'said_sent_at' => $link->said_sent_at?->toAtomString(),
            'reminders' => $link->reminders,
            'answers' => $this->open('agreements.json', $link->answers, fn (ClientAgreementAnswer $answer): array => [
                'version_id' => $answer->agreement_id,
                'version' => $answer->version,
                'answer' => $answer->answer,
                'line' => $answer->line,
                'words' => $answer->words,
                'created_at' => $answer->created_at->toAtomString(),
            ]),
            // What they added to their changes on a page after a call; the files themselves lie in the folder "files".
            'files' => $this->open('agreements.json', $link->files, fn (ClientAgreementFile $file): array => [
                'name' => $file->name,
                'type' => $file->mime,
                'size_bytes' => $file->size_bytes,
                'sent_at' => $file->sent_at?->toAtomString(),
            ]),
            // That they said something instead of writing it. The words are theirs: what they sent of them stands in their answer.
            'voices' => $this->open('agreements.json', $link->voices, fn (ClientAgreementVoice $voice): array => ['said_at' => $voice->created_at->toAtomString()]),
        ]);
    }

    /** @return list<array<string, mixed>> what was pressed on each page after a call, in its order */
    private function presses(): array
    {
        $rows = ClientAgreementEvent::acrossPeople()->where('client_id', $this->project->id)->where('user_id', $this->project->user_id)->orderBy('agreement_id')->orderBy('n')->lazy(20);

        return $this->open('agreements.json', $rows, function (ClientAgreementEvent $row): array {
            $press = $row->press() ?? throw new LogicException("Press {$row->id} cannot be read.");

            return [
                'first_version_id' => $row->agreement_id,
                'version' => $row->version,
                'what' => $row->what,
                'who' => $press['who'],
                'said' => $press['data'] ?? null,
                'created_at' => $row->created_at->toAtomString(),
            ];
        });
    }

    /**
     * What was typed for each agreement to sign, and its signatures. The internet address of who signed is not in it: it is kept only
     * for the page of proof.
     *
     * @return list<array<string, mixed>>
     */
    private function signings(): array
    {
        $rows = ClientAgreementSigning::acrossPeople()->where('client_id', $this->project->id)->where('user_id', $this->project->user_id)->orderBy('created_at')->orderBy('id')->get();
        $signatures = ClientAgreementSignature::acrossPeople()->where('client_id', $this->project->id)->where('user_id', $this->project->user_id)->orderBy('created_at')->orderBy('id')->get()->groupBy('agreement_id');

        return $this->open('agreements.json', $rows, fn (ClientAgreementSigning $signing): array => [
            'first_version_id' => $signing->agreement_id,
            'made_from' => $signing->source_id,
            'made_from_version' => $signing->source_version,
            'people' => $signing->details['people'],
            'standard_sentences' => $signing->details['sentences'],
            'code_goes_to' => $signing->mail,
            'created_at' => $signing->created_at->toAtomString(),
            'signatures' => $this->open('agreements.json', $signatures->get($signing->agreement_id, []), static function (ClientAgreementSignature $row): array {
                $seal = json_decode($row->seal, true, flags: JSON_THROW_ON_ERROR);

                return ['version' => $row->version, 'who' => $row->person, 'name' => $seal['name'], 'signed_with' => $seal['hand'], 'known_by' => $seal['how'], 'code_sent_to' => $seal['to'], 'created_at' => $row->created_at->toAtomString()];
            }),
        ]);
    }

    /**
     * A row that cannot be opened never keeps the others from the person; the manifest names its file.
     *
     * @template TRow
     *
     * @param  iterable<TRow>  $rows
     * @param  Closure(TRow): array<string, mixed>  $shown
     * @return list<array<string, mixed>>
     */
    private function open(string $file, iterable $rows, Closure $shown): array
    {
        $open = [];
        foreach ($rows as $row) {
            try {
                $open[] = $shown($row);
            } catch (Throwable $e) {
                report($e);
                $this->closed[$file] = true;
            }
        }

        return $open;
    }
}
