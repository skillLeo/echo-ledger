<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Agreed\Refused;

/**
 * What the owner typed for an agreement to sign. Every name is asked: none is taken from the call, from a contact or from an
 * address. It is read the same way each time it comes back from the browser.
 */
final readonly class Wishes
{
    private const LONGEST = ['name' => 80, 'company' => 120, 'city' => 60];

    private const LONGEST_SENTENCE = 300;

    /**
     * @param  array<string, array{name: string, company: string, city: string}>  $people  by the id they have on the page
     * @param  string  $mail  where the other person gets the code
     * @param  list<string>  $sentences  the ids of the standard sentences that are switched on
     */
    private function __construct(public array $people, public string $mail, public array $sentences, public string $own, public string $language) {}

    /**
     * @param  array<string, mixed>  $sent  the fields of the form: `p[<person>][name]`, `mail`, `std[]`, `own`
     *
     * @throws CannotSign
     */
    public static function of(array $sent, Page $source, string $ownersMail, string $language): self
    {
        $people = [];
        foreach ([$source->owner, ...$source->others] as $person) {
            foreach (self::LONGEST as $field => $most) {
                $people[$person][$field] = self::text($sent['p'][$person][$field] ?? null, $most, "p[{$person}][{$field}]");
            }
            if (preg_match_all('/\p{L}/u', $people[$person]['name']) < 2) {
                throw new CannotSign('no_name', "p[{$person}][name]");
            }
            if ($people[$person]['city'] === '') {
                throw new CannotSign('no_city', "p[{$person}][city]");
            }
        }
        $own = self::text($sent['own'] ?? null, self::LONGEST_SENTENCE, 'own');
        if (PageWords::forbidden($own) !== []) {
            throw new CannotSign('no_law', 'own');
        }
        $asked = is_array($sent['std'] ?? null) ? $sent['std'] : [];

        return new self($people, self::mail($sent['mail'] ?? null, $ownersMail), array_values(array_filter(array_keys(StandardSentences::all()), static fn (string $id): bool => in_array($id, $asked, true))), $own, $language);
    }

    /** An address that can get a code, and is not the owner's: a code that goes to them says nothing about the other person. */
    public static function mail(mixed $typed, string $ownersMail): string
    {
        $mail = is_string($typed) ? trim($typed) : '';
        if (strlen($mail) > 254 || filter_var($mail, FILTER_VALIDATE_EMAIL) === false) {
            throw new CannotSign('no_mail', 'mail');
        }
        if (self::mailbox($mail) === self::mailbox($ownersMail)) {
            throw new CannotSign('own_mail', 'mail');
        }

        return $mail;
    }

    /** "Khalid Al-Harbi, Al Noor Design, Riyadh" */
    public function called(string $person): string
    {
        return implode(', ', array_filter($this->people[$person], static fn (string $part): bool => $part !== ''));
    }

    /** One mailbox has many ways to write it: capital letters, what stands behind a plus, and at Gmail the dots and its two names. */
    private static function mailbox(string $mail): string
    {
        [$name, $host] = [...explode('@', mb_strtolower(trim($mail)), 2), ''];
        $name = explode('+', $name, 2)[0];

        return in_array($host, ['gmail.com', 'googlemail.com'], true) ? str_replace('.', '', $name).'@gmail.com' : $name.'@'.$host;
    }

    private static function text(mixed $typed, int $most, string $field): string
    {
        try {
            $text = is_string($typed) && strlen($typed) <= $most * 8 ? PageText::typed($typed) : ($typed === null || $typed === '' ? '' : throw new CannotSign('long', $field));
        } catch (Refused) {
            throw new CannotSign('not_saved', $field);
        }

        return mb_strlen($text) > $most ? throw new CannotSign('long', $field) : $text;
    }
}
