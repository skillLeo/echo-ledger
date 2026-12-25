<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Filament\Pages\SubmissionsPage;
use App\Filament\Resources\Clients\ClientResource;
use App\Mail\RequestReceivedMail;
use App\Models\Client;
use App\Models\RequestSubmission;
use App\Models\User;
use App\Services\Accounts\EmailPreferences;
use App\Services\ActivityFeed;
use App\Services\Workspaces\CurrentWorkspace;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * The bell and the email for a sent submission (docs/API.md "Request messages", since 2.0.0-cc, "The bell and the
 * email"): one Activity item for the link's maker, and one email in the Sharing emails with the start of the message's
 * plain-text copy, at most 10 an hour per link (later ones ring the bell only). A send sent again rings nothing.
 */
final class RequestSubmissionNotices
{
    public const MAILS_PER_LINK_PER_HOUR = 10;

    public function __construct(private readonly ActivityFeed $feed, private readonly RequestLinks $links) {}

    public function received(RequestSubmission $submission): void
    {
        try {
            $link = $submission->link;
            $maker = User::query()->find($submission->user_id);
            if (! $maker instanceof User) {
                return;
            }
            $parts = $submission->voice_notes + $submission->recordings + $submission->screenshots + $submission->files;
            $message = $submission->message_chars > 0;
            // The link's project as its maker's workspace sees it: the page that sent it has no workspace of its own.
            $project = CurrentWorkspace::runAs($link->workspace_id, fn (): ?Client => $this->links->project($link));
            $where = $project !== null ? $project->name : $link->title;
            // Opens the submission itself: on its project's Submissions tab, else in the Library's Submissions.
            $url = ($project !== null ? ClientResource::getUrl('view', ['record' => $project, 'tab' => 'submissions'], panel: 'app') : SubmissionsPage::getUrl(panel: 'app'))
                .'#submission-'.$submission->id;
            $made = $this->feed->once($maker, ActivityFeed::REQUEST_RECEIVED, ActivityFeed::REQUEST_RECEIVED.':'.$submission->id,
                self::title($submission->sender_name, $parts, $message), $where, 'heroicon-o-inbox-arrow-down', $url, extra: ['request_submission_id' => $submission->id]);
            // RateLimiter::hit counts at once, so two sends at the same moment cannot both be the tenth.
            if ($made && EmailPreferences::wants($maker, EmailPreferences::SHARING)
                && RateLimiter::hit('request-received-mail:'.$link->id, 3600) <= self::MAILS_PER_LINK_PER_HOUR) {
                Mail::to($maker->email)->locale($maker->preferredLocale())
                    ->queue(new RequestReceivedMail($submission->sender_name, $parts, $message, $project !== null, $where, $submission->message_text, $url));
            }
        } catch (Throwable $e) {
            // The submission is made; a bell or an email that fails never turns its answer into an error.
            report($e);
        }
    }

    /**
     * What came and from whom: "New message and 3 files from Ahmed", "New message from Ahmed" or "3 files from Ahmed"
     * ("from someone" without a name).
     *
     * @return array{key: string, params: array<string, mixed>, count?: int}
     */
    public static function title(?string $sender, int $parts, bool $message): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', (string) $sender)));
        $from = ['name' => $name !== '' ? $name : ActivityFeed::line('someone')];

        return match (true) {
            $message && $parts > 0 => ActivityFeed::plural('New message and :count file from :name|New message and :count files from :name', $parts, ['count' => $parts, ...$from]),
            $message => ActivityFeed::line('New message from :name', $from),
            default => ActivityFeed::plural(':count file from :name|:count files from :name', $parts, ['count' => $parts, ...$from]),
        };
    }
}
