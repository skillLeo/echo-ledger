<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use App\Services\ChunkedUploadService;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\ShareLinks;
use App\Services\Storage\RecordingFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * The store-review account's sample content (docs/LAUNCH.md §5.6): an empty account gets a project with a short text
 * file, three recordings with audio and transcripts (kept forever, so retention never erases them) and one share link.
 * Everything is invented; the audio is a soft generated tone, not a voice. Without --apply it only says what it would
 * add. It refuses staff and any account that has content of its own, and a second run finds its own sample and stops.
 */
final class ReviewSample extends Command
{
    protected $signature = 'echoledger:review-sample {email : The store-review account} {--apply : Add the sample; without it nothing changes}';

    protected $description = 'Fills an empty store-review account with invented sample recordings, a project and a share link';

    public const PROJECT = 'Sample project';

    /** Title, app, device, in the project or not, days ago, and the lines (speaker, words), about 6 seconds each. */
    private const RECORDINGS = [
        ['Project kickoff with the design team', SourceApp::GoogleMeet, SourceDevice::Desktop, true, 3, [
            ['Me', 'Thanks for joining. Today we agree on the scope and the first deadline.'],
            ['Designer', 'I can share the first screens by Thursday, with the colours from the brand guide.'],
            ['Me', 'Good. Please keep the sign-up page simple: three fields at most.'],
            ['Designer', 'Understood. I will send a short summary after this call.'],
        ]],
        ['Weekly check-in', SourceApp::Zoom, SourceDevice::Desktop, true, 1, [
            ['Me', 'Quick update: the first screens are approved, and testing starts on Monday.'],
            ['Developer', 'Two small bugs are left on the settings page. Both are fixed today.'],
            ['Me', 'Great. Next check-in is the same time next week.'],
        ]],
        ['Voice note: ideas for the launch', SourceApp::VoiceNote, SourceDevice::Phone, false, 0, [
            ['Me', 'Ideas for the launch: a short video, a help page, and a thank-you email for early users.'],
            ['Me', 'Ask the team for feedback by Friday.'],
        ]],
    ];

    private const NOTES = "Sample project notes\n\nGoal: a simple website with sign-up and a help page.\nFirst screens: Thursday.\nTesting starts: Monday.\n";

    public function handle(ChunkedUploadService $uploads, ClientWorkspace $projects, ShareLinks $shares): int
    {
        $user = User::query()->where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();
        if ($user === null) {
            $this->error('No account has this email. Sign it up first (docs/LAUNCH.md §5.6).');

            return self::FAILURE;
        }
        if ($user->is_super_admin || $user->staff_role_id !== null) {
            $this->error('This is a staff account. Use the store-review account.');

            return self::FAILURE;
        }
        if ($user->current_workspace_id === null) {
            $this->error('This account has no workspace yet. Sign in once on the website first.');

            return self::FAILURE;
        }

        $sessions = CaptureSession::query()->withoutGlobalScopes()->withTrashed()->where('user_id', $user->id);
        $refs = array_map(fn (int $n): string => self::ref($user, $n), array_keys(self::RECORDINGS));
        $projectNames = Client::query()->withoutGlobalScopes()->where('user_id', $user->id)->pluck('name')->all();
        if ((clone $sessions)->count() === count($refs) && (clone $sessions)->whereIn('client_ref', $refs)->count() === count($refs)
            && $projectNames === [self::PROJECT]) {
            $this->info('The sample content is already there. Nothing changed.');

            return self::SUCCESS;
        }
        if ((clone $sessions)->exists() || $projectNames !== []) {
            $this->error(sprintf('This account already has content (%d recordings, %d projects). The sample goes only into an empty account.',
                (clone $sessions)->count(), count($projectNames)));

            return self::FAILURE;
        }

        $this->line(sprintf('Sample for an empty account: 1 project "%s" with 1 text file, %d recordings with audio and transcripts (kept forever), 1 share link.',
            self::PROJECT, count(self::RECORDINGS)));
        if (! $this->option('apply')) {
            $this->info('Nothing changed. Run again with --apply to add it.');

            return self::SUCCESS;
        }

        $written = [];
        try {
            DB::transaction(function () use ($user, $uploads, $projects, $shares, &$written): void {
                $project = Client::query()->create(['workspace_id' => $user->current_workspace_id, 'user_id' => $user->id,
                    'name' => self::PROJECT, 'color' => '#8B5CF6', 'keep_forever' => true]);
                $notes = $uploads->tempPath('review-sample');
                file_put_contents($notes, self::NOTES);
                try {
                    $written[] = $projects->storeFile($project, $notes, 'Project notes.txt', 'text/plain', strlen(self::NOTES), $user->id)->path;
                } finally {
                    @unlink($notes);
                }

                foreach (self::RECORDINGS as $n => [$title, $app, $device, $inProject, $daysAgo, $lines]) {
                    $session = $this->recording($user, $n, $title, $app, $device, $inProject ? $project : null, $daysAgo, $lines, $uploads);
                    $written[] = $session->recordings()->value('stored_path');
                    if ($n === 0) {
                        $shares->make($session, ['audience' => 'public', 'include_audio' => true, 'allow_download' => false,
                            'expires_at' => null], $user->name);
                    }
                }
            });
        } catch (Throwable $e) {
            foreach (array_filter($written) as $path) {
                app(RecordingFiles::class)->erase($path);
            }
            throw $e;
        }

        $this->info('Added. Sign in with the account to check the Library, the project and the share link.');

        return self::SUCCESS;
    }

    /** @param  list<array{0: string, 1: string}>  $lines */
    private function recording(User $user, int $n, string $title, SourceApp $app, SourceDevice $device, ?Client $project, int $daysAgo, array $lines, ChunkedUploadService $uploads): CaptureSession
    {
        $duration = count($lines) * 6000;
        $started = now()->subDays($daysAgo)->setTime(10, 0)->subMinutes($n);
        $session = CaptureSession::query()->create([
            'workspace_id' => $user->current_workspace_id, 'user_id' => $user->id, 'client_id' => $project?->id, 'link_waits' => false,
            'client_ref' => self::ref($user, $n), 'source_device' => $device, 'source_app' => $app, 'title' => $title,
            'title_auto' => false, 'language' => 'en', 'started_at' => $started, 'ended_at' => $started->copy()->addMilliseconds($duration),
            'duration_ms' => $duration, 'status' => SessionStatus::Completed, 'keep_forever' => true,
            'final_provider' => SttProviderKey::AssemblyAi->value,
        ]);

        $audio = self::wav($duration);
        $recording = $uploads->createRecording($session, ['role' => RecordingRole::Primary->value, 'mime' => 'audio/wav', 'channels' => 1,
            'sample_rate' => 8000, 'duration_ms' => $duration, 'size_bytes' => strlen($audio), 'sha256' => hash('sha256', $audio)], 1024 * 1024);
        $plain = $uploads->tempPath('review-sample');
        file_put_contents($plain, $audio);
        try {
            $uploads->storeEncrypted($recording, $plain);
        } finally {
            @unlink($plain);
        }

        $segments = array_map(fn (array $line, int $i): array => ['channel' => 1, 'speaker' => $line[0], 'start_ms' => $i * 6000,
            'end_ms' => $i * 6000 + 5500, 'text' => $line[1], 'words' => []], $lines, array_keys($lines));
        $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => SttProviderKey::AssemblyAi->value,
            'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => implode("\n", array_column($lines, 1)),
            'segments' => $segments, 'completed_at' => $started->copy()->addMilliseconds($duration)->addMinute()]);

        return $session;
    }

    /** The sample recording's fixed reference for this account, so a second run knows its own sample. */
    public static function ref(User $user, int $n): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "echoledger:review-sample:{$user->id}:{$n}")->toString();
    }

    /** A soft 330 Hz tone, mono 8 kHz 16-bit WAV, fading in and out: something to play, clearly not a voice. */
    public static function wav(int $ms): string
    {
        $rate = 8000;
        $count = intdiv($rate * $ms, 1000);
        $samples = [];
        for ($i = 0; $i < $count; $i++) {
            $fade = min(1.0, $i / ($rate / 2), ($count - $i) / ($rate / 2));
            $samples[] = pack('v', ((int) round(sin(2 * M_PI * 330 * $i / $rate) * 1500 * $fade)) & 0xFFFF);
        }
        $data = implode('', $samples);

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16).'data'.pack('V', strlen($data)).$data;
    }
}
