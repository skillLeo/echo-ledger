<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Filament\Resources\Clients\ClientResource;
use App\Mail\AgreementAnsweredMail;
use App\Models\ClientAgreementAnswer;
use App\Models\ClientAgreementLink;
use App\Models\User;
use App\Services\Accounts\EmailPreferences;
use App\Services\ActivityFeed;
use App\Services\Health\ErrorAlerts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * An answer came through a client's link (docs/MADAD_API.md, MM-13b): the bell of the person who sent the agreement rings
 * for each one, and at most one email an hour goes out for an agreement. Both say only that an answer came: no name, no
 * price, no topic, nothing the client wrote, and not whether it was a yes. They are read on lock screens and in mailboxes.
 */
final class AgreementNotices
{
    public function __construct(private readonly ActivityFeed $feed) {}

    /** Tells it once the answer is saved for good: an answer that is rolled back rings nothing. */
    public function answered(ClientAgreementAnswer $answer): void
    {
        $this->tell($answer->link_id, (string) $answer->id);
    }

    /**
     * The same for a page after a call: [$press] is the hash of the press, so one press rings once. Here the bell says who and which
     * answer ("James asks for 3 changes"), and leads to it. It still has no price, no day and no word of theirs in it.
     */
    public function pressed(ClientAgreementLink $link, string $press): void
    {
        $this->tell($link->id, $press, $press);
    }

    /**
     * The check of each night: pages whose versions or presses are not the ones that were saved. One is shut when what was changed
     * still counts; with a changed old answer it is open, so neither message says that it is shut. Every super admin gets one item
     * for each page, and the alarm of the server goes, where one is set up. Neither says more than the id of the page.
     *
     * @param  list<string>  $pages
     */
    public function broken(array $pages): void
    {
        foreach ($pages as $page) {
            ErrorAlerts::problem('page-not-whole:'.$page, 'A page after a call was changed past the app', ["Page {$page} is not the one that was saved. It may still be open and take answers."]);
            foreach (User::query()->where('is_super_admin', true)->whereNull('suspended_at')->get() as $admin) {
                $this->feed->once($admin, ActivityFeed::SERVER_PROBLEM, 'page-not-whole:'.$page, 'A page after a call was changed past the app',
                    "Page {$page} is not the one that was saved: a version or an answer was changed, added or taken out in the database. It may still be open and take answers. Look at who wrote to the database, then restore it from a backup.",
                    'heroicon-o-exclamation-triangle', '/admin');
            }
        }
    }

    private function tell(string $linkId, string $key, ?string $press = null): void
    {
        DB::afterCommit(function () use ($linkId, $key, $press): void {
            try {
                $link = ClientAgreementLink::acrossPeople()->find($linkId);
                $person = $link === null ? null : User::query()->find($link->user_id);
                if ($link === null || $person === null) {
                    return;
                }
                $says = $press === null ? null : self::sayings($link, $press, $person->preferredLocale());
                $url = $says === null ? ClientResource::getUrl('view', ['record' => $link->client_id], panel: 'app') : route('madad.pages.answer', ['page' => $link->agreement_id]);
                $rang = $this->feed->once($person, ActivityFeed::AGREEMENT_ANSWERED, ActivityFeed::AGREEMENT_ANSWERED.':'.$key,
                    $says ?? ActivityFeed::line('An answer came to your agreement'),
                    $says === null ? ActivityFeed::line('Someone with the link answered. Open the project to read it.') : ActivityFeed::line('Open the page to read it.'),
                    'heroicon-o-chat-bubble-left-right', $url, extra: ['agreement_id' => $link->agreement_id, 'client_id' => $link->client_id]);
                // Counted at once, so two answers at the same moment cannot both be the first of the hour.
                if ($rang && EmailPreferences::wants($person, EmailPreferences::SHARING) && RateLimiter::hit('agreement-answered-mail:'.$link->agreement_id, 3600) === 1) {
                    Mail::to($person->email)->locale($person->preferredLocale())->queue(new AgreementAnsweredMail($url));
                }
            } catch (Throwable $e) {
                // The answer is saved; a bell or an email that fails never turns the client's page into an error.
                report($e);
            }
        });
    }

    /**
     * Who gave which answer with [$press]; null when it cannot be told, then the bell says only that one came.
     *
     * @return array{key: string, params: array<string, mixed>, count?: int}|null
     */
    private static function sayings(ClientAgreementLink $link, string $press, string $language): ?array
    {
        $page = Route::has('madad.pages.answer') ? ProjectFacts::ofAgreement($link->agreement_id, $link->workspace_id, $link->user_id)?->page($link->agreement_id) : null;
        $event = $page === null ? null : array_find($page->events(), static fn (array $one): bool => $one['hash'] === $press);
        // A name stands on the page in one language or in more.
        $names = $page === null ? [] : (array) (array_column($page->body()['people'], 'name', 'id')[$event['who'] ?? ''] ?? []);
        $name = $names[$language] ?? $names['en'] ?? array_first($names);
        if ($event === null || ! is_string($name)) {
            return null;
        }
        $with = ['person' => $name];

        return match ($event['what']) {
            'yes' => ActivityFeed::line(':person said yes', $with),
            'no' => ActivityFeed::line(':person said no', $with),
            'answer taken back' => ActivityFeed::line(':person took the answer back', $with),
            // How many, only while it is the answer that counts: an older one is not opened for a bell.
            'changes' => ($page->answerOf($event['who'])['hash'] ?? '') === $press
                ? ActivityFeed::plural(':person asks for 1 change|:person asks for :count changes', count($page->answerOf($event['who'])['data']['changes'] ?? []) ?: 1, $with)
                : ActivityFeed::line(':person asks for changes', $with),
            default => null,
        };
    }
}
