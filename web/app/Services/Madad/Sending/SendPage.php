<?php

declare(strict_types=1);

namespace App\Services\Madad\Sending;

use App\Mail\PageAfterCallMail;
use App\Models\ClientAgreementLink;
use App\Models\ClientContact;
use App\Models\User;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\PageLinks;
use App\Services\Madad\Papers\PaperText;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Signing\Signatures;
use App\Services\MailSettings;
use App\Services\Sharing\WhatsAppMessage;
use App\Support\PhoneNumber;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Normalizer;
use Throwable;

/**
 * Sends a page after a call, for the person whose page it is (docs/MADAD_API.md, AG-06). Nothing goes out but by their own press:
 * WhatsApp opens with the message and they press Send there, an email goes to one address, or they get the link. The first press
 * also sends the page itself, with who must say yes.
 *
 * What goes out holds the owner's name, their message and the link: nothing of the page. The full phone number is not kept.
 *
 * @phpstan-type Person array{id: string, name: string, first: string, answers: bool, phone: string, email: string, language: string|null, link: ClientAgreementLink|null, address: string|null,
 *     sent_at: int|null, opened_at: int|null, answer: string|null, asks: 'press'|'reminder'|null, reminder: 'now'|'night'|'day_off'|'enough'|null, reminder_from: int|null}
 */
final class SendPage
{
    /** For one page, whoever they go to: more is a nuisance. */
    public const MOST_REMINDERS = 2;

    /** Without 'opened' after this long we ask whether Send was pressed in WhatsApp. */
    public const ASK_AFTER = 86_400;

    /** Without an answer after this long a reminder is offered. */
    public const REMIND_AFTER = 2 * 86_400;

    public const LETTERS = 500;

    /** Emails in 24 hours: for one owner, and to one person. */
    public const MAILS_A_DAY = 30;

    public const MAILS_TO_ONE = 5;

    private function __construct(private readonly ProjectFacts $door, public readonly string $pageId, public readonly Page $page, private readonly User $owner, private readonly int $workspaceId) {}

    /** The page [$pageId] of [$owner] in this workspace; null when they have none with this id. */
    public static function of(string $pageId, int $workspaceId, User $owner): ?self
    {
        $door = ProjectFacts::ofAgreement($pageId, $workspaceId, (int) $owner->id);
        $page = $door?->page($pageId);

        return $page === null ? null : new self($door, $pageId, $page, $owner, $workspaceId);
    }

    public function projectId(): string
    {
        return $this->door->projectId;
    }

    /** The name [$person] has on the page, in [$language]. */
    public function name(string $person, string $language): string
    {
        return FirstName::onPage($this->page, $person, $language);
    }

    /** What the owner is called in a message: their first name, or the whole one when that cannot be told. */
    public function ownerName(string $language): string
    {
        $name = $this->name($this->page->owner, $language);

        return FirstName::of($name) ?? $name;
    }

    /** @return non-empty-list<string> the languages the page can be read in */
    public function languages(): array
    {
        return PaperText::languages($this->page);
    }

    /**
     * Everybody on the page but its owner, as they stand now.
     *
     * @return list<Person>
     */
    public function people(string $language): array
    {
        $people = [];
        foreach ($this->page->body()['people'] ?? [] as ['id' => $id]) {
            if ($id === $this->page->owner) {
                continue;
            }
            $name = $this->name($id, $language);
            $link = app(PageLinks::class)->current($this->pageId, $this->workspaceId, (int) $this->owner->id, $id);
            $sent = $link?->sent_by === null ? null : $link;
            $contact = $this->contact($id);
            $answers = in_array($id, $this->page->others, true);
            $answer = $this->page->answerOf($id)['what'] ?? null;
            $asks = $sent === null || ! $answers || $answer !== null || ! $this->page->state()->isOut() ? null : $this->asks($sent, $id);
            $reminder = $asks === 'reminder' ? $this->reminder() : ['is' => null, 'from' => null];
            $people[] = ['id' => $id, 'name' => $name, 'first' => FirstName::of($name) ?? $name, 'answers' => $answers,
                'phone' => $this->phoneFor($sent, $id, (string) $contact?->phone), 'email' => (string) ($link->email ?? $contact?->email), 'language' => $sent->language ?? $contact?->language, 'link' => $sent, 'address' => $sent === null ? null : app(PageLinks::class)->address($sent),
                'sent_at' => $sent?->last_sent_at->getTimestamp(), 'opened_at' => $this->openedAt($id), 'answer' => $answer, 'asks' => $asks, 'reminder' => $reminder['is'], 'reminder_from' => $reminder['from']];
        }

        return $people;
    }

    /**
     * What to ask the owner about [$link] now. First whether the message went out at all: a reminder of something that never came
     * helps nobody.
     *
     * @return 'press'|'reminder'|null
     */
    public function asks(ClientAgreementLink $link, string $person): ?string
    {
        $since = now()->getTimestamp() - $link->last_sent_at->getTimestamp();
        if ($this->isLate()) {
            return null;
        }
        if ($link->sent_by === How::WhatsApp && $link->said_sent_at === null && $this->openedAt($person) === null) {
            return $since >= self::ASK_AFTER ? 'press' : null;
        }

        return $since >= self::REMIND_AFTER && $link->mail_failed_at === null ? 'reminder' : null;
    }

    /** Nobody can answer it any more: it is too long ago that it was sent. */
    public function isLate(): bool
    {
        $sent = array_filter($this->page->events(), fn (array $event): bool => $event['what'] === 'sent' && $event['version'] === $this->page->version());

        return $sent !== [] && now()->getTimestamp() - (int) array_values($sent)[0]['at'] > Page::ANSWER_DAYS * 86_400;
    }

    /** @return array{is: 'now'|'night'|'day_off'|'enough', from: int|null} whether a reminder may go out now, and else from when */
    public function reminder(): array
    {
        if ($this->reminders() >= self::MOST_REMINDERS) {
            return ['is' => 'enough', 'from' => null];
        }
        $next = GoodTime::next(new DateTimeImmutable('@'.now()->getTimestamp()), $this->theirZone());

        return $next['why'] === null ? ['is' => 'now', 'from' => null] : ['is' => $next['why'], 'from' => $next['at']->getTimestamp()];
    }

    /** One press of the owner. Gives the address WhatsApp opens with, null for an email or a link. Throws when nothing was sent. */
    public function send(Order $order): ?string
    {
        [$text, $phone, $email, $last4] = [$this->message($order), $this->phone($order), $this->email($order), $this->last4($order)];
        try {
            return Cache::lock('madad-page-send:'.$this->pageId, 20)->block(5, fn (): ?string => $this->sendNow($order, $text, $phone, $email, $last4));
        } catch (LockTimeoutException) {
            throw new CannotSend('busy');
        }
    }

    /** The owner says that they pressed Send in WhatsApp. */
    public function pressedInWhatsApp(string $person): void
    {
        $link = app(PageLinks::class)->current($this->pageId, $this->workspaceId, (int) $this->owner->id, $person);
        if ($link?->sent_by === How::WhatsApp && $link->said_sent_at === null) {
            $link->update(['said_sent_at' => now()]);
        }
    }

    private function sendNow(Order $order, string $text, ?PhoneNumber $phone, ?string $email, ?string $last4): ?string
    {
        // Read again inside the lock: another tab may have sent it, or an answer came.
        $now = self::of($this->pageId, $this->workspaceId, $this->owner) ?? throw new CannotSend('ended', 'page');
        $links = app(PageLinks::class);
        $link = $links->current($this->pageId, $this->workspaceId, (int) $this->owner->id, $order->to);
        // Each way, each number and each address has a link of its own: the one before may have been somebody else's, so what went there
        // ends. Other digits are another phone too.
        $isOtherPhone = $link !== null && $phone !== null && $this->isOtherPhone($link, $order->to, $phone);
        // A chat the owner picks in WhatsApp can be anybody's. Only the page that waits says nothing of the lock: it repeats the same message.
        $isAnyChat = $order->how === How::WhatsApp && $phone === null && $order->locks !== null;
        $isElsewhere = $isOtherPhone || ($link !== null && $isAnyChat) || ($link !== null && $link->sent_by !== $order->how) || ($email !== null && $link !== null && strcasecmp($email, (string) $link->email) !== 0) || ($last4 !== null && $link?->last4 !== null && $last4 !== $link->last4);
        // Typed digits count first. Those that are saved stay with the person, also when only their address was wrong.
        $locks = $order->locks ?? $link->locks ?? true;
        $digits = $last4 ?? ($isOtherPhone ? null : $link?->last4) ?? ($locks ? self::endOf($phone) : null);
        if ($locks && $digits === null) {
            throw new CannotSend('last4_needed', 'last4');
        }
        $isAgain = $order->press !== '' && Cache::has($this->pressKey($order));
        if ($isAgain && $order->how === How::Email) {
            return null; // the same form sent twice: one email
        }
        if ($order->isReminder && ! $isAgain) {
            $now->mayRemind($link, $order->to);
        }
        if ($order->how === How::Email) {
            $this->mayMail($order->to);
        }
        $now->sendPage($order);

        if ($link === null || $isElsewhere || ! app(AgreementLinks::class)->sentAgain($link)) {
            ['link' => $link] = $links->make($this->pageId, $this->projectId(), $this->workspaceId, (int) $this->owner->id, $order->to, $digits, $email, $order->language);
        }
        $link->refresh()->update(['last4' => $digits, 'locks' => $locks, ...($email === null ? [] : ['email' => $email]), ...($phone === null ? [] : ['phone_mark' => $this->markOf($order->to, $phone)]), 'language' => $order->language, 'sent_by' => $order->how,
            'said_sent_at' => null, 'mail_failed_at' => null, 'press_asked_at' => null, 'reminder_asked_at' => null, 'reminders' => $link->reminders + ($order->isReminder && ! $isAgain ? 1 : 0)]);
        $address = $links->address($link) ?? throw new CannotSend('failed');
        if ($order->press !== '') {
            Cache::put($this->pressKey($order), true, now()->addHours(12));
        }

        return match ($order->how) {
            How::WhatsApp => self::whatsApp($text, $address, $phone),
            How::Email => $this->mail($order, $text, $address, (string) $email, $link),
            How::Link => null,
        };
    }

    /** Whether [$link] is not known to have gone to [$phone]: it went to another one, by email, or to a chat the owner picked in WhatsApp. */
    private function isOtherPhone(ClientAgreementLink $link, string $person, PhoneNumber $phone): bool
    {
        return $link->phone_mark === null || ! hash_equals($link->phone_mark, $this->markOf($person, $phone));
    }

    /** A number as a mark that only this server can make, for one person of one page: the number itself is not kept. */
    private function markOf(string $person, PhoneNumber $phone): string
    {
        return hash_hmac('sha256', $this->pageId.'|'.$person.'|'.$phone->written(), (string) config('app.key'));
    }

    private static function endOf(?PhoneNumber $phone): ?string
    {
        $end = substr((string) preg_replace('/\D+/', '', (string) $phone?->written()), -4);

        return strlen($end) === 4 ? $end : null;
    }

    /** The first press sends the page itself, with who must say yes. After it both stay as they are. */
    private function sendPage(Order $order): void
    {
        $state = $this->page->state();
        match (true) {
            $state->isAgreed() => throw new CannotSend('over', 'page'),
            $state === State::TakenBack, $state === State::Closed, ! Signatures::areWhole($this->page) => throw new CannotSend('ended', 'page'),
            $this->isLate() => throw new CannotSend('late', 'page'),
            ! hash_equals($this->page->fingerprint(), $order->seen) => throw new CannotSend('changed', 'page'),
            default => null,
        };
        $answers = $state === State::Draft && $this->page->events() === [] ? $order->answers : $this->page->others;
        if (! in_array($order->to, $answers, true)) {
            throw new CannotSend('nobody', 'answers');
        }
        if ($state !== State::Draft) {
            if (in_array($this->page->answerOf($order->to)['what'] ?? null, ['yes', 'signed'], true)) {
                throw new CannotSend('said_yes', 'page');
            }

            return;
        }
        try {
            $this->door->press($this->pageId, static function (Page $page, int $at) use ($order, $answers): void {
                if ($page->others !== $answers) {
                    $page->answeredBy($answers);
                }
                $page->send($order->seen, $at);
            });
        } catch (Refused $refused) {
            throw new CannotSend(match ($refused->reason) {
                Reason::OldVersion, Reason::SentAlready => 'changed',
                Reason::WhoAnswers => 'nobody',
                Reason::TakenBack, Reason::Closed => 'ended',
                default => 'failed',
            }, 'page');
        }
    }

    private function mayRemind(?ClientAgreementLink $link, string $person): void
    {
        if ($link === null || $link->sent_by === null || $this->page->answerOf($person) !== null || $this->asks($link, $person) !== 'reminder') {
            throw new CannotSend('reminder_early', 'reminder');
        }
        match ($this->reminder()['is']) {
            'enough' => throw new CannotSend('remind_enough', 'reminder'),
            'night', 'day_off' => throw new CannotSend('remind_wait', 'reminder'),
            'now' => null,
        };
    }

    /** Every reminder of this page, also through links that ended. */
    private function reminders(): int
    {
        return (int) ClientAgreementLink::acrossPeople()->where(['agreement_id' => $this->pageId, 'workspace_id' => $this->workspaceId, 'user_id' => $this->owner->id])->sum('reminders');
    }

    private function openedAt(string $person): ?int
    {
        $opened = array_filter($this->page->events(), fn (array $event): bool => $event['what'] === 'opened' && $event['who'] === $person && $event['version'] === $this->page->version());

        return $opened === [] ? null : (int) array_values($opened)[0]['at'];
    }

    /** Where the other side is: the zone the page names for them, else the one of the call, else the owner's. */
    private function theirZone(): DateTimeZone
    {
        $call = $this->page->body()['call'] ?? [];
        foreach ([$call['other_zone'] ?? null, $call['zone'] ?? null, $this->owner->timezone] as $zone) {
            try {
                if (is_string($zone) && $zone !== '') {
                    return new DateTimeZone($zone);
                }
            } catch (Throwable) {
                // no zone we know: the next one
            }
        }

        return new DateTimeZone((string) config('app.timezone'));
    }

    /**
     * The person of the project with this name, when there is exactly one: their number and address are offered, not used. The whole
     * names are the same, or one of the two is only a first name; two with the same first name are two people.
     */
    private function contact(string $person): ?ClientContact
    {
        $key = static fn (?string $name): string => mb_strtolower(FirstName::plain((string) $name));
        $names = array_values(array_filter(array_map($key, (array) (array_column($this->page->body()['people'] ?? [], 'name', 'id')[$person] ?? []))));
        $firsts = array_map(static fn (string $name): string => $key(FirstName::of($name)), $names);
        $found = ClientContact::query()->where('client_id', $this->projectId())->limit(200)->get()->filter(static function (ClientContact $contact) use ($key, $names, $firsts): bool {
            $name = $key($contact->name);

            return $name !== '' && (in_array($name, $names, true) || in_array($name, $firsts, true) || in_array($key(FirstName::of($contact->name)), $names, true));
        });

        return $found->count() === 1 ? $found->first() : null;
    }

    /** The number to offer for [$person]: the one in the project, unless the link went to another one. That one is not kept, so none is offered. */
    private function phoneFor(?ClientAgreementLink $sent, string $person, string $inProject): string
    {
        $phone = $inProject === '' ? null : PhoneNumber::read($inProject);

        return $sent?->sent_by === How::WhatsApp && ($phone === null || $this->isOtherPhone($sent, $person, $phone)) ? '' : $inProject;
    }

    // ---- What was typed ------------------------------------------------------------------------------------------------

    private function message(Order $order): string
    {
        if (strlen($order->message) > 8 * self::LETTERS) {
            throw new CannotSend('long', 'message');
        }
        $text = trim((string) preg_replace(['/\R/u', '/[^\P{C}\n\x{200C}\x{200D}]+/u', '/\n{3,}/'], ["\n", '', "\n\n"], mb_scrub($order->message)));
        if (mb_strlen($text) > self::LETTERS) {
            throw new CannotSend('long', 'message');
        }
        // The email goes out from our address, so it is never a door to somebody else's page. This is the friendly no; what still
        // looks like an address is no link in the email either (SendWords::unlinked).
        $bare = (string) preg_replace('/[\p{M}\p{Cf}]+/u', '', (string) Normalizer::normalize($text, Normalizer::FORM_KD));
        if ($order->how === How::Email && preg_match('~://|(?<![\p{L}\p{N}])www\.|[\p{L}\p{N}_-]\.(?:[a-z]{2,}(?![\p{L}\p{N}])|\p{L}{2,}/)~u', $bare) === 1) {
            throw new CannotSend('no_links', 'message');
        }

        $text = $text !== '' ? $text : SendWords::say($order->language, SendWords::of($this->page->kind, $order->isReminder ? 'to_reminder' : 'to_message'), ['name' => $this->ownerName($order->language)]);
        // The link stands at the end: a longer address would lose it on the way to the app.
        if ($order->how === How::WhatsApp && strlen(self::whatsApp($text, PageLinks::url(str_repeat('0', 22)), null)) > WhatsAppMessage::MAX_URL_CHARS - 16) {
            throw new CannotSend('long', 'message');
        }

        return $text;
    }

    private function phone(Order $order): ?PhoneNumber
    {
        if ($order->how !== How::WhatsApp || trim($order->phone) === '') {
            return null;
        }
        // No number has more than 15 digits; with 00 before it 17. More are two numbers in one field.
        $phone = strlen(PageText::plainDigits((string) preg_replace('/[^\p{Nd}]+/u', '', mb_scrub($order->phone)))) > 17 ? null : PhoneNumber::read($order->phone);
        if ($phone === null) {
            throw new CannotSend('bad_phone', 'phone');
        }

        return $phone->country === null ? throw new CannotSend('phone_country', 'phone') : $phone;
    }

    private function email(Order $order): ?string
    {
        if ($order->how !== How::Email) {
            return null;
        }
        if (! app(MailSettings::class)->delivers()) {
            throw new CannotSend('no_mail', 'email');
        }
        $email = trim($order->email);

        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : throw new CannotSend('bad_email', 'email');
    }

    /** The four digits for the lock as they were typed. Null: none were. */
    private function last4(Order $order): ?string
    {
        $digits = PageText::plainDigits(trim($order->last4));
        if ($order->locks === false || $digits === '') {
            return null;
        }

        return preg_match('/^\d{4}$/D', $digits) === 1 ? $digits : throw new CannotSend('last4_needed', 'last4');
    }

    // ---- Out ---------------------------------------------------------------------------------------------------------

    /** WhatsApp with the message in the chat of this number; without a number the owner picks the chat there. */
    private static function whatsApp(string $text, string $address, ?PhoneNumber $phone): string
    {
        return 'https://wa.me/'.ltrim((string) $phone?->written(), '+').'?text='.rawurlencode($text."\n".$address);
    }

    private function mayMail(string $person): void
    {
        if (RateLimiter::tooManyAttempts($this->mailsOf(), self::MAILS_A_DAY) || RateLimiter::tooManyAttempts($this->mailsTo($person), self::MAILS_TO_ONE)) {
            throw new CannotSend('mail_many', 'email');
        }
    }

    private function mail(Order $order, string $text, string $address, string $email, ClientAgreementLink $link): null
    {
        try {
            Mail::to($email)->locale($order->language)->queue(new PageAfterCallMail($order->language, FirstName::plain($this->name($this->page->owner, $order->language)), (string) $this->owner->email, $text, $address, $link->id, $link->last_sent_at->getTimestamp(), $this->page->kind));
        } catch (Throwable $e) {
            report($e);
            Cache::forget($this->pressKey($order));
            $link->update(['mail_failed_at' => now()]);
            throw new CannotSend('failed');
        }
        RateLimiter::hit($this->mailsOf(), 86_400);
        RateLimiter::hit($this->mailsTo($order->to), 86_400);

        return null;
    }

    private function mailsOf(): string
    {
        return 'madad-page-mails:'.$this->owner->id;
    }

    private function mailsTo(string $person): string
    {
        return 'madad-page-mails:'.$this->pageId.':'.$person;
    }

    private function pressKey(Order $order): string
    {
        return 'madad-page-press:'.$this->pageId.':'.hash('sha256', implode('|', [$order->press, $order->to, $order->how->value, $order->email, $order->message]));
    }
}
