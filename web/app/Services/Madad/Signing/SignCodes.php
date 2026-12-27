<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use App\Mail\SignCodeMail;
use App\Models\ClientAgreementCode;
use App\Models\ClientAgreementSigning;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * The code of six digits for who signs without an account. It goes only to the address that the owner gave, never to one that was
 * typed on the page. It works for 10 minutes, five wrong tries and one signature, and only for the text and the address it was
 * sent for. Only a keyed mark of it is saved. A wrong, an old and a used one get the same answer, and so does one that was never sent.
 */
final class SignCodes
{
    public const MINUTES = 10;

    public const TRIES = 5;

    /** Pressed twice, the first email is the one. */
    public const SECONDS_BETWEEN = 60;

    public const A_DAY = 10;

    /** Sends a new code, unless one went out just now. The older ones stop working. */
    public function send(ClientAgreementSigning $signing, Page $page, string $person, string $language): void
    {
        $digits = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        [$address, $row] = DB::transaction(function () use ($signing, $page, $person, $digits): array {
            // Two presses in the same second wait for each other here.
            $address = ClientAgreementSigning::acrossPeople()->whereKey($signing->id)->lockForUpdate()->firstOrFail()->mail;
            $codes = ClientAgreementCode::acrossPeople()->where(['agreement_id' => $signing->agreement_id, 'person' => $person]);
            $last = (clone $codes)->orderByDesc('id')->first();
            $for = self::keyed('for', $signing->agreement_id, $person, $page->fingerprint(), self::plain($address));
            if ($last !== null && $last->used_at === null && $last->ends_at->isFuture() && $last->tries < self::TRIES && hash_equals($last->meant_for, $for) && $last->created_at->getTimestamp() > now()->getTimestamp() - self::SECONDS_BETWEEN) {
                return [$address, null];
            }
            if ((clone $codes)->where('created_at', '>', now()->subDay())->count() >= self::A_DAY) {
                throw new CannotSign('codes_many');
            }
            $row = new ClientAgreementCode(['workspace_id' => $signing->workspace_id, 'user_id' => $signing->user_id, 'client_id' => $signing->client_id, 'agreement_id' => $signing->agreement_id,
                'person' => $person, 'meant_for' => $for, 'ends_at' => now()->addMinutes(self::MINUTES)]);
            $row->id = $row->newUniqueId();
            $row->mark = self::keyed('code', $row->id, $digits);
            $row->save();

            return [$address, $row];
        });
        if ($row === null) {
            return;
        }
        try {
            // At once and never through the queue, where it would be written down.
            Mail::to($address)->locale($language)->sendNow(new SignCodeMail($language, $digits));
        } catch (Throwable $e) {
            $row->update(['ends_at' => now()]);
            // Only which kind of error it was: its own words may hold the address.
            report(new RuntimeException('The email with a code to sign did not go out ('.$e::class.').'));

            throw new CannotSign('mail_failed');
        }
    }

    /** Whether the code is right. A wrong one is counted at once, also when nothing else comes of the press. */
    public function isRight(ClientAgreementSigning $signing, Page $page, string $person, #[SensitiveParameter] string $digits): bool
    {
        return DB::transaction(function () use ($signing, $page, $person, $digits): bool {
            $row = $this->open($signing, $page, $person);
            if ($row === null || $this->fits($row, $digits)) {
                return $row !== null;
            }
            $row->update(['tries' => $row->tries + 1]);

            return false;
        });
    }

    /**
     * Uses the code up, inside the transaction that saves the signature: rolled back with it, and never good for two.
     *
     * @return string where it had gone, covered
     */
    public function spend(ClientAgreementSigning $signing, Page $page, string $person, #[SensitiveParameter] string $digits): string
    {
        $row = $this->open($signing, $page, $person);
        if ($row === null || ! $this->fits($row, $digits)) {
            throw new CannotSign('code_wrong', 'digits');
        }
        $row->update(['used_at' => now()]);

        return self::covered($this->address($signing));
    }

    /** "j•••@h•••.com": enough to know which mailbox to open, too little to write to it. */
    public static function covered(string $address): string
    {
        [$name, $host] = [...explode('@', $address, 2), ''];
        $end = strrchr($host, '.');

        return mb_substr($name, 0, 1).'•••@'.mb_substr($host, 0, 1).'•••'.($end === false ? '' : $end);
    }

    /** The newest code, locked, while it still works for this text and this address. */
    private function open(ClientAgreementSigning $signing, Page $page, string $person): ?ClientAgreementCode
    {
        $row = ClientAgreementCode::acrossPeople()->where(['agreement_id' => $signing->agreement_id, 'person' => $person])->orderByDesc('id')->lockForUpdate()->first();

        return $row !== null && $row->used_at === null && $row->ends_at->isFuture() && $row->tries < self::TRIES
            && hash_equals($row->meant_for, self::keyed('for', $signing->agreement_id, $person, $page->fingerprint(), self::plain($this->address($signing)))) ? $row : null;
    }

    /** As it is now: the owner may have given another one since the page was opened. */
    private function address(ClientAgreementSigning $signing): string
    {
        return ClientAgreementSigning::acrossPeople()->whereKey($signing->id)->firstOrFail()->mail;
    }

    private function fits(ClientAgreementCode $row, #[SensitiveParameter] string $digits): bool
    {
        return hash_equals($row->mark, self::keyed('code', $row->id, (string) preg_replace('/[\s-]+/u', '', PageText::plainDigits($digits))));
    }

    private static function plain(string $address): string
    {
        return mb_strtolower(trim($address));
    }

    private static function keyed(string $what, #[SensitiveParameter] string ...$of): string
    {
        return hash_hmac('sha256', implode('|', ['sign', $what, ...$of]), (string) config('app.key'));
    }
}
