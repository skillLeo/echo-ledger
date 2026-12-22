<?php

declare(strict_types=1);

namespace App\Mail;

/**
 * A storage level reached (STO-B, docs/PLAN_STORAGE.md §3): one template per level, in English or Urdu (the language the
 * person chose for the apps), with the bar, what happens next and the two buttons (Free up space · Get more storage or
 * Upgrade). The links open Settings › Storage and Plan on the website, as every email's links do. Sizes only, never
 * a recording's name or words.
 */
final class StorageAlertMail extends AccountMail
{
    /** The bar's colour per level, from the brand's tokens (resources/css/tokens.css): accent, warning, then danger. */
    public const COLORS = ['notice' => '#0F6E6A', 'warning' => '#B54708', 'urgent' => '#B42318', 'full' => '#B42318'];

    public function __construct(
        public readonly string $level,
        public readonly string $language,
        public readonly string $subjectText,
        public readonly string $intro,
        public readonly string $next,
        public readonly string $usedLine,
        public readonly float $percent,
        public readonly string $freeUpUrl,
        public readonly string $moreUrl,
        public readonly string $moreLabel,
    ) {
        $this->locale($language);
    }

    protected function subjectLine(): string
    {
        return $this->subjectText;
    }

    protected function template(): string
    {
        return 'mail.storage-alert';
    }

    protected function data(): array
    {
        return [
            'level' => $this->level,
            'rtl' => $this->language === 'ur',
            'heading' => $this->subjectText,
            'intro' => $this->intro,
            'next' => $this->next,
            'usedLine' => $this->usedLine,
            'percent' => max(0.0, min(100.0, $this->percent)),
            'color' => self::COLORS[$this->level] ?? self::COLORS['notice'],
            'freeUpUrl' => $this->freeUpUrl,
            'freeUpLabel' => __('Free up space', [], $this->language),
            'moreUrl' => $this->moreUrl,
            'moreLabel' => $this->moreLabel,
            'why' => __('You get this email because your storage is nearly full. Turn these emails off in Settings › Notifications › Usage & limits.', [], $this->language),
        ];
    }
}
