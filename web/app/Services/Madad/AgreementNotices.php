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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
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
        DB::afterCommit(function () use ($answer): void {
            try {
                $link = ClientAgreementLink::acrossPeople()->find($answer->link_id);
                $person = $link === null ? null : User::query()->find($link->user_id);
                if ($link === null || $person === null) {
                    return;
                }
                $url = ClientResource::getUrl('view', ['record' => $link->client_id], panel: 'app');
                $rang = $this->feed->once($person, ActivityFeed::AGREEMENT_ANSWERED, ActivityFeed::AGREEMENT_ANSWERED.':'.$answer->id,
                    ActivityFeed::line('An answer came to your agreement'), ActivityFeed::line('Someone with the link answered. Open the project to read it.'),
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
}
