<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use App\Models\ClientAgreementSignature;
use App\Models\ClientAgreementSigning;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;

/**
 * The signatures of an agreement. What somebody signed with is sealed: its exact text is kept, and the SHA-256 of that text is the
 * name of the press in the chain of the page. So a signature cannot be changed, moved to another text or put under another name
 * without breaking the chain, and one letter more in the agreement is another fingerprint: then it counts no more.
 *
 * @phpstan-type Seal array{page: string, version: int, fingerprint: string, person: string, name: string, hand: array<string, mixed>, how: string, to: string|null, ip: string|null, form: string}
 */
final class Signatures
{
    /** How we knew who it was: signed in to the account of the page, or with the code that went to the address its owner gave. */
    public const HOW = ['signed in', 'code'];

    /**
     * @param  string  $form  the name of the form that was sent, so two forms are never one signature
     * @return Seal
     */
    public static function seal(string $pageId, Page $page, string $person, string $name, Handwriting $hand, string $how, ?string $to, ?string $ip, string $form): array
    {
        return ['page' => $pageId, 'version' => $page->version(), 'fingerprint' => $page->fingerprint(), 'person' => $person, 'name' => $name, 'hand' => $hand->toArray(), 'how' => $how, 'to' => $to, 'ip' => $ip, 'form' => $form];
    }

    /** @param  Seal  $seal */
    public static function press(array $seal): string
    {
        return PageText::fingerprint($seal);
    }

    /**
     * Keeps [$seal] beside its press. Only inside the transaction that saves the press.
     *
     * @param  Seal  $seal
     */
    public static function keep(ClientAgreementSigning $signing, array $seal): void
    {
        ClientAgreementSignature::query()->create(['workspace_id' => $signing->workspace_id, 'user_id' => $signing->user_id, 'client_id' => $signing->client_id, 'agreement_id' => $signing->agreement_id,
            'version' => $seal['version'], 'person' => $seal['person'], 'press' => self::press($seal), 'seal' => PageText::of($seal)]);
    }

    /** Whether [$person] signed the version that stands now. */
    public static function has(Page $page, string $person): bool
    {
        return ($page->answerOf($person)['what'] ?? null) === 'signed';
    }

    /**
     * The signatures under the version that stands now, by person. One that does not belong to its press stops everything: then
     * nothing is shown as signed and no file is made.
     *
     * @return array<string, Signature>
     *
     * @throws Refused
     */
    public static function of(Page $page): array
    {
        $signed = [];
        foreach ($page->kind === Kind::Agreement ? [$page->owner, ...$page->others] : [] as $person) {
            $press = $page->answerOf($person);
            if (($press['what'] ?? null) === 'signed') {
                $signed[$person] = self::checked($page, $person, $press) ?? throw new Refused(Reason::NotWhole);
            }
        }

        return $signed;
    }

    /**
     * Whether every signature under the version that stands now belongs to its press. When one does not, no screen and no file may say
     * that it is signed or agreed, whatever the state of the page is. True for a page that nobody signs.
     */
    public static function areWhole(Page $page): bool
    {
        try {
            self::of($page);

            return true;
        } catch (Refused) {
            return false;
        }
    }

    /**
     * The version of the confirmed page that the agreement was made from; null when nobody can say.
     *
     * @param  array<string, Signature>  $signatures  of()
     */
    public static function sourceVersion(array $signatures): ?int
    {
        $agreement = array_first($signatures)?->agreement;

        return $agreement === null ? null : ClientAgreementSigning::acrossPeople()->where('agreement_id', $agreement)->first(['source_version'])?->source_version;
    }

    /** @param  array<string, mixed>  $press */
    private static function checked(Page $page, string $person, array $press): ?Signature
    {
        $row = ClientAgreementSignature::acrossPeople()->where('press', $press['press'] ?? '')->first();
        // One that cannot be opened any more is as good as gone.
        $text = rescue(static fn (): ?string => $row?->seal, null, false);
        if ($row === null || $text === null || hash('sha256', $text) !== ($press['press'] ?? '')) {
            return null;
        }
        $seal = json_decode($text, true);
        $hand = is_array($seal['hand'] ?? null) ? Handwriting::saved($seal['hand']) : null;
        $isOfThis = [$seal['page'] ?? null, $seal['version'] ?? null, $seal['fingerprint'] ?? null, $seal['person'] ?? null, $seal['name'] ?? null]
            === [$row->agreement_id, $page->version(), $page->fingerprint(), $person, $press['data']['name'] ?? null];

        return $hand === null || ! $isOfThis || ! in_array($seal['how'] ?? null, self::HOW, true) ? null
            : new Signature($person, $seal['name'], $seal['version'], $press['at'], $hand, $seal['how'], $seal['to'] ?? null, $seal['ip'] ?? null, $seal['page']);
    }
}
