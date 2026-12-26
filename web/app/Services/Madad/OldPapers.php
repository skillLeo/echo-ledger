<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Madad\Reading\PaperPrice;
use App\Services\Madad\Reading\ReadingCredits;
use App\Services\Madad\Reading\ReadPapers;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The papers of a file that wait for a yes to their price (docs/MADAD_API.md, MM-03d): long ones, old ones and those of a
 * stranger. What each costs, the yes to that very sum, how far it is, and which could not be read. The app's addresses and
 * the page of the website ask the same here.
 *
 * Nothing is paid without a yes to a sum. A paper that waits already, is being read or was read is not asked for again, so two
 * devices that say yes pay once.
 *
 * @phpstan-type Paper array{paper_id: string, name: string, pages: int, usd: float, again: bool}
 * @phpstan-type Price array{papers: int, pages: int, usd: float}
 * @phpstan-type Shown array{papers: list<Paper>, price: Price, more: int, counting: int, waiting: int, done: int, waits_for: string|null, failed: list<array{paper_id: string, name: string, why: string}>, look_again: bool, credits_left_usd: float, off: array{code: string, message: string}|null}
 */
final readonly class OldPapers
{
    /** Why a paper cannot be read at all, in one of the words an app has a sentence for; anything else is `not_readable`. */
    private const WHY = ['password' => 'password', 'large' => 'too_large'];

    /** What a paper that waits is waiting for. Any other word: only for its turn. */
    private const WAITS_FOR = ['money' => 'credits', 'key' => 'ai', 'no_reader' => 'ai', 'off' => 'ai'];

    private function __construct(private Client $file, private User $person, private ProjectFacts $door, private ReadingCredits $credits) {}

    /** Those of [$file], for its own person only: the caller has checked who asks. What reads them is made once something can. */
    public static function of(Client $file, User $person): self
    {
        return new self($file, $person, ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id), app(ReadingCredits::class));
    }

    /** @return Shown */
    public function shown(): array
    {
        $refusal = $this->refusal();
        if ($refusal === null) {
            app(ReadPapers::class)->priceOf($this->file, $this->person); // Those that nobody counted yet are counted from now on.
        }
        $far = $this->door->papersHowFar();
        $names = $this->names();
        $unread = array_values(array_filter($this->door->unreadPapers(), static fn (array $paper): bool => $paper['pages'] > 0));
        $papers = array_map(static fn (array $paper): array => ['paper_id' => $paper['client_file_id'], 'name' => $names[$paper['client_file_id']] ?? '', 'pages' => (int) $paper['pages'],
            'usd' => PaperPrice::usd((int) $paper['pages']), 'again' => $far[$paper['client_file_id']]['state'] === 'failed'], array_slice($unread, 0, (int) config('madad.MM-03d.most_papers')));
        $pages = array_sum(array_column($papers, 'pages'));

        return [
            'papers' => $papers,
            'price' => ['papers' => count($papers), 'pages' => $pages, 'usd' => PaperPrice::usd(...array_column($papers, 'pages'))],
            'more' => count($unread) - count($papers),
            ...self::counts($far),
            'failed' => $this->failed($far, $names),
            'credits_left_usd' => $this->credits->left($this->file),
            'off' => $refusal === null ? null : ['code' => $refusal->apiCode(), 'message' => $refusal->said()],
        ];
    }

    /**
     * The yes to [$papers] for [$usd], as the person saw them. When they cost more by now, or one of them is no longer in this
     * file, nothing is read.
     *
     * @param  list<string>  $papers
     *
     * @throws ApiError 409 price_changed with the new `price`, 409 not_enough_credits, or why nothing can be read now
     */
    public function read(array $papers, float $usd): void
    {
        $refusal = $this->refusal();
        if ($refusal !== null) {
            throw $refusal;
        }
        $papers = array_values(array_unique($papers));
        if (array_diff($papers, array_keys($this->names())) !== []) {
            throw new NotFoundHttpException;
        }
        $reading = app(ReadPapers::class);
        ['counting' => $counting] = $price = $reading->priceOf($this->file, $this->person, $papers);
        $left = $this->credits->left($this->file);
        if ($price['usd'] <= $usd && $price['usd'] > $left) {
            throw new ApiError(409, 'not_enough_credits', 'You have :left of AI credits left this month. That is not enough for this.', values: ['left' => '$'.number_format($left, 2)]);
        }
        if ($price['usd'] <= $usd) {
            $this->credits->mustHold($this->file, $price['usd']);
        }
        // One whose pages nobody counted has no price that anybody saw.
        if ($counting > 0 || $reading->readOld($this->file, $this->person, $usd, $papers) === null) {
            unset($price['counting']);
            throw new ApiError(409, 'price_changed', 'The price changed, so nothing was read. Look at the new one first.', ['price' => $price]);
        }
    }

    private function refusal(): ?ApiError
    {
        return $this->credits->whyNot($this->file, 'AI notes are off for this project. Turn them on to read its files.')
            ?? (ReadPapers::isOn() ? null : new ApiError(409, 'ai_unavailable', ClientWorkspace::NOT_SET_UP));
    }

    /** @return array<string, string> the papers of this file that can be opened, by their id */
    private function names(): array
    {
        return ClientFile::query()->withoutGlobalScopes()->where(['client_id' => $this->file->id, 'workspace_id' => $this->file->workspace_id, 'user_id' => $this->file->user_id])
            ->where('status', 'ready')->pluck('name', 'id')->map(strval(...))->all();
    }

    /**
     * `waiting` are those with a known price that are read soon or wait for something: the person said yes to them, or they
     * were short and the credits ended. A new one that is read by itself is only a reason to look again.
     *
     * @param  array<string, array{state: string, reason: string|null, pages: int|null}>  $far
     * @return array{counting: int, waiting: int, done: int, waits_for: string|null, look_again: bool}
     */
    private static function counts(array $far): array
    {
        $counting = $waiting = $done = 0;
        $waitsFor = null;
        $moves = false;
        foreach ($far as ['state' => $state, 'reason' => $reason, 'pages' => $pages]) {
            if ($state === 'price') {
                $counting += $reason === 'long' ? 0 : 1;
            } elseif ($state === 'read') {
                $done++;
            } elseif (in_array($state, ['waiting', 'reading'], true)) {
                $waiting += $pages === null ? 0 : 1;
                $waitsFor = self::WAITS_FOR[$reason] ?? $waitsFor;
                $moves = $moves || ! isset(self::WAITS_FOR[$reason]);
            }
        }

        return ['counting' => $counting, 'waiting' => $waiting, 'done' => $done, 'waits_for' => $waitsFor, 'look_again' => $moves || $counting > 0];
    }

    /**
     * Those that nobody can say yes to, because they could not even be counted: a file with a password, one that is no paper.
     *
     * @param  array<string, array{state: string, reason: string|null, pages: int|null}>  $far
     * @param  array<string, string>  $names
     * @return list<array{paper_id: string, name: string, why: string}>
     */
    private function failed(array $far, array $names): array
    {
        $failed = array_filter($far, static fn (array $paper, string $id): bool => $paper['state'] === 'failed' && ! ($paper['pages'] > 0) && isset($names[$id]), ARRAY_FILTER_USE_BOTH);

        return array_slice(array_map(static fn (string $id, array $paper): array => ['paper_id' => $id, 'name' => $names[$id], 'why' => self::WHY[$paper['reason']] ?? 'not_readable'],
            array_keys($failed), $failed), 0, (int) config('madad.MM-03d.most_papers'));
    }
}
