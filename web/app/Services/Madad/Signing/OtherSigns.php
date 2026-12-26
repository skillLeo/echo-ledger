<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use App\Models\ClientAgreementLink;
use App\Models\ClientAgreementSigning;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageOnLink;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\PageLinks;
use SensitiveParameter;

/**
 * An agreement for the other person, on their link: the code goes to the address that the owner gave, and with it they sign exactly
 * the text that they read. A press goes the way of every answer (PageLinks::answer): one transaction, with the project locked.
 */
final class OtherSigns
{
    private function __construct(public readonly ClientAgreementLink $link, public readonly PageOnLink $on, public readonly ClientAgreementSigning $signing, public readonly string $person, private readonly PageLinks $links, private readonly SignCodes $codes) {}

    /** Null when there is nothing to sign for whoever has [$link]. */
    public static function of(ClientAgreementLink $link, PageOnLink $on): ?self
    {
        $person = (string) $link->person;
        $signing = $on->page->kind !== Kind::Agreement || ! in_array($person, $on->page->others, true) ? null
            : ClientAgreementSigning::acrossPeople()->where(['agreement_id' => $link->agreement_id, 'client_id' => $link->client_id, 'user_id' => $link->user_id])->first();

        return $signing === null ? null : new self($link, $on, $signing, $person, app(PageLinks::class), app(SignCodes::class));
    }

    /** Where the code goes, with most of its letters covered. */
    public function address(): string
    {
        return SignCodes::covered($this->signing->mail);
    }

    /** Whether they can sign the version that is open: not signed yet, still out, and not too old. */
    public function may(): bool
    {
        $page = $this->on->page;

        return $page->state()->isOut() && ! Signatures::has($page, $this->person) && ! $this->isLate() && ! AgreementMaker::isForAnOffice($page->body());
    }

    public function sendCode(string $language): void
    {
        $this->may() ? $this->codes->send($this->signing, $this->on->page, $this->person, $language) : throw new CannotSign('changed');
    }

    /**
     * @param  string  $form  the one-time code of the form that was opened, not the one from the email
     * @param  string  $seen  the fingerprint of the text that was read
     *
     * @throws CannotSign
     * @throws Refused
     */
    public function sign(string $form, string $seen, string $name, Handwriting $hand, #[SensitiveParameter] string $digits, ?string $ip): Page
    {
        $press = AgreementLinks::pressOf($this->link, $form) ?? throw new Refused(Reason::BadPress);
        $page = $this->on->page;
        if (Signatures::has($page, $this->person)) {
            return $page->fingerprint() === $seen ? $page : throw new Refused(Reason::OldVersion);
        }
        // Before the code is looked at: it costs nobody a try that the text is another one now.
        if ($page->fingerprint() !== $seen) {
            throw new Refused(Reason::OldVersion);
        }
        if (! $this->may()) {
            throw new Refused($this->isLate() ? Reason::TooOld : Reason::NotPossibleNow);
        }
        if (! $this->codes->isRight($this->signing, $page, $this->person, $digits)) {
            throw new CannotSign('code_wrong', 'digits');
        }

        return $this->links->answer($this->link, $this->on, $form, function (Page $page, string $person, string $id, int $at) use ($press, $seen, $name, $hand, $digits, $ip): void {
            if (Signatures::has($page, $person) && $page->fingerprint() === $seen) {
                return; // The same press came twice, or from two phones: the first one is the signature.
            }
            $to = $this->codes->spend($this->signing, $page, $person, $digits);
            $seal = Signatures::seal($this->signing->agreement_id, $page, $person, $name, $hand, 'code', $to, $ip, $press);
            $page->sign($person, $seen, $name, Signatures::press($seal), $at, codeOk: true);
            Signatures::keep($this->signing, $seal);
        });
    }

    private function isLate(): bool
    {
        $sent = array_find(array_reverse($this->on->page->events()), static fn (array $event): bool => $event['what'] === 'sent');

        return $sent !== null && now()->getTimestamp() - $sent['at'] > Page::ANSWER_DAYS * 86_400;
    }
}
