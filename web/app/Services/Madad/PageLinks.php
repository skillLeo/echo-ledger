<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\ClientAgreementLink;
use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\Lock;
use App\Services\Madad\Agreed\LockState;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageOnLink;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Support\ServerNames;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The links to a page after a call (docs/MADAD_API.md, AG-02): one for each person, so we know who answered. The rows and what
 * every link needs are those of AgreementLinks; here is what only these have.
 *
 * - The address ends in 22 letters and digits, more than 128 random bits: chat apps cut "-" and "_" off. Its owner can see it
 *   again, so it is kept, encrypted, beside its SHA-256.
 * - The lock (Agreed\Lock): it opens by itself for 24 hours after it was sent, then it asks for the last four digits of the
 *   person's phone. A phone that used it once stays open for KNOWN_DAYS. Its owner can send it without a lock.
 * - Opening the address changes nothing. An answer, right digits and the sign that the page was really on a screen are POSTs.
 */
final class PageLinks
{
    /** Answers one link takes in 24 hours. */
    public const ANSWERS_A_DAY = 20;

    /** Answers one link takes in all, in every version: each one is kept for good. */
    public const ANSWERS_OF_A_LINK = 60;

    /** Answers a page takes in all, through every link together. */
    public const ANSWERS_IN_ALL = 200;

    /** The first answers of each link always count, however many the others gave: nobody uses up the answers of another person. */
    public const ANSWERS_ALWAYS = 5;

    /** Bytes one answer may have as its exact text: the export of its owner holds all of them at once. */
    public const ANSWER_BYTES = 8 * 1024;

    /** How long a phone stays open that opened the link once. */
    public const KNOWN_DAYS = 30;

    private const LETTERS = 22;

    public function __construct(private readonly AgreementLinks $links, private readonly AgreementNotices $notices) {}

    /** Whether [$token] looks like one of these. */
    public static function isOne(string $token): bool
    {
        return strlen($token) === self::LETTERS;
    }

    /**
     * The link of one person to a page that was sent. The one they had before ends: a page has one link for each person.
     *
     * @param  string  $person  by the id they have on the page
     * @param  string|null  $last4  of their phone; null: nobody knows it, and after 24 hours only a phone that used it opens it
     * @return array{link: ClientAgreementLink, url: string}
     */
    public function make(string $pageId, string $projectId, int $workspaceId, int $userId, string $person, #[\SensitiveParameter] ?string $last4 = null, ?string $email = null, ?string $language = null): array
    {
        $digits = $last4 === null ? null : PageText::plainDigits($last4);
        if ($digits !== null && preg_match('/^\d{4}$/D', $digits) !== 1) {
            throw new LogicException('The lock of a link takes four digits.');
        }

        // Two devices of the owner at the same moment: the second one finds the link of the first.
        return Cache::lock('madad-page-links:'.$pageId, 20)->block(5, fn (): array => DB::transaction(function () use ($pageId, $projectId, $workspaceId, $userId, $person, $digits, $email, $language): array {
            $page = ProjectFacts::pageOnLink($pageId, $projectId, $workspaceId, $userId)?->page;
            if ($page === null || $person === $page->owner || ! in_array($person, Body::people($page->body()), true)) {
                throw new LogicException('A link is for somebody who stands on a page of this project that was sent.');
            }
            $keys = ['workspace_id' => $workspaceId, 'user_id' => $userId, 'client_id' => $projectId, 'agreement_id' => $pageId, 'person' => $person];
            ClientAgreementLink::acrossPeople()->where($keys)->whereNull('withdrawn_at')->lockForUpdate()->get()
                ->each(static fn (ClientAgreementLink $old) => $old->update(['withdrawn_at' => now()]));
            $token = Str::random(self::LETTERS);
            $link = ClientAgreementLink::query()->create([...$keys, 'must_answer' => in_array($person, $page->others, true), 'language' => $language, 'email' => $email, 'last4' => $digits,
                'token_hash' => hash('sha256', $token), 'secret' => $token, 'last_sent_at' => now(), 'ends_at' => now()->addDays(AgreementLinks::DAYS)]);

            return ['link' => $link, 'url' => self::url($token)];
        }, 3));
    }

    /** The link [$person] has now, for the page's owner to send again; null when they need a new one. */
    public function current(string $pageId, int $workspaceId, int $userId, string $person): ?ClientAgreementLink
    {
        $link = ClientAgreementLink::acrossPeople()->where(['agreement_id' => $pageId, 'workspace_id' => $workspaceId, 'user_id' => $userId, 'person' => $person])
            ->whereNull('withdrawn_at')->orderByDesc('created_at')->orderByDesc('id')->first();

        return $link?->isOpen() === true && $link->secret !== null && self::lockOf($link)->look(now()->getTimestamp()) !== LockState::Stopped ? $link : null;
    }

    /** The address once more, for the page's owner; null when the link is over. */
    public function address(ClientAgreementLink $link): ?string
    {
        return $link->isOpen() && $link->secret !== null ? self::url($link->secret) : null;
    }

    /** Whether somebody has a link to a page of [$projectId]: the person is told that it ends, before they delete the project. */
    public static function isOut(string $projectId): bool
    {
        return ClientAgreementLink::acrossPeople()->where('client_id', $projectId)->whereNotNull('person')->whereNull('withdrawn_at')->exists();
    }

    public static function url(string $token): string
    {
        return ServerNames::onMain(fn (): string => url('/m/a/'.$token));
    }

    /**
     * The link of [$token] and its page; null for every link that does not open, whatever the reason. The lock is asked besides.
     *
     * @return array{link: ClientAgreementLink, page: PageOnLink}|null
     *
     * @phpstan-impure what stands there may be another version a moment later
     */
    public function open(string $token): ?array
    {
        $link = $this->links->find($token, ofPage: true);
        $page = $link === null ? null : ProjectFacts::pageOnLink($link->agreement_id, $link->client_id, $link->workspace_id, $link->user_id);

        return $page === null || ! in_array($link->person, Body::people($page->page->body()), true) ? null : ['link' => $link, 'page' => $page];
    }

    // ---- The lock ------------------------------------------------------------------------------------------------------

    /** What the lock says to this phone or computer now. Nothing is counted. */
    public function lock(ClientAgreementLink $link, Request $request): LockState
    {
        return $link->locks ? self::lockOf($link)->look(now()->getTimestamp(), self::isKnown($link, $request)) : LockState::Open;
    }

    /** One try at the lock. Two at the same moment are two. */
    public function tryDigits(ClientAgreementLink $link, #[\SensitiveParameter] string $digits): LockState
    {
        return DB::transaction(function () use ($link, $digits): LockState {
            $now = $this->links->locked($link);
            if ($now === null) {
                return LockState::Stopped;
            }
            if (! $now->locks) {
                return LockState::Open;
            }
            $lock = self::lockOf($now);
            $says = $lock->tryDigits($digits, now()->getTimestamp());
            $now->update(['wrong' => $lock->wrong(), 'pause_until' => $lock->pauseUntil()]);

            return $says;
        }, 3);
    }

    private static function lockOf(ClientAgreementLink $link): Lock
    {
        return new Lock($link->last_sent_at->getTimestamp(), (string) $link->last4, $link->wrong, $link->pause_until);
    }

    /** What a phone keeps that opened the link: for this link only, and it says nothing about it. */
    public function known(ClientAgreementLink $link): Cookie
    {
        $until = now()->addDays(self::KNOWN_DAYS)->getTimestamp();

        return Cookie::create(self::cookieOf($link), $until.'.'.self::seal($link, $until), $until, '/m/a', null, true, true, false, Cookie::SAMESITE_LAX);
    }

    private static function isKnown(ClientAgreementLink $link, Request $request): bool
    {
        $kept = $request->cookies->get(self::cookieOf($link));

        return is_string($kept) && preg_match('/\A([0-9]{10})\.([0-9a-f]{64})\z/', $kept, $m) === 1 && hash_equals(self::seal($link, (int) $m[1]), $m[2]) && (int) $m[1] > now()->getTimestamp();
    }

    private static function cookieOf(ClientAgreementLink $link): string
    {
        return 'page_'.substr(hash('sha256', 'agreement-phone|'.$link->id), 0, 16);
    }

    private static function seal(ClientAgreementLink $link, int $until): string
    {
        return hash_hmac('sha256', 'agreement-phone|'.$link->id.'|'.$until, (string) config('app.key'));
    }

    // ---- The person ----------------------------------------------------------------------------------------------------

    /**
     * One answer of the link's person. [$press] gets the page as it stands now, who presses, the id of the press and the time. A
     * press that comes twice is one, also when the second one comes an hour later. What Page refuses comes back as Refused.
     *
     * @param  string  $code  of the opened page (AgreementLinks::code)
     * @param  Closure(Page, string, string, int): mixed  $press
     */
    public function answer(ClientAgreementLink $link, PageOnLink $page, string $code, Closure $press): Page
    {
        $id = AgreementLinks::pressOf($link, $code) ?? throw new Refused(Reason::BadPress);
        $isNew = false;
        $after = $page->press(function (Page $page, int $at) use ($link, $id, $press, &$isNew): void {
            // Taken back in the same second: whoever came first counts.
            $now = $this->links->locked($link) ?? throw new Refused(Reason::TakenBack);
            $person = (string) $now->person;
            $before = $page->events();
            $press($page, $person, $id, $at);
            $events = $page->events();
            $isNew = count($events) > count($before);
            if (! $isNew) {
                return;
            }
            if (strlen(PageText::of($events[count($events) - 1])) > self::ANSWER_BYTES) {
                throw new Refused(Reason::TooBig);
            }
            $answers = array_filter($before, static fn (array $event): bool => $event['who'] !== $page->owner && $event['what'] !== 'opened');
            $ofLink = array_filter($answers, static fn (array $event): bool => $event['who'] === $person && $event['at'] >= $now->created_at->getTimestamp());
            $today = array_filter($ofLink, static fn (array $event): bool => $event['at'] > $at - 86_400);
            $isEnough = count($today) >= self::ANSWERS_A_DAY || count($ofLink) >= self::ANSWERS_OF_A_LINK || count($answers) >= self::ANSWERS_IN_ALL;
            if ($isEnough && count($ofLink) >= self::ANSWERS_ALWAYS) {
                throw new ThrottleRequestsException;
            }
            $this->links->keptOpen($now, 'last_answer_at');
        }, $link->id);
        if ($isNew) {
            $events = $after->events();
            $this->notices->pressed($link, $events[count($events) - 1]['hash']);
        }

        return $after;
    }

    /** The page was really on the screen of the link's person: it is in use, and its owner sees that it was opened. */
    public function opened(ClientAgreementLink $link, PageOnLink $page, string $code): void
    {
        AgreementLinks::pressOf($link, $code) ?? throw new Refused(Reason::BadPress);
        $page->press(function (Page $page, int $at) use ($link): void {
            $now = $this->links->locked($link) ?? throw new Refused(Reason::TakenBack);
            $page->opened((string) $now->person, $at);
            // Once a day is enough to know that it is in use.
            if ($now->ends_at->lessThan(now()->addDays(AgreementLinks::DAYS - 1))) {
                $this->links->keptOpen($now);
            }
        }, $link->id);
    }
}
