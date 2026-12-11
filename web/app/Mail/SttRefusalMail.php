<?php

declare(strict_types=1);

namespace App\Mail;

use App\Filament\Admin\SttRefusalBanner;
use App\Support\Brand;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To the super admins, at most once a day, while AssemblyAI refuses live sessions for no credit or a key it does not
 * accept (ADM-01, stt:refusal-alert). Counts, times and how many accounts reported it; never who. The words and the
 * button names are the admin console's banner's (SttRefusalBanner). Sent at once, not queued, like ServerHealthMail.
 */
final class SttRefusalMail extends Mailable
{
    /**
     * @param  array<string, int>  $kinds  refusals per kind (no_credit, bad_key) since [$since]
     * @param  list<string>  $server  the kinds the server's own request to AssemblyAI was refused for too
     * @param  int  $accounts  how many accounts reported it
     * @param  string  $since  when the count starts, as the console shows times
     * @param  string  $lastAt  the last refusal, likewise
     */
    public function __construct(
        public readonly array $kinds,
        public readonly array $server,
        public readonly int $accounts,
        public readonly string $since,
        public readonly string $lastAt,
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
        $count = $noCredit + $badKey;
        $dashboard = ['label' => SttRefusalBanner::DASHBOARD, 'url' => $this->dashboardUrl];
        $credentials = ['label' => SttRefusalBanner::CREDENTIALS, 'url' => $this->credentialsUrl];
        // The same main button as the banner's: credit first, the key when only the key is refused.
        [$main, $other] = $noCredit > 0 ? [$dashboard, $badKey > 0 ? $credentials : null] : [$credentials, $dashboard];

        $reportedBy = SttRefusalBanner::reportedBy($this->accounts);

        return new Content(markdown: 'mail.stt-refusal', with: [
            'heading' => SttRefusalBanner::heading($this->kinds),
            'summary' => $count.' live '.($count === 1 ? 'session' : 'sessions').' refused'
                .($noCredit > 0 && $badKey > 0 ? ' ('.$noCredit.' for no credit, '.$badKey.' for the key)' : '')
                .' since '.$this->since.'. The last one at '.$this->lastAt.'.'
                .($reportedBy !== null ? ' '.$reportedBy.' The alert in the admin console lists them.' : ''),
            'lines' => SttRefusalBanner::kindLines($this->kinds, $this->server),
            'fixed' => SttRefusalBanner::fixedLabel($this->kinds),
            'main' => $main,
            'other' => $other,
            'adminUrl' => $this->adminUrl,
        ]);
    }
}
