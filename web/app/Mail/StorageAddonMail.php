<?php

declare(strict_types=1);

namespace App\Mail;

/**
 * A storage add-on request asked for, approved or declined, and an add-on ending in 3 days or ended (STO-D,
 * docs/PLAN_STORAGE.md §5), in English or Urdu (the language the person chose for the apps). Plain strings only: the
 * size, the amount, the reference, the dates and staff's reply; the button opens the request, Settings › Storage, or
 * Get more storage with the same pack and period (Renew).
 */
final class StorageAddonMail extends AccountMail
{
    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const ENDING = 'ending';

    public const ENDED = 'ended';

    public function __construct(
        public readonly string $state,
        public readonly string $language,
        public readonly string $size,
        public readonly string $amount,
        public readonly string $reference,
        public readonly ?string $until,
        public readonly ?string $reply,
        public readonly string $url,
        public readonly ?string $startsOn = null,
    ) {
        $this->locale($language);
    }

    protected function subjectLine(): string
    {
        return match ($this->state) {
            self::APPROVED => __(':size storage added', ['size' => $this->size], $this->language),
            self::DECLINED => __('About your request for :size storage', ['size' => $this->size], $this->language),
            self::ENDING => __(':size storage ends on :date', ['size' => $this->size, 'date' => (string) $this->until], $this->language),
            self::ENDED => __(':size storage ended', ['size' => $this->size], $this->language),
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
                    match (true) {
                        $this->startsOn !== null && $this->until !== null => __('Thank you. :size more storage carries on from :from, when your current add-on ends, until :date.',
                            ['size' => $this->size, 'from' => $this->startsOn, 'date' => $this->until], $l),
                        $this->until !== null => __('Thank you. :size more storage is on your account until :date.', ['size' => $this->size, 'date' => $this->until], $l),
                        default => __('Thank you. :size more storage is on your account.', ['size' => $this->size], $l),
                    },
                    __('New recordings upload again as soon as there is room.', [], $l),
                ],
                self::ENDING => [
                    __('Your :size storage add-on ends on :date.', ['size' => $this->size, 'date' => (string) $this->until], $l),
                    __("Add-ons don't renew on their own: you pay by bank transfer or JazzCash, with no automatic payments and no part-period charges.", [], $l),
                    __('To keep it, renew now. Once approved, the new period starts when this one ends, with no gap and no overlap.', [], $l),
                    __('If you do nothing, it simply ends. Nothing you stored is deleted.', [], $l),
                ],
                self::ENDED => [
                    __('Your :size storage add-on ended on :date.', ['size' => $this->size, 'date' => (string) $this->until], $l),
                    __('Nothing you stored was deleted. If you are over your storage now, new recordings wait until there is room.', [], $l),
                    __('Renew to get the storage back.', [], $l),
                ],
                self::DECLINED => [
                    __('We could not add :size storage this time.', ['size' => $this->size], $l),
                    __('Reply to this email if you have a question.', [], $l),
                ],
                default => [
                    __('Send :amount to the account shown in Payment details (bank transfer or JazzCash), then add a screenshot of the receipt. Reference :reference.', ['amount' => $this->amount, 'reference' => $this->reference], $l),
                    __('We add the storage as soon as we see your payment. Your plan stays as it is.', [], $l),
                ],
            })),
            'reply' => $this->reply,
            'url' => $this->url,
            'button' => match ($this->state) {
                self::REQUESTED => __('Payment details', [], $l),
                self::ENDING, self::ENDED => __('Renew', [], $l),
                default => __('Open storage', [], $l),
            },
        ];
    }
}
