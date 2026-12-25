<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\Accounts\EmailGate;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/** A domain that addresses end in, such as company.com. EmailGate::cleanDomains() leaves out what is none, without a word. */
final class EmailDomain implements ValidationRule
{
    public static function isValid(mixed $domain): bool
    {
        return is_string($domain) && EmailGate::cleanDomains([$domain]) !== [];
    }

    public static function message(mixed $domain): string
    {
        return (is_string($domain) ? '"'.Str::limit($domain, 60).'"' : 'An entry').' is not a domain. Write it like company.com.';
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::isValid($value)) {
            $fail(self::message($value));
        }
    }
}
