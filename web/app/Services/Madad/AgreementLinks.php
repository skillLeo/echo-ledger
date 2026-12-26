<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\WorkspaceRole;
use App\Models\ClientAgreementAnswer;
use App\Models\ClientAgreementLink;
use App\Models\User;
use App\Services\Deletions\DeletionList;
use App\Services\InterfaceFlags;
use App\Support\ServerNames;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The links to the page where a client says whether an agreement is right (docs/MADAD_API.md, MM-13a).
 *
 * - The address holds 32 random bytes and nothing else; only their SHA-256 is stored. Several links may lead to one
 *   agreement; each shows its newest version that was sent.
 * - A link ends DAYS after it was last sent or last answered (opening it does not count), at the latest MOST_DAYS after it
 *   was made. Taken back, it is over at once and for good, and so is it while its person no longer works in its workspace,
 *   is deleting their account, or does not have `md_agreed`.
 * - An answer needs the fingerprint of the text that was shown and the one-time code of a page opened before. What is
 *   saved says that someone with the link answered, never who.
 *
 * It reads an agreement only through the one method that the door of a project has for a page.
 *
 * A link to a page after a call is a row here too, of one person of that page (PageLinks): what every link needs, to be found, locked,
 * kept open and taken back, is the same for both. Neither kind opens as the other.
 */
final class AgreementLinks
{
    public const DAYS = 90;

    public const MOST_DAYS = 365;

    /** Answers one link takes in 24 hours. */
    public const ANSWERS_A_DAY = 5;

    /** How long an opened page can still send its answer. */
    public const CODE_HOURS = 24;

    public const SAVED = 'saved';

    /** The text is another one now: nobody says yes to words they did not see. */
    public const CHANGED = 'changed';

    /** The code is not this page's, or too old. */
    public const NO_CODE = 'no_code';

    public const TOO_MANY = 'too_many';

    public const GONE = 'gone';

    public function __construct(private readonly InterfaceFlags $flags, private readonly PageSwitch $switch) {}

    /**
     * A new link to the agreement whose first version is [$agreementId]; its address is given this once. The agreement must
     * have been sent: before that there is nothing to show.
     *
     * @return array{link: ClientAgreementLink, url: string}
     */
    public function make(string $agreementId, string $projectId, int $workspaceId, int $userId): array
    {
        if (ProjectFacts::onPage($agreementId, $projectId, $workspaceId, $userId) === null) {
            throw new LogicException('A link needs an agreement of this project that was sent and not taken back.');
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $link = ClientAgreementLink::query()->create(['workspace_id' => $workspaceId, 'user_id' => $userId, 'client_id' => $projectId, 'agreement_id' => $agreementId,
            'token_hash' => hash('sha256', $token), 'last_sent_at' => now(), 'ends_at' => now()->addDays(self::DAYS)]);

        return ['link' => $link, 'url' => ServerNames::onMain(fn (): string => url('/m/a/'.$token))];
    }

    /** The person sent the link once more: it stays open for DAYS from now. False for one that is over: it never opens again. */
    public function sentAgain(ClientAgreementLink $link): bool
    {
        return DB::transaction(function () use ($link): bool {
            $now = $this->locked($link);

            return $now !== null && $this->keptOpen($now, 'last_sent_at');
        });
    }

    /** Takes every link to the agreement back, with all its versions, from the next request on. */
    public function takeBack(string $agreementId, int $workspaceId, int $userId): void
    {
        DB::transaction(static function () use ($agreementId, $workspaceId, $userId): void {
            $open = ClientAgreementLink::acrossPeople()->where('agreement_id', $agreementId)->where('workspace_id', $workspaceId)->where('user_id', $userId)
                ->whereNull('withdrawn_at')->lockForUpdate()->get();
            // One by one: each tells the list of deletions, so a restored backup does not open it again (DeletedKinds).
            foreach ($open as $link) {
                $link->update(['withdrawn_at' => now()]);
            }
        });
    }

    /**
     * A new version of the agreement [$firstId] was sent (null: it is the first one). In an older copy of the database its links still
     * show the version before, and a yes would go to that one's price: a restored backup takes them back, and the person
     * sends the agreement again.
     */
    public static function newVersionSent(?string $firstId, int $workspaceId, int $userId): void
    {
        if ($firstId !== null) {
            ClientAgreementLink::acrossPeople()->where('agreement_id', $firstId)->where('workspace_id', $workspaceId)->where('user_id', $userId)
                ->whereNull('withdrawn_at')->get()->each(static fn (ClientAgreementLink $link) => DeletionList::note('agreement_link', $link));
        }
    }

    /**
     * The link of [$token] and what its page shows; null for every link that does not open, whatever the reason.
     *
     * @return array{link: ClientAgreementLink, page: AgreementOnPage}|null
     *
     * @phpstan-impure what stands there may be another version a moment later
     */
    public function open(string $token): ?array
    {
        $link = $this->find($token, ofPage: false);
        $page = $link === null ? null : ProjectFacts::onPage($link->agreement_id, $link->client_id, $link->workspace_id, $link->user_id);

        return $page === null ? null : ['link' => $link, 'page' => $page];
    }

    /** The open link of [$token] whose owner is there; [$ofPage] of a page after a call, else of an agreement. */
    public function find(string $token, bool $ofPage): ?ClientAgreementLink
    {
        $link = ClientAgreementLink::acrossPeople()->where('token_hash', hash('sha256', $token))->first();

        return $link instanceof ClientAgreementLink && ($link->person !== null) === $ofPage && $link->isOpen() && $this->ownerThere($link) ? $link : null;
    }

    /** The last answer to the version [$page] shows, through this link. */
    public function lastAnswer(ClientAgreementLink $link, AgreementOnPage $page): ?ClientAgreementAnswer
    {
        return $link->answers()->where('agreement_id', $page->id)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** A code for the buttons of one opened page: it saves one answer, within CODE_HOURS, through this link only. */
    public function code(ClientAgreementLink $link): string
    {
        $part = bin2hex(random_bytes(16)).'.'.now()->addHours(self::CODE_HOURS)->getTimestamp();

        return $part.'.'.self::seal($link, $part);
    }

    /**
     * Saves one answer: "yes", or "different" with the [$line] that was tapped and the client's own [$words] (at most
     * 500 letters, checked by the caller). The same press sent twice is saved once and answers SAVED both
     * times; another answer with a code that was used is NO_CODE.
     *
     * @return self::SAVED|self::CHANGED|self::NO_CODE|self::TOO_MANY|self::GONE
     */
    public function answer(ClientAgreementLink $link, string $fingerprint, string $code, string $answer, ?int $line = null, ?string $words = null): string
    {
        if (self::pressOf($link, $code) === null) {
            return self::NO_CODE;
        }

        return DB::transaction(function () use ($link, $fingerprint, $code, $answer, $line, $words): string {
            // One answer at a time for a link: the same press twice, a sixth answer and a take back each find what came before.
            $now = $this->locked($link);
            if ($now === null) {
                return self::GONE;
            }
            $before = $now->answers()->where('code_hash', hash('sha256', $code))->first();
            if ($before instanceof ClientAgreementAnswer) {
                // The phone's Back button brings a page back with its old code: other words are not saved, and the page says so.
                return $before->answer === $answer && $before->line === $line && $before->words === $words ? self::SAVED : self::NO_CODE;
            }
            if ($now->answers()->where('created_at', '>', now()->subDay())->count() >= self::ANSWERS_A_DAY) {
                return self::TOO_MANY;
            }
            $page = ProjectFacts::onPage($now->agreement_id, $now->client_id, $now->workspace_id, $now->user_id);
            if ($page === null) {
                return self::GONE;
            }
            if (! $page->answer($fingerprint, $answer, $words)) {
                return self::CHANGED;
            }
            ClientAgreementAnswer::query()->create(['link_id' => $now->id, 'agreement_id' => $page->id, 'version' => $page->version, 'fingerprint' => $page->fingerprint,
                'answer' => $answer, 'line' => $line, 'words' => $words, 'code_hash' => hash('sha256', $code)]);
            $this->keptOpen($now, 'last_answer_at');

            return self::SAVED;
            // Two links to one agreement pressed at the same moment: MariaDB refuses one of them, and it is tried again.
        }, 3);
    }

    /** [$link] read again under its lock, while it is open. */
    public function locked(ClientAgreementLink $link): ?ClientAgreementLink
    {
        $now = ClientAgreementLink::acrossPeople()->whereKey($link->id)->lockForUpdate()->first();

        return $now?->isOpen() === true ? $now : null;
    }

    /** Open for DAYS from now. [$because]: the column that keeps when it was sent or answered; null when it was only used. */
    public function keptOpen(ClientAgreementLink $link, ?string $because = null): bool
    {
        $last = $link->created_at->copy()->addDays(self::MOST_DAYS);

        return $link->update([...($because === null ? [] : [$because => now()]), 'ends_at' => Carbon::now()->addDays(self::DAYS)->min($last)]);
    }

    /** Whether the link's owner still works in its workspace, keeps their account and has the agreements, or the pages after a call. */
    private function ownerThere(ClientAgreementLink $link): bool
    {
        $owner = User::query()->whereKey($link->user_id)->whereNull('deletes_at')->first();
        $role = DB::table('workspace_user')->where('workspace_id', $link->workspace_id)->where('user_id', $link->user_id)->value('role');

        return $owner instanceof User && is_string($role) && WorkspaceRole::tryFrom($role)?->records() === true
            && ($link->person === null ? $this->flags->active(InterfaceFlags::MD_AGREED, $owner, $link->workspace_id) : $this->switch->isOn($owner, $link->workspace_id));
    }

    /** Which press [$code] is: random, one for each opened page. Null when it is not a code of [$link], or too old. */
    public static function pressOf(ClientAgreementLink $link, string $code): ?string
    {
        return preg_match('/\A(([0-9a-f]{32})\.([0-9]{10}))\.([0-9a-f]{64})\z/', $code, $m) === 1
            && hash_equals(self::seal($link, $m[1]), $m[4]) && (int) $m[3] > now()->getTimestamp() ? $m[2] : null;
    }

    private static function seal(ClientAgreementLink $link, string $part): string
    {
        return hash_hmac('sha256', 'agreement-answer|'.$link->id.'|'.$part, (string) config('app.key'));
    }
}
