<?php

declare(strict_types=1);

namespace App\Services\Madad\Sending;

use App\Models\ClientAgreementLink;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\Madad\PageLinks;
use App\Support\ServerNames;

/**
 * Once an hour: pages after a call that went out and wait. After a day without 'opened' the bell of the owner asks whether they
 * pressed Send in WhatsApp; after two days without an answer it says that a reminder is ready. Once for each message, with no name
 * and nothing of the page. It sends nothing to anybody else: the owner does that.
 */
final class WaitingPages
{
    public function __construct(private readonly PageLinks $links, private readonly ActivityFeed $feed) {}

    /** @return int how many bells rang */
    public function ask(): int
    {
        $rang = 0;
        $waiting = ClientAgreementLink::acrossPeople()->whereNotNull('sent_by')->where('must_answer', true)->whereNull('withdrawn_at')->where('ends_at', '>', now())
            ->where('last_sent_at', '<=', now()->subSeconds(SendPage::ASK_AFTER))->whereNull('reminder_asked_at');
        $waiting->chunkById(100, function ($links) use (&$rang): void {
            foreach ($links as $link) {
                // One page that cannot be read never keeps the others waiting.
                $rang += rescue(fn (): int => $this->askAbout($link), 0) ? 1 : 0;
            }
        });

        return $rang;
    }

    private function askAbout(ClientAgreementLink $link): int
    {
        // Opened as its reader would: the owner is there, the switch is on, and the page is not taken back.
        $owner = $link->secret === null || $this->links->open($link->secret) === null ? null : User::query()->find($link->user_id);
        $send = $owner === null ? null : SendPage::of($link->agreement_id, (int) $link->workspace_id, $owner);
        if ($send === null || ! $send->page->state()->isOut() || $send->page->answerOf((string) $link->person) !== null) {
            return 0;
        }
        $asks = $send->asks($link, (string) $link->person);
        $column = $asks === 'press' ? 'press_asked_at' : 'reminder_asked_at';
        // A reminder that nobody may send now is not offered now: the next hour looks again.
        if ($asks === null || $link->{$column} !== null || ($asks === 'reminder' && $send->reminder()['is'] !== 'now')) {
            return 0;
        }
        [$title, $body] = $asks === 'press'
            ? ['Did you press Send in WhatsApp?', 'Your page after a call was not opened yet.']
            : ['Send a friendly reminder?', 'There is no answer to your page after a call yet. A short message is ready for you.'];
        $link->update([$column => now()]);

        return (int) $this->feed->once($owner, ActivityFeed::PAGE_WAITS, implode(':', [ActivityFeed::PAGE_WAITS, $asks, $link->id, $link->last_sent_at->getTimestamp()]),
            ActivityFeed::line($title), ActivityFeed::line($body), 'heroicon-o-clock', ServerNames::onMain(static fn (): string => route('madad.pages.send', ['page' => $link->agreement_id])),
            extra: ['agreement_id' => $link->agreement_id, 'client_id' => $link->client_id]);
    }
}
