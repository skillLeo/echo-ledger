<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Exceptions\ApiError;
use App\Filament\Support\Notice as Notification;
use App\Models\User;
use App\Services\Accounts\AccountProof;
use App\Services\Accounts\WebProof;
use App\Support\Limits;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * "Confirm it's you" inside a console window, before the window makes a code that signs an app into the account (the
 * app keeps a lasting token), hands out everything the account holds (Export my data), or since SW-24 erases or hands
 * over for good (a workspace deleted or handed over, Empty trash, Delete now, a new email with two-step on); in the
 * admin panel before it changes API keys, staff roles and permissions, what is sold and the prices, the server's
 * settings (all but their wording), an upgrade request, or a customer's plan, account or devices (staff always give a
 * two-step code). The window asks for the proof AccountProof accepts (the password, a two-step code, or a code by email
 * for an account with neither), unless this browser gave one in the last 10 minutes (WebProof). Wrong tries count like
 * failed sign-ins.
 */
final class ConfirmItsYou
{
    /** Whether the window may go straight on: a proof from this browser in the last 10 minutes. */
    public static function done(): bool
    {
        return WebProof::fresh();
    }

    /** The proof's field: shown and required only until the proof is given. */
    public static function field(): TextInput
    {
        $field = TextInput::make('proof')->required()->maxLength(255)->visible(fn (): bool => ! self::done());

        return match (self::kind()) {
            'otp' => $field->label(__('Code from your authenticator app'))->helperText(__('Or one of your recovery codes.'))
                ->autocomplete('one-time-code')->extraInputAttributes(['dir' => 'ltr']),
            'email_code' => $field->label(__('Code from your email'))->helperText(__('Sent to :email. It works for 10 minutes.', ['email' => self::user()->email]))
                ->autocomplete('one-time-code')->extraInputAttributes(['inputmode' => 'numeric', 'dir' => 'ltr']),
            default => $field->label(__('Your password'))->password()->revealable(filament()->arePasswordsRevealable())->autocomplete('current-password'),
        };
    }

    /** The window's line while the proof is missing. */
    public static function line(): string
    {
        return match (self::kind()) {
            'otp' => __('To go on, enter a code from your authenticator app.'),
            'email_code' => __('To go on, enter the code we just emailed you.'),
            default => __('To go on, enter your password.'),
        };
    }

    /** [$text], the window's own words, followed by the proof's line while the proof is missing. */
    public static function withLine(string $text): string
    {
        return self::done() ? $text : $text.' '.self::line();
    }

    /** As the window opens: the code by email for an account that can prove itself no other way (5 an hour). */
    public static function sendCode(): void
    {
        if (self::done() || self::kind() !== 'email_code') {
            return;
        }
        $user = self::user();
        $sent = Limits::attempt('web-proof-code:'.$user->id, 5, fn () => app(AccountProof::class)->sendCode($user), 3600);
        if ($sent === false) {
            Notification::make()->title(__('Too many codes'))->body(__('Use the last code we sent, or try again in an hour.'))->warning()->send();
        }
    }

    /**
     * Checks the proof when there is no recent one and remembers it for 10 minutes; a wrong proof is the field's error.
     *
     * @param  array<string, mixed>  $data
     */
    public static function confirm(#[SensitiveParameter] array $data, Schema $schema): void
    {
        if (self::done()) {
            return;
        }
        $kind = self::kind();
        $value = is_string($data['proof'] ?? null) ? $data['proof'] : '';
        try {
            app(AccountProof::class)->check(self::user(), [$kind => $kind === 'password' ? $value : trim($value)]);
        } catch (ApiError $e) {
            $field = $schema->getComponent('proof');
            throw ValidationException::withMessages([($field instanceof TextInput ? $field->getStatePath() : 'proof') => __($e->getMessage())]);
        }
        WebProof::remember();
    }

    /** The one proof this account can give: otp with two-step on, else password, else email_code. */
    private static function kind(): string
    {
        return AccountProof::accepts(self::user())[0] ?? 'password';
    }

    private static function user(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
