<?php

declare(strict_types=1);

namespace App\Mail;

use App\Services\ActivityFeed;
use App\Services\Sharing\RequestSubmissionNotices;
use App\Support\MailText;
use App\Support\WebAddresses;

/**
 * Someone sent a message with the person's request link (docs/API.md "Request messages", since 2.0.0-cc): what came,
 * the start of the message's plain-text copy (never its HTML) and an Open link. The sender's name and words are a
 * stranger's: in the email they are plain text, where no link, picture, heading or emphasis can be built, and a web
 * address in them is unlinkable (SecurityChangeMail::plain); in the subject a web address is unlinkable too.
 */
final class RequestReceivedMail extends AccountMail
{
    /** How much of the message the email shows. */
    public const EXCERPT_CHARS = 300;

    public readonly ?string $sender;

    public readonly string $where;

    public readonly ?string $excerpt;

    public function __construct(
        ?string $sender,
        public readonly int $parts,
        public readonly bool $hasMessage,
        public readonly bool $project,
        string $where,
        ?string $text,
        public readonly string $url,
    ) {
        $this->sender = $sender !== null ? WebAddresses::unlinked(mb_substr($sender, 0, 120)) : null;
        $this->where = $where;
        $this->excerpt = self::excerpt($text);
    }

    /** The start of [$text]: invisible and control characters go, spaces and lines run together, cut, then unlinked. */
    public static function excerpt(?string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/\p{Cf}+/u', '', (string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', (string) $text))));
        if ($text === '') {
            return null;
        }
        // Cut before an address is made unlinkable, so the cut cannot make one.
        $cut = mb_strlen($text) > self::EXCERPT_CHARS ? rtrim(mb_substr($text, 0, self::EXCERPT_CHARS)).'…' : $text;

        return WebAddresses::unlinked($cut);
    }

    protected function subjectLine(): string
    {
        return ActivityFeed::text(RequestSubmissionNotices::title($this->sender, $this->parts, $this->hasMessage));
    }

    protected function template(): string
    {
        return 'mail.request-received';
    }

    protected function data(): array
    {
        // Other keys than the public properties, which the view would otherwise get as they are.
        return [
            'headingText' => MailText::references($this->subjectLine()),
            'whereText' => $this->project
                ? __('Sent to your project **:where**.', ['where' => SecurityChangeMail::plain($this->where)])
                : __('Sent with your request link **:where**.', ['where' => SecurityChangeMail::plain($this->where)]),
            'excerptText' => $this->excerpt !== null ? MailText::references($this->excerpt) : null,
            'openUrl' => $this->url,
        ];
    }
}
