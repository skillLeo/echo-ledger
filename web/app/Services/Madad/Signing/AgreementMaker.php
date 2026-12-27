<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use App\Enums\TranscriptKind;
use App\Models\CaptureSession;
use App\Models\ClientAgreementSigning;
use App\Models\User;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\ProjectFacts;
use Illuminate\Support\Facades\DB;

/**
 * Makes an agreement to sign from a page that both said yes to (docs/MADAD_API.md, AG-11). Its lines are those of the page, word for
 * word: only the names, the standard sentences and one sentence of the owner come to it. Looking at it saves nothing. It is made in
 * the same moment as its owner signs it, so a half agreement never stays behind.
 *
 * @phpstan-import-type Seal from Signatures
 */
final class AgreementMaker
{
    /** The lines that are not from the page. Nothing on a page made elsewhere begins like this. */
    public const OURS = 'sign-';

    public const YOURS = 'added by you';

    private const STANDARD = 'standard sentence';

    private const ATTEMPTS = 3;

    private function __construct(private readonly ProjectFacts $door, public readonly string $pageId, public readonly Page $source, public readonly User $owner, private readonly int $workspaceId) {}

    /** Null when the page is not theirs, or nobody can make one from it: it is no summary, or not everybody said yes. */
    public static function of(string $pageId, int $workspaceId, User $owner): ?self
    {
        $door = ProjectFacts::ofAgreement($pageId, $workspaceId, (int) $owner->id);
        $page = $door?->page($pageId);

        return $page === null || $page->kind !== Kind::Confirm || $page->state() !== State::Agreed ? null : new self($door, $pageId, $page, $owner, $workspaceId);
    }

    /** Why nobody may make one from this page: a key of SignWords; null when they may. */
    public function stop(): ?string
    {
        return count($this->source->others) !== 1 ? 'stop_more' : null;
    }

    /**
     * The first words of an agreement that sound like a paper for an official office, in [$language] where it has it; null when none
     * do. The names of the two are not looked at, as long as they stand there as they were typed.
     */
    public static function soundsLikeAnOffice(Page $page, string $language): ?string
    {
        $body = $page->body();
        $names = array_column($page->versions()[0]['points'], 'text', 'id')[Between::LINE] ?? null;
        foreach ([['id' => '', 'title' => $body['title'] ?? []], ...$body['points']] as $line) {
            foreach ($line['id'] === Between::LINE && ($line['text'] ?? null) === $names ? [] : array_intersect_key($line, ['title' => 0, 'label' => 0, 'text' => 0, 'note' => 0]) as $words) {
                if (OfficePaper::subject(array_map(static fn (string $text, string $lang): array => ['text' => $text, 'lang' => $lang], $words, array_keys($words))) !== null) {
                    return $words[$language] ?? array_first($words);
                }
            }
        }

        return null;
    }

    public function projectId(): string
    {
        return $this->door->projectId;
    }

    /** @return list<array<string, mixed>> the questions that nobody answered: they are not in the agreement, and its owner is told */
    public function leftOpen(): array
    {
        return array_values(array_filter($this->source->agreedBody()['points'], static fn (array $line): bool => $line['group'] === 'open'));
    }

    /** The agreement that was made from this version of the page already and has not ended. */
    public function made(): ?string
    {
        $made = ClientAgreementSigning::acrossPeople()->where(['source_id' => $this->pageId, 'source_version' => $this->source->version(), 'user_id' => $this->owner->id, 'workspace_id' => $this->workspaceId])
            ->orderByDesc('id')->pluck('agreement_id')->all();

        return array_find($made, function (string $id): bool {
            $page = $this->door->page($id);

            // One with a broken signature is no agreement any more, so a new one can take its place.
            return $page !== null && ! in_array($page->state(), [State::Closed, State::TakenBack], true) && Signatures::areWhole($page);
        });
    }

    /**
     * The agreement as it would be: to read, with nothing saved.
     *
     * @throws CannotSign
     */
    public function draft(Wishes $wishes): Page
    {
        try {
            return Page::draft($this->body($wishes), $this->source->owner, $this->source->others, Kind::Agreement);
        } catch (Refused) {
            // Only our three kinds of lines are new here, and only what was typed in them can be wrong.
            throw new CannotSign('words', $wishes->own === '' ? null : 'own');
        }
    }

    /** @return array<string, list<array{0: string, 1: array<string, string>}>> */
    public function tags(Page $draft): array
    {
        return LineTags::of($this->door, $this->pageId, $this->source->version(), $draft);
    }

    /**
     * Makes it and signs it for its owner in one step. Sent twice, or from two windows, there is one agreement.
     *
     * @param  string  $seen  the fingerprint of the text that was read
     * @return string the id of the agreement
     */
    public function sign(Wishes $wishes, string $seen, Handwriting $hand, string $form, ?string $ip): string
    {
        return DB::transaction(function () use ($wishes, $seen, $hand, $form, $ip): string {
            // Holds the project until everything here is saved: whoever comes in the same second waits, and then finds this one.
            $this->door->press($this->pageId, static fn (Page $page): State => $page->state());
            if (($made = $this->made()) !== null) {
                return $made;
            }
            if (($stop = $this->stop()) !== null) {
                throw new CannotSign($stop);
            }
            $draft = $this->draft($wishes);
            if (! hash_equals($draft->fingerprint(), $seen)) {
                throw new CannotSign('changed');
            }
            $id = $this->door->addPage($draft->body(), $draft->owner, $draft->others, Kind::Agreement, $this->door->callOfPage($this->pageId));
            $all = StandardSentences::all();
            $signing = ClientAgreementSigning::query()->create(['workspace_id' => $this->workspaceId, 'user_id' => $this->owner->id, 'client_id' => $this->projectId(), 'agreement_id' => $id,
                'source_id' => $this->pageId, 'source_version' => $this->source->version(), 'mail' => $wishes->mail,
                'details' => ['people' => $wishes->people, 'sentences' => array_map(static fn (string $one): int => $all[$one]['version'], array_combine($wishes->sentences, $wishes->sentences))]]);
            (new OwnerSigns($this->door, $signing))->sign($seen, $hand, $form, $ip);

            return $id;
        }, self::ATTEMPTS);
    }

    /** @return array<string, mixed> */
    private function body(Wishes $wishes): array
    {
        $body = $this->source->agreedBody();
        $languages = array_keys($body['title'] ?? array_column($body['people'], 'name', 'id')[$this->source->owner]);
        $names = implode('; ', array_map($wishes->called(...), [$this->source->owner, ...$this->source->others]));
        $lines = [['id' => Between::LINE, 'group' => 'terms', 'tag' => self::YOURS, 'text' => array_combine($languages, array_map(static fn (string $lang): string => SignWords::say($lang, 'between', ['names' => $names]), $languages))]];
        foreach ($wishes->sentences as $id) {
            $text = StandardSentences::all()[$id]['text'];
            $lines[] = ['id' => self::OURS.$id, 'group' => 'terms', 'tag' => self::STANDARD, 'text' => array_intersect_key($text, array_flip($languages)) ?: ['en' => $text['en']]];
        }
        if ($wishes->own !== '') {
            $lines[] = ['id' => self::OURS.'own', 'group' => 'terms', 'tag' => self::YOURS, 'text' => [$wishes->language => $wishes->own]];
        }
        $isKept = static fn (array $line): bool => $line['group'] !== 'open' && ! str_starts_with($line['id'], self::OURS);

        return [...$body, 'points' => [...array_values(array_filter($body['points'], $isKept)), ...$lines]];
    }

    /** Whether the call that the page came from sounded like one. */
    public function wasSaidInCall(): bool
    {
        $id = $this->door->callOfPage($this->pageId);
        $words = $id === null ? null : CaptureSession::query()->where(['user_id' => $this->owner->id, 'workspace_id' => $this->workspaceId])->find($id)?->transcripts()->where('kind', TranscriptKind::Final)->first();

        return $words !== null && OfficePaper::isInCall((static function () use ($words): iterable {
            foreach (Lines::ofCall($words->segments ?? []) as $line) {
                foreach (array_filter([$line->text, $line->second]) as $text) {
                    yield ['text' => $text, 'lang' => $line->language ?? $words->language ?? 'en'];
                }
            }
        })());
    }
}
