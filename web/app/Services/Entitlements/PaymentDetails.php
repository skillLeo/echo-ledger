<?php

declare(strict_types=1);

namespace App\Services\Entitlements;

use App\Services\SettingsRepository;

/**
 * The account customers pay into (since v1.7, docs/API.md "Payment receipts"): bank, branch, account title, account
 * number, IBAN and a note, set in Admin → Plans → Payment details. `payment.accounts` is made from them. While they are
 * all empty the request's note is the v1.6 free text (`upgrade.payment_instructions`), as production had it; v1.6 apps
 * keep reading `payment_instructions`, written from these fields when they are set.
 *
 * Since 2.0.0-bw a JazzCash account may sit next to the bank (its name and number, also in Payment details): a second
 * entry in `payment.accounts` with `method: "jazzcash"`, shown only once its number is set. The receipt and the
 * approval are the same for both.
 */
final class PaymentDetails
{
    /** The settings, in the order the form and the text show them. */
    public const FIELDS = ['payment.bank', 'payment.branch', 'payment.account_title', 'payment.account_number', 'payment.iban', 'payment.jazzcash_title', 'payment.jazzcash_number', 'payment.note'];

    /** `payment.accounts[].method`: a bank account, or a JazzCash mobile account. */
    public const BANK = 'bank';

    public const JAZZCASH = 'jazzcash';

    public const REVIEW_HOURS = 'We check receipts every day. Most are done within a few hours.';

    public function __construct(private readonly SettingsRepository $settings) {}

    /**
     * The bank account (when any of its details is set), then the JazzCash account (when its number is set). A JazzCash
     * entry's `bank` is "JazzCash", so apps from before 2.0.0-bw show it as a second account to pay into.
     *
     * @return list<array{method: string, bank: string|null, branch: string|null, title: string|null, account_number: string|null, iban: string|null}>
     */
    public function accounts(): array
    {
        $bank = [
            'bank' => $this->text('payment.bank'),
            'branch' => $this->text('payment.branch'),
            'title' => $this->text('payment.account_title'),
            'account_number' => $this->text('payment.account_number'),
            'iban' => $this->text('payment.iban'),
        ];
        $accounts = array_filter($bank, fn (?string $v): bool => $v !== null) === [] ? [] : [['method' => self::BANK, ...$bank]];
        $number = $this->text('payment.jazzcash_number');
        if ($number !== null) {
            $accounts[] = ['method' => self::JAZZCASH, 'bank' => 'JazzCash', 'branch' => null, 'title' => $this->text('payment.jazzcash_title'), 'account_number' => $number, 'iban' => null];
        }

        return $accounts;
    }

    public function hasAccounts(): bool
    {
        return $this->accounts() !== [];
    }

    /** Whether a bank account is set (the Choose plan screen then promises "our bank details" next). */
    public function hasBank(): bool
    {
        return in_array(self::BANK, array_column($this->accounts(), 'method'), true);
    }

    /** What to do when paying, with the request's [$reference] in it; the v1.6 text while no account is set. */
    public function note(?string $reference): string
    {
        if (! $this->hasAccounts()) {
            return $this->legacyText();
        }
        $note = $this->text('payment.note');
        if ($note === null) {
            return self::defaultNote($reference);
        }

        return str_replace('{reference}', $reference ?? 'your reference', $note);
    }

    /** The note while staff wrote none (Admin → Plans → Payment details): the console shows it in its own language. */
    public static function defaultNote(?string $reference): string
    {
        return $reference !== null ? "Put {$reference} in the transfer's note." : "Put your request's reference in the transfer's note.";
    }

    /** `payment_instructions` for v1.6 apps: the account as text lines and the note, else the v1.6 free text. */
    public function instructions(?string $reference): string
    {
        $accounts = $this->accounts();
        if ($accounts === []) {
            return $this->legacyText();
        }
        $lines = [];
        foreach ($accounts as $account) {
            $labels = $account['method'] === self::JAZZCASH
                ? ['account_number' => 'JazzCash number', 'title' => 'Account name']
                : ['bank' => 'Bank', 'branch' => 'Branch', 'title' => 'Account title', 'account_number' => 'Account number', 'iban' => 'IBAN'];
            foreach ($labels as $key => $label) {
                if ($account[$key] !== null) {
                    $lines[] = "{$label}: {$account[$key]}";
                }
            }
        }
        $lines[] = $this->note($reference);

        return implode("\n", $lines);
    }

    /** The v1.6 free text (Admin → Plans → Payment instructions), or the default sentence. */
    public function legacyText(): string
    {
        return $this->text('upgrade.payment_instructions') ?? UpgradeRequests::DEFAULT_INSTRUCTIONS;
    }

    /** An IBAN as stored: upper case, no spaces. */
    public static function normalizeIban(string $iban): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $iban));
    }

    /**
     * A JazzCash mobile account number as stored: 03 and 9 digits, from what staff typed (spaces, dashes, +92 or 0092
     * in front); null when it is not one.
     */
    public static function normalizeJazzCash(string $number): ?string
    {
        $digits = (string) preg_replace('/[\s\-()]+/', '', $number);
        $digits = (string) preg_replace('/^(?:\+92|0092|92)(?=3[0-9]{9}$)/', '0', $digits);

        return preg_match('/^03[0-9]{9}$/', $digits) === 1 ? $digits : null;
    }

    /** A JazzCash number as people read it: 0300 1234567. */
    public static function groupJazzCash(string $number): string
    {
        return strlen($number) === 11 ? substr($number, 0, 4).' '.substr($number, 4) : $number;
    }

    /** A Pakistani IBAN: "PK", 2 check digits and 20 letters and digits (24 in all), with a correct mod-97 check. */
    public static function validIban(string $iban): bool
    {
        $iban = self::normalizeIban($iban);
        if (preg_match('/^PK[0-9]{2}[A-Z0-9]{20}$/', $iban) !== 1) {
            return false;
        }
        $digits = '';
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $char) {
            $digits .= ctype_alpha($char) ? (string) (ord($char) - 55) : $char;
        }
        $remainder = 0;
        foreach (str_split($digits, 7) as $part) {
            $remainder = (int) ((string) $remainder.$part) % 97;
        }

        return $remainder === 1;
    }

    private function text(string $key): ?string
    {
        $value = $this->settings->get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
