<?php

declare(strict_types=1);

namespace App\Mail;

/**
 * A storage add-on request asked for, approved or declined (STO-D, docs/PLAN_STORAGE.md §5), in English or Urdu (the
 * language the person chose for the apps). Plain strings only: the size, the amount, the reference, the end date and
 * staff's reply; the button opens the request or Settings › Storage on the website.
 */
final class StorageAddonMail extends AccountMail
{
    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public function __construct(
        public readonly string $state,
        public readonly string $language,
        public readonly string $size,
        public readonly string $amount,
        public readonly string $reference,
        public readonly ?string $until,
        public readonly ?string $reply,
        public readonly string $url,
    ) {
        $this->locale($language);
    }

    protected function subjectLine(): string
    {
        return match ($this->state) {
            self::APPROVED => __(':size storage added', ['size' => $this->size], $this->language),
            self::DECLINED => __('About your request for :size storage', ['size' => $this->size], $this->language),
            default => __('We got your request for :size storage', ['size' => $this->size], $this->language),
        };
    }

    protected function template(): string
    {
        return 'mail.storage-addon';
    }

    protected function data(): array
    {
        $l = $this->language;

        return [
            'rtl' => $l === 'ur',
            'heading' => $this->subjectLine(),
            'lines' => array_values(array_filter(match ($this->state) {
                self::APPROVED => [
                    $this->until !== null
                        ? __('Thank you. :size more storage is on your account until :date.', ['size' => $this->size, 'date' => $this->until], $l)
                        : __('Thank you. :size more storage is on your account.', ['size' => $this->size], $l),
                    __('New recordings upload again as soon as there is room.', [], $l),
                ],
                self::DECLINED => [
                    __('We could not add :size storage this time.', ['size' => $this->size], $l),
                    __('Reply to this email if you have a question.', [], $l),
                ],
                default => [
                    __('Send :amount to our bank account, then add a screenshot of the receipt. Reference :reference.', ['amount' => $this->amount, 'reference' => $this->reference], $l),
                    __('We add the storage as soon as we see your payment. Your plan stays as it is.', [], $l),
                ],
            })),
            'reply' => $this->reply,
            'url' => $this->url,
            'button' => $this->state === self::REQUESTED ? __('Payment details', [], $l) : __('Open storage', [], $l),
        ];
    }
}
