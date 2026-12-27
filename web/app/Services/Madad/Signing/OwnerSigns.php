<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use App\Models\ClientAgreementSigning;
use App\Models\User;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\ProjectFacts;
use Illuminate\Support\Facades\DB;

/**
 * An agreement to sign for its owner. They sign first, known by the account they are signed in to, and every new version again. The
 * address for the other person's code is theirs alone to give and to change.
 */
final class OwnerSigns
{
    private const ATTEMPTS = 3;

    public function __construct(private readonly ProjectFacts $door, public readonly ClientAgreementSigning $signing) {}

    /** Null when it is not theirs, or no agreement to sign. */
    public static function of(string $pageId, int $workspaceId, User $owner): ?self
    {
        $signing = ClientAgreementSigning::acrossPeople()->where(['agreement_id' => $pageId, 'workspace_id' => $workspaceId, 'user_id' => $owner->id])->first();
        $door = $signing === null ? null : ProjectFacts::ofAgreement($pageId, $workspaceId, (int) $owner->id);

        return $door === null || $door->page($pageId)?->kind !== Kind::Agreement ? null : new self($door, $signing);
    }

    public function page(): Page
    {
        return $this->door->page($this->signing->agreement_id) ?? throw new Refused(Reason::NotWhole);
    }

    /** @return array<string, list<array{0: string, 1: array<string, string>}>> */
    public function tags(Page $page): array
    {
        return LineTags::of($this->door, $this->signing->source_id, $this->signing->source_version, $page);
    }

    /** Whether it waits for its owner: a version that they have not signed yet. */
    public static function isWanted(Page $page): bool
    {
        return $page->state() === State::Draft && ! Signatures::has($page, $page->owner);
    }

    /** Signs the version with the fingerprint [$seen]. Pressed twice, it is one signature. */
    public function sign(string $seen, Handwriting $hand, string $form, ?string $ip): Page
    {
        return DB::transaction(function () use ($seen, $hand, $form, $ip): Page {
            $seal = null;
            $page = $this->door->press($this->signing->agreement_id, function (Page $page, int $at) use ($seen, $hand, $form, $ip, &$seal): void {
                $seal = null;
                if (Signatures::has($page, $page->owner)) {
                    $page->fingerprint() === $seen || throw new CannotSign('changed');

                    return;
                }
                $name = $this->nameOf($page->owner);
                $seal = Signatures::seal($this->signing->agreement_id, $page, $page->owner, $name, $hand, 'signed in', null, $ip, $form);
                try {
                    $page->sign($page->owner, $seen, $name, Signatures::press($seal), $at, codeOk: true);
                } catch (Refused $no) {
                    throw new CannotSign($no->reason === Reason::OldVersion ? 'changed' : 'not_saved');
                }
            });
            if ($seal !== null) {
                Signatures::keep($this->signing, $seal);
            }

            return $page;
        }, self::ATTEMPTS);
    }

    /**
     * Nobody can sign it any more, and a new one can be made. Pressed twice, it is taken back once.
     *
     * @param  string  $seen  what stood there for its owner (Page::standing)
     */
    public function takeBack(string $seen): void
    {
        try {
            $this->door->press($this->signing->agreement_id, static function (Page $page, int $at) use ($seen): void {
                // An answer or a signature that came in this second is read first.
                hash_equals($page->standing(), $seen) || throw new Refused(Reason::OldVersion);
                $page->takeBack($at);
            });
        } catch (Refused $no) {
            $no->reason === Reason::TakenBack || throw new CannotSign('changed');
        }
    }

    /** The name that the agreement has for [$person]. */
    public function nameOf(string $person): string
    {
        return $this->signing->details['people'][$person]['name'] ?? '';
    }

    /** Another address for the code. A code that went to the old one stops working at once, because it was meant for that one. */
    public function codeGoesTo(string $mail): void
    {
        $this->signing->update(['mail' => $mail]);
    }
}
