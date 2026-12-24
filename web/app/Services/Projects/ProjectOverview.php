<?php

declare(strict_types=1);

namespace App\Services\Projects;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Jobs\RefreshClientBriefJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientBrief;
use App\Models\ClientFile;
use App\Models\ClientMemoryItem;
use App\Models\Transcript;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * A project's Overview tab (docs/API.md "GET /api/clients/{id}/overview", 2.0.0-cd): a summary read from the brief and
 * memory the AI already keeps (reading it costs nothing), the newest items and the counts. Opening it may start the first
 * brief, at most once a day per project, only for a caller that may write and only while the project's AI can run.
 */
final class ProjectOverview
{
    /** Newest items, and memory lines of each kind, at most. */
    public const RECENT = 5;

    public const LINES = 5;

    public function __construct(private readonly ClientWorkspace $workspace, private readonly PlanLimits $plans, private readonly InterfaceFlags $flags) {}

    /**
     * @param  bool  $mayWrite  the caller's token also has `sessions:write`
     * @return array<string, mixed>
     */
    public function payload(Client $client, bool $mayWrite): array
    {
        $client = ProjectLooks::loadActivity($client->loadCount('captureSessions'));
        $ai = $this->aiOn($client);
        // Since 2.0.0-cc, while request messages are on for its maker: what came through its request links.
        $submissions = $client->user instanceof User && $this->flags->active(InterfaceFlags::REQUEST_MESSAGES, $client->user, $client->workspace_id);

        return [
            'summary' => $ai ? $this->summary($client, $mayWrite) : null,
            'recent' => $this->recent($client, $submissions),
            'stats' => [
                'recordings' => (int) $client->getAttribute('capture_sessions_count'),
                'files' => (int) $client->getAttribute('files_count'),
                'submissions' => $submissions ? $this->submissions($client)->count() : 0,
                'last_activity_at' => ProjectLooks::lastActivity($client)?->toAtomString(),
            ],
            'ai' => $ai ? 'on' : 'off',
        ];
    }

    /**
     * Whether the project's AI can run now: its `ai_notes`, the plan's AI notes, an AI key, the admin's switch, the
     * month's pause and the workspace's budget.
     */
    public function aiOn(Client $client): bool
    {
        if ($client->ai_notes === false || ! $this->plans->allows($client->workspace_id, 'ai_notes', $client->user_id)) {
            return false;
        }
        try {
            $this->workspace->assertCanSpend($client->workspace_id);
        } catch (ApiError) {
            return false;
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function summary(Client $client, bool $mayWrite): array
    {
        $brief = ClientBrief::query()->where('client_id', $client->id)->first();
        $status = match (true) {
            $brief?->status === 'working' => 'working',
            $brief !== null && self::written($brief) => 'ready',
            default => 'none',
        };
        if ($status === 'none' && $mayWrite && $this->hasMaterial($client) && Cache::add('project-overview-brief:'.$client->id, true, now()->addDay())) {
            $brief ??= new ClientBrief(['client_id' => $client->id]);
            $brief->fill(['workspace_id' => $client->workspace_id, 'sections' => $brief->sections ?? ClientBrief::emptySections(), 'status' => 'working', 'error' => null])->save();
            RefreshClientBriefJob::dispatch($client->id);
            $status = 'working';
        }
        $goal = $brief !== null ? trim((string) (ClientBrief::clean($brief->sections)['goal'] ?? '')) : '';

        return [
            'status' => $status,
            'what_it_is' => $goal !== '' ? $goal : null,
            'open_items' => $this->lines($client, 'question', false),
            'decisions' => $this->lines($client, 'decision', true),
            'updated_at' => $brief?->updated_at?->toAtomString(),
        ];
    }

    /** A brief with something in it, or one a person edited. */
    private static function written(ClientBrief $brief): bool
    {
        if ($brief->edited) {
            return true;
        }
        foreach (ClientBrief::clean($brief->sections) as $section) {
            if ((is_string($section) && trim($section) !== '') || (is_array($section) && $section !== [])) {
                return true;
            }
        }

        return false;
    }

    /** Something to write a brief from: a file, or a finished transcript of a recording in it. */
    private function hasMaterial(Client $client): bool
    {
        if (ClientFile::query()->where('client_id', $client->id)->where('status', 'ready')->exists()) {
            return true;
        }

        return Transcript::query()->where('kind', TranscriptKind::Final)->where('status', TranscriptStatus::Completed)
            ->whereHas('captureSession', fn ($session) => $session->where('client_id', $client->id)->where('user_id', $client->user_id))->exists();
    }

    /** The project's submissions: its maker's, sent through their request links and filed in it. */
    private function submissions(Client $client): Builder
    {
        return DB::table('request_submissions')->where('client_id', $client->id)->where('user_id', $client->user_id);
    }

    /** A sender's name as they typed it (encrypted at rest), or null without one. */
    private static function senderName(mixed $stored): ?string
    {
        if (! is_string($stored) || $stored === '') {
            return null;
        }
        try {
            $name = trim(Crypt::decryptString($stored));
        } catch (DecryptException) {
            return null;
        }

        return $name !== '' ? $name : null;
    }

    /** @return list<array<string, mixed>> the memory's lines of one kind: pinned first, then the newest */
    private function lines(Client $client, string $kind, bool $withDate): array
    {
        return ClientMemoryItem::query()->ofProjectMaker($client)->where('kind', $kind)
            ->orderByDesc('pinned')->orderByDesc('happened_on')->orderByDesc('created_at')->limit(self::LINES)->get()
            ->map(function (ClientMemoryItem $line) use ($withDate): array {
                $api = $line->toApi();

                return ['id' => $api['id'], 'text' => $api['text'], ...($withDate ? ['happened_on' => $api['happened_on']] : []), 'source' => $api['source']];
            })->values()->all();
    }

    /** @return list<array<string, mixed>> the newest recordings (the maker's), files and submissions directly in it */
    private function recent(Client $client, bool $withSubmissions): array
    {
        $recordings = CaptureSession::query()->where('client_id', $client->id)->where('user_id', $client->user_id)
            ->orderByDesc('started_at')->limit(self::RECENT)->get()
            ->map(fn (CaptureSession $session): array => ['type' => 'recording', 'id' => $session->id, 'title' => $session->displayTitle(), 'source_app' => $session->source_app->value, 'at' => $session->started_at]);
        $files = ClientFile::query()->where('client_id', $client->id)->orderByDesc('created_at')->limit(self::RECENT)->get()
            ->map(fn (ClientFile $file): array => ['type' => 'file', 'id' => $file->id, 'title' => $file->name, 'at' => $file->created_at]);

        $submissions = $withSubmissions ? $this->submissions($client)->orderByDesc('created_at')->limit(self::RECENT)->get(['id', 'sender_name', 'created_at'])
            ->map(fn (object $row): array => ['type' => 'submission', 'id' => (string) $row->id, 'title' => self::senderName($row->sender_name) ?? 'Submission', 'at' => Carbon::parse((string) $row->created_at, 'UTC')])
            : collect();

        return $recordings->concat($files)->concat($submissions)->sortByDesc(fn (array $item) => $item['at']?->getTimestamp() ?? 0)->take(self::RECENT)
            ->map(fn (array $item): array => [...$item, 'at' => $item['at']?->toAtomString()])->values()->all();
    }
}
