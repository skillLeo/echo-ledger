<?php

declare(strict_types=1);

namespace App\Services\Madad\OnPhone;

use App\Services\Madad\Agreed\State;
use App\Services\Madad\Sending\How;
use App\Services\Madad\Sending\Order;
use App\Services\Madad\Sending\SendPage;
use App\Services\Madad\Sending\SendWords;
use Closure;

/**
 * "Send" of a page for the phone of its owner (docs/MADAD_API.md, AG-13), with the rules of Sending\SendPage. The phone opens WhatsApp
 * or its share sheet with the text, and the owner presses Send there: nothing goes out from here, and nothing says "delivered".
 *
 * @phpstan-import-type Person from SendPage
 */
final readonly class SendOnPhone
{
    /** @param  Closure(int|null): string  $when  a moment as its owner reads it */
    public function __construct(private SendPage $send, private string $language, private Closure $when) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $people = array_values(array_filter($this->send->people($this->language), static fn (array $one): bool => $one['answers']));
        $to = $this->theirLanguage($people[0] ?? null);
        $page = $this->send->page;
        $state = $page->state();

        $where = match (true) {
            $state->isAgreed() => 'over',
            $state === State::TakenBack, $state === State::Closed => 'ended',
            $this->send->isLate() => 'late',
            $state->isOut() && array_any($people, static fn (array $one): bool => $one['link'] !== null) => 'waiting',
            default => 'send',
        };
        $title = $where === 'waiting' ? 'title_wait' : 'title';

        return [
            'page' => $this->send->pageId,
            'state' => $where,
            'title' => count($people) === 1 ? $this->say($title, ['person' => $people[0]['first']]) : $this->say($title.'_all'),
            'text' => $where === 'send' ? '' : $this->say($where === 'waiting' ? 'nothing_yet' : $where),
            'version' => $page->version(),
            'seen' => $page->fingerprint(),
            'language' => $to,
            'message' => $this->in($to, 'to_message'),
            // A message in a language they may not read is not sent without its meaning.
            'means' => $to === $this->language ? '' : $this->in($this->language, 'to_message'),
            'people' => array_map(fn (array $one): array => $this->person($one), $people),
            'words' => PhoneWords::ofSend($this->language),
        ];
    }

    /**
     * The order of one press. The lock is on unless the owner turned it off, whatever the link before had: without a phone the chat can
     * be anybody's. Only what repeats the same message says nothing of the lock, so it keeps its link: a reminder, and "I did not press
     * Send" while the page asks for that (`again`).
     *
     * @param  array<string, mixed>  $asked
     */
    public function order(array $asked): Order
    {
        $text = static fn (string $name): string => is_string($asked[$name] ?? null) ? $asked[$name] : '';
        $all = $this->send->people($this->language);
        $answering = array_values(array_filter($all, static fn (array $one): bool => $one['answers']));
        $one = array_find($all, static fn (array $one): bool => $one['id'] === $text('to')) ?? $answering[0] ?? null;
        $language = $text('language');
        $isReminder = ($asked['reminder'] ?? false) === true;
        $isSame = $isReminder || (($asked['again'] ?? false) === true && ($one['asks'] ?? null) === 'press');

        return new Order(how: $text('how') === 'link' ? How::Link : How::WhatsApp, to: $one['id'] ?? '', answers: array_column($answering, 'id'), seen: $text('seen') !== '' ? $text('seen') : $this->send->page->fingerprint(),
            press: substr($text('press'), 0, 64), language: in_array($language, $this->send->languages(), true) ? $language : $this->theirLanguage($one), message: $text('message'),
            phone: $text('phone') !== '' ? $text('phone') : ($text('how') === 'link' ? '' : ($one['phone'] ?? '')), last4: $text('last4'), locks: $isSame ? null : ($asked['locks'] ?? true) !== false, isReminder: $isReminder);
    }

    /**
     * What the phone does with the press: `open` is the chat in WhatsApp, `text` is the message with its link for WhatsApp and the share sheet.
     *
     * @return array{open: string|null, address: string|null, text: string, to: string}
     */
    public function sent(Order $order, ?string $open, SendPage $now): array
    {
        $address = array_find($now->people($this->language), static fn (array $one): bool => $one['id'] === $order->to)['address'] ?? null;
        parse_str((string) parse_url((string) $open, PHP_URL_QUERY), $asked);
        $message = trim($order->message) !== '' ? trim($order->message) : $this->in($order->language, $order->isReminder ? 'to_reminder' : 'to_message');

        return ['open' => $open, 'address' => $address, 'text' => is_string($asked['text'] ?? null) ? $asked['text'] : trim($message."\n".$address), 'to' => $order->to];
    }

    /**
     * @param  Person  $one
     * @return array<string, mixed>
     */
    private function person(array $one): array
    {
        $way = $one['link']?->sent_by;
        $isDone = in_array($one['answer'], ['yes', 'signed'], true);

        return [
            'id' => $one['id'], 'name' => $one['name'], 'first' => $one['first'],
            'has_phone' => $one['phone'] !== '',
            'lock_text' => $this->say('lock_text', ['person' => $one['first']]),
            'happened' => array_values(array_filter([
                $way === null ? $this->say('not_sent') : ($one['link']->mail_failed_at !== null ? $this->say('mail_refused') : $this->say(['whatsapp' => 'opened_whatsapp', 'email' => 'sent_email', 'link' => 'made_link'][$way->value], ['when' => ($this->when)($one['sent_at'])])),
                $way === null ? '' : ($one['opened_at'] === null ? $this->say('not_opened') : $this->say('opened', ['when' => ($this->when)($one['opened_at'])])),
                $isDone ? $this->say('said_yes') : ($one['answer'] === null ? '' : $this->say('has_answered')),
            ])),
            'answer' => $one['answer'],
            // First whether the message went out at all: a reminder of something that never came helps nobody.
            'asks' => $one['asks'] === 'reminder' && $one['reminder'] !== 'now' ? null : $one['asks'],
            'reminder' => $one['asks'] === 'reminder' && $one['reminder'] === 'now' ? $this->in($this->theirLanguage($one), 'to_reminder') : '',
            'reminder_means' => $one['asks'] === 'reminder' && $one['reminder'] === 'now' && $this->theirLanguage($one) !== $this->language ? $this->in($this->language, 'to_reminder') : '',
            'later' => $one['asks'] !== 'reminder' || $one['reminder'] === 'now' ? '' : ($one['reminder'] === 'enough' ? $this->say('remind_enough') : $this->say($one['reminder'] === 'night' ? 'remind_night' : 'remind_day_off', ['when' => ($this->when)($one['reminder_from'])])),
            'by_whatsapp' => $way !== How::Link && $way !== How::Email,
        ];
    }

    /**
     * The other person's language: the one of their link or in the project's contacts, else the one of the page that is not the owner's.
     *
     * @param  Person|null  $one
     */
    private function theirLanguage(?array $one): string
    {
        $languages = $this->send->languages();

        return in_array($one['language'] ?? null, $languages, true) ? (string) $one['language'] : (array_find($languages, fn (string $is): bool => $is !== $this->language) ?? $languages[0]);
    }

    private function in(string $language, string $key): string
    {
        $languages = $this->send->languages();

        return SendWords::say($language, SendWords::of($this->send->page->kind, $key), ['name' => $this->send->ownerName(in_array($language, $languages, true) ? $language : $languages[0])]);
    }

    /** @param  array<string, string>  $with */
    private function say(string $key, array $with = []): string
    {
        return SendWords::say($this->language, SendWords::of($this->send->page->kind, $key), array_map(static fn (string $value): string => "\u{2068}".$value."\u{2069}", $with));
    }
}
