<?php

declare(strict_types=1);

namespace App\Mail;

use App\Filament\Admin\SttRefusalBanner;
use App\Support\Brand;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To the super admins, at most once a calendar day, while AssemblyAI refuses live sessions for no credit or a key it
 * does not accept (ADM-01, stt:refusal-alert). Counts, times and how many accounts reported it; never who. The words
 * and the button names are the admin console's banner's (SttRefusalBanner). Sent at once, not queued, like
 * ServerHealthMail.
 */
final class SttRefusalMail extends Mailable
{
    /**
     * @param  array<string, int>  $kinds  refusals per kind (no_credit, bad_key)
     * @param  list<string>  $server  the kinds the server's own request to AssemblyAI was refused for too
     * @param  int  $accounts  how many accounts reported it
     * @param  string  $when  the first and the last of them, as SttRefusals::when says it in the console's times
     */
    public function __construct(
        public readonly array $kinds,
        public readonly array $server,
        public readonly int $accounts,
        public readonly string $when,
        public readonly string $dashboardUrl,
        public readonly string $credentialsUrl,
        public readonly string $adminUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: Brand::name().': live sessions refused, '.SttRefusalBanner::reason($this->kinds));
    }

    public function content(): Content
    {
        $noCredit = $this->kinds['no_credit'] ?? 0;
        $badKey = $this->kinds['bad_key'] ?? 0;
        $dashboard = ['label' => SttRefusalBanner::DASHBOARD, 'url' => $this->dashboardUrl];
        $credentials = ['label' => SttRefusalBanner::CREDENTIALS, 'url' => $this->credentialsUrl];
        // The same main button as the banner's: credit first, the key when only the key is refused.
        [$main, $other] = $noCredit > 0 ? [$dashboard, $badKey > 0 ? $credentials : null] : [$credentials, $dashboard];

        $reportedBy = SttRefusalBanner::reportedBy($this->accounts);

        return new Content(markdown: 'mail.stt-refusal', with: [
            'heading' => SttRefusalBanner::heading($this->kinds),
            'summary' => SttRefusalBanner::refused($this->kinds, $this->when)
                .($reportedBy !== null ? ' '.$reportedBy.' The alert in the admin console lists them.' : ''),
            'lines' => SttRefusalBanner::kindLines($this->kinds, $this->server),
            'fixed' => SttRefusalBanner::fixedLabel($this->kinds),
            'main' => $main,
            'other' => $other,
            'adminUrl' => $this->adminUrl,
        ]);
    }
}
