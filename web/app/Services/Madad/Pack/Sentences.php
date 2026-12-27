<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Exceptions\ApiError;
use App\Jobs\WriteSentencesJob;
use App\Models\Client;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallRights;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Spending;
use App\Services\Usage\PaidCall;
use App\Services\Usage\UnusableAnswer;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "You can begin with": up to three questions for the page before a call. A model writes them once from the points the page
 * shows, behind the page, and code checks each one before it is kept and again before it is shown (SentenceCheck): the
 * person can have written a new private rule since.
 *
 * They are kept with a mark of the points they were made from. Other points by now, and they are not shown any more. For
 * one mark there is one question, whatever came of it, and for one project one question at a time: its row is made under
 * the lock of the project before it is sent (ProjectFacts::takeSentences).
 *
 * @phpstan-import-type Sentence from SentenceCheck
 *
 * @phpstan-type Shown array{state: 'none'|'writing'|'ready', items: list<array{id: string, lang: string, text: string, meaning: array<string, string>}>}
 */
final readonly class Sentences
{
    /** Its name in the usage of the person. */
    public const USE_CASE = 'client_'.self::PURPOSE;

    private const PURPOSE = 'call_sentences';

    private const NONE = ['state' => 'none', 'items' => []];

    /** So many seconds after it began nobody waits for a question any more: its job is gone. */
    private const LONGEST = 120;

    /** So long the page does not try again after a question that was not sent, in seconds. */
    private const AGAIN = 600;

    /** Somebody who answers three questions of the page one after the other changes the facts three times. */
    private const SETTLES = 20;

    public function __construct(private SentenceWriter $writer, private AiSteps $steps, private ClientWorkspace $workspace, private CallRights $rights, private Spending $spending) {}

    /**
     * What the page of [$file] says about its sentences. Has them written when they are missing and may be asked for: it
     * never promises any that nobody writes.
     *
     * @param  array<string, mixed>  $page  BeforeCall::page
     * @return Shown
     */
    public function onPage(Client $file, Known $known, array $page): array
    {
        $points = SentencePoint::ofPage($known, $page);
        if ($points === []) {
            return self::NONE;
        }
        $mark = self::mark($file, $points);
        $asked = $known->door->sentences();
        $own = array_find($asked, static fn (array $row): bool => $row['mark'] === $mark);
        if ($own !== null) {
            $isWriting = $own['state'] === 'writing' && $own['asked_at']->gt(now()->subSeconds(self::LONGEST));

            return $isWriting ? ['state' => 'writing', 'items' => []] : ['state' => 'ready', 'items' => $this->shown($file, $known, $points, $own['items'] ?? [])];
        }
        $waits = self::waits($mark);
        $now = now()->getTimestamp();
        $isSent = false;
        if (! Cache::has($waits) && $this->may($file, $known, $points) !== null && Cache::add($waits, $now, self::AGAIN)) {
            $isBusy = array_any($asked, static fn (array $row): bool => $row['asked_at']->gt(now()->subSeconds(self::AGAIN)));
            WriteSentencesJob::dispatch($file->id)->delay($isBusy ? self::SETTLES : null);
            $isSent = true;
        }

        // Sent, and forgotten since: another question of this project is on its way, and the page looks again.
        return $now - (int) Cache::get($waits, $isSent ? $now : 0) < self::LONGEST ? ['state' => 'writing', 'items' => []] : self::NONE;
    }

    /** Asks for the sentences of [$file], once for what it knows now, and keeps those that are right. */
    public function write(Client $file): void
    {
        $known = Known::of($file);
        $points = SentencePoint::ofPage($known, BeforeCall::page($file, $known));
        if ($points === []) {
            return;
        }
        $mark = self::mark($file, $points);
        $may = null;
        $isRefused = false;
        // Counted and booked while nobody else can do the same for this project.
        $isMine = $known->door->takeSentences($mark, self::LONGEST, function () use ($file, $known, $points, &$may, &$isRefused): bool {
            $may = $this->may($file, $known, $points);

            return ! ($isRefused = $may === null);
        });
        if (! $isMine || $may === null) {
            // Another question of this project is on its way: the page asks again when it looks the next time.
            $isRefused ? self::notNow($mark) : Cache::forget(self::waits($mark));

            return;
        }
        $kept = [];
        try {
            $payer = ['user' => (int) $file->user_id, 'workspace' => (int) $file->workspace_id, 'client' => $file->id, 'session' => null];
            $worst = SentenceWriter::worst($points, $may['model']);
            $answer = $this->workspace->spend($payer, self::PURPOSE, $worst, fn (): array => $this->writer->write($points, $may['model'], $may['timeout_ms']), may: fn () => $this->spending->check($payer, $worst));
            $kept = $this->check($known, $points)->right($answer['sentences']);
        } catch (Throwable $e) {
            if (! $e instanceof UnusableAnswer && ! PaidCall::lostOnTheWay($e)) {
                // Nobody worked on it, so it was no question. The page tries again, but not at once.
                $known->door->dropSentences($mark);
                self::notNow($mark);
                if ($e instanceof ApiError || PaidCall::unworked($e)) {
                    return;
                }

                throw $e;
            }
        }
        $known->door->keepSentences($mark, $kept);
    }

    /**
     * What is kept for [$file] now, for the export of the person: their own words by language.
     *
     * @return list<array<string, string>>
     */
    public static function kept(Client $file): array
    {
        $rows = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id)->sentences();

        return array_map(static fn (array $one): array => array_diff_key($one, ['n' => 0]), array_merge(...array_map(static fn (array $row): array => $row['items'] ?? [], $rows)));
    }

    /** Every night: those made from facts that are not the ones of the page any more go, also in a project nobody opens. Asks nobody. */
    public static function forgetOld(): void
    {
        foreach (ProjectFacts::withSentences() as $id) {
            $file = Client::query()->withoutGlobalScopes()->find($id);
            if ($file !== null) {
                // One project that cannot be read keeps no other one waiting.
                rescue(static function () use ($file): void {
                    $known = Known::of($file);
                    $known->door->keepOnlySentences(self::mark($file, SentencePoint::ofPage($known, BeforeCall::page($file, $known))));
                });
            }
        }
    }

    /**
     * What a question may take now, or null: AI is off for this project or in the plan, a call of it is being read, there is
     * no money, or the switch in Admin is off or its limits are reached.
     *
     * @param  non-empty-list<SentencePoint>  $points
     * @return array{model: string, timeout_ms: int}|null
     */
    private function may(Client $file, Known $known, array $points): ?array
    {
        $person = User::query()->find($file->user_id);
        $workspaceId = (int) $file->workspace_id;
        if ($person === null || ! $file->ai_notes || in_array('reading', array_merge(...array_values($known->door->sourceStates())), true)
            || $this->rights->inPlan(array_intersect(['sentences'], $this->rights->switchedOn($person, $workspaceId)), $person, $workspaceId) === []) {
            return null;
        }
        try {
            $this->workspace->assertCanSpend($workspaceId);
        } catch (ApiError) {
            return null;
        }
        $most = array_map(static fn (string $model): float => SentenceWriter::mostCents($points, $model), $this->steps->row('before_call')['models'] ?? []);
        $spent = UsageLedgerEntry::query()->withoutGlobalScopes()->where(['client_id' => $file->id, 'use_case' => self::USE_CASE]);
        $lastCall = $known->door->counts()['last_call_at'];
        if ($lastCall !== null) {
            $spent->where('occurred_at', '>', $lastCall);
        }
        $may = $most === [] ? null : $this->steps->ask('before_call', (clone $spent)->count(), 100 * (float) $spent->sum('cost_usd'), max($most));

        return $may === null ? null : ['model' => $may['models'][0], 'timeout_ms' => (int) $may['timeout_ms']];
    }

    /**
     * @param  list<SentencePoint>  $points
     * @param  list<Sentence>  $items
     * @return list<array{id: string, lang: string, text: string, meaning: array<string, string>}>
     */
    private function shown(Client $file, Known $known, array $points, array $items): array
    {
        $language = self::spokenIn($file, $known);

        return array_map(static function (array $one) use ($language): array {
            $texts = array_diff_key($one, ['n' => 0]);

            return ['id' => "s{$one['n']}", 'lang' => $language, 'text' => $texts[$language], 'meaning' => array_diff_key($texts, [$language => 0])];
        }, $this->check($known, $points)->right($items));
    }

    /** @param  list<SentencePoint>  $points */
    private function check(Known $known, array $points): SentenceCheck
    {
        return new SentenceCheck($points, $known->door->privateRules(), $known->topics);
    }

    /** The language the other side speaks: of their newest words in a call, else of any words in one, else of the project. */
    private static function spokenIn(Client $file, Known $known): string
    {
        $spoken = array_filter($known->facts, static fn (array $fact): bool => $fact['language'] !== null && in_array($fact['source']['type'], ['call', 'voice_note'], true));
        $theirs = array_find($spoken, static fn (array $fact): bool => $fact['said_by'] === 'them') ?? array_find($spoken, static fn (): bool => true);
        $language = strtolower(substr((string) ($theirs['language'] ?? $file->contacts()->whereNotNull('language')->orderBy('id')->value('language') ?? $file->language), 0, 2));

        return in_array($language, SentenceCheck::LANGUAGES, true) ? $language : 'en';
    }

    /**
     * What [$points] are, without saying them.
     *
     * @param  list<SentencePoint>  $points
     */
    private static function mark(Client $file, array $points): string
    {
        $sent = array_map(static fn (SentencePoint $point): array => $point->sent(), $points);

        return hash_hmac('sha256', json_encode([$file->id, SentenceWriter::VERSION, $sent], JSON_THROW_ON_ERROR), 'client-sentences|'.config('app.key'));
    }

    /** While this is there the page has no other question sent for [$mark]. It holds when the last one was wanted. */
    private static function waits(string $mark): string
    {
        return "madad-sentences:{$mark}";
    }

    private static function notNow(string $mark): void
    {
        Cache::put(self::waits($mark), 0, self::AGAIN);
    }
}
