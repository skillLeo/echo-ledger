<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\Brand;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To the super admins, at most once a day, while AssemblyAI refuses live sessions for no credit or a key it does not
 * accept (ADM-01, stt:refusal-alert). Counts and times only. Sent at once, not queued, like ServerHealthMail.
 */
final class SttRefusalMail extends Mailable
{
    /**
     * @param  array<string, int>  $kinds  refusals per kind (no_credit, bad_key) since [$since]
     * @param  bool  $confirmed  the server's own request to AssemblyAI was refused too, not only the apps' reports
     */
    public function __construct(
        public readonly array $kinds,
        public readonly string $since,
        public readonly string $lastAt,
        public readonly string $billingUrl,
        public readonly string $adminUrl,
        public readonly bool $confirmed = false,
    ) {}

    public function envelope(): Envelope
    {
        $reason = isset($this->kinds['no_credit']) ? 'no AssemblyAI credit' : 'the AssemblyAI key is not accepted';

        return new Envelope(subject: Brand::name().': live sessions refused, '.$reason);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.stt-refusal', with: [
            'noCredit' => $this->kinds['no_credit'] ?? 0,
            'badKey' => $this->kinds['bad_key'] ?? 0,
            'since' => $this->since,
            'lastAt' => $this->lastAt,
            'billingUrl' => $this->billingUrl,
            'adminUrl' => $this->adminUrl,
            'confirmed' => $this->confirmed,
        ]);
    }
}
