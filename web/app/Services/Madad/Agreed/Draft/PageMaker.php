<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientPageDraft;
use App\Models\Transcript;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\EngineWait;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\LanguageSwitch;
use App\Services\Madad\PageDrafts;
use App\Services\Madad\PagesAMonth;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\Madad\Sending\FirstName;
use App\Services\Madad\Where;
use App\Services\SettingsRepository;
use App\Services\Titles\GenericTitles;
use Closure;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Prepares a page after a call, one step at a time: the call is read for facts (once, for everything: Reading\CallReader), code
 * makes points of them, one model writes the lines, another one checks them. Each paid step is saved before the next begins, so
 * a job that dies loses one question at most, and nobody asks the same one a fourth time.
 *
 * @phpstan-import-type Call from PointGate
 * @phpstan-import-type About from Points
 * @phpstan-import-type Draft from PageLines
 * @phpstan-import-type DraftBody from ClientPageDraft
 *
 * @phpstan-type World array{session: CaptureSession, file: Client, owner: User, door: ProjectFacts, lines: list<Line>, about: About, call: Call, hash: string, voice: string|null}
 */
final class PageMaker
{
    /** The first try and two more. */
    private const TRIES = 3;

    /** So often a page begins again because its call got other words while it was made. */
    private const ROUNDS = 3;

    /** A question that is answered since so many minutes is not answered any more: its worker is gone. */
    private const LOST_MINUTES = 8;

    /** The owner looks at the screen for so many minutes; after that the words of the call are waited for more slowly. */
    private const LOOKS_MINUTES = 6;

    /** After that a backup engine writes the call down. */
    private const BEST_ENGINE_MINUTES = 3;

    private const SOON = 10;

    private const LATER = 300;

    /** With words in hand nobody waits longer than this for a busy company or for money. */
    private const PATIENCE_MINUTES = 45;

    /** The best engine for Urdu can take hours; a day later no words come any more. */
    private const WORDS_HOURS = 24;

    public function __construct(
        private readonly PageDrafts $drafts,
        private readonly ReadForFacts $reading,
        private readonly CallReader $calls,
        private readonly Paying $paying,
        private readonly PageWriter $writer,
        private readonly SecondReader $second,
        private readonly ClientWorkspace $workspace,
        private readonly SettingsRepository $settings,
        private readonly EngineWait $engines,
        private readonly PagesAMonth $month,
    ) {}

    /**
     * One step.
     *
     * @return int|null in so many seconds comes the next one; null: there is none
     */
    public function step(string $draftId): ?int
    {
        $draft = ClientPageDraft::query()->withoutGlobalScopes()->find($draftId);
        if ($draft === null || $draft->state === 'failed') {
            return null;
        }
        $session = CaptureSession::acrossPeople()->find($draft->capture_session_id);
        $file = $session === null ? null : $this->workspace->projectOf($session);
        $owner = User::query()->find($draft->user_id);
        if ($session === null || $file === null || $owner === null || $file->id !== $draft->client_id) {
            $session === null ? null : $draft->delete(); // in the bin it waits for its call

            return null;
        }
        if (! $this->drafts->mayMake($file, $owner)) {
            return $draft->state === 'ready' ? null : $this->fail($draft, 'key');
        }
        $transcript = $session->finalTranscript()->first();
        if ($transcript === null || $transcript->status !== TranscriptStatus::Completed) {
            // Somebody waits for this page, so its call does not wait for hours for the best engine.
            $transcript === null || $draft->state === 'ready' ? null : $this->engines->hurry($transcript, self::BEST_ENGINE_MINUTES);

            return match (true) {
                $draft->state === 'ready' => null, // it hears of the new words when they are there
                $draft->wanted_at->isBefore(now()->subHours(self::WORDS_HOURS)) => $this->fail($draft, 'words'),
                default => $this->isWatched($draft) ? self::SOON : self::LATER,
            };
        }
        $world = $this->world($session, $file, $owner, $transcript);
        if ($draft->body !== null && PageDrafts::isOtherVoice($draft, $world['voice'])) {
            $draft->fill(['state' => 'waiting', 'reason' => null, 'tries' => 0, 'rounds' => 0, 'busy_at' => null, 'text_hash' => null, 'body' => null, 'wanted_at' => now()])->save(); // "me" was "them"
        }
        if ($draft->state === 'ready') {
            $this->compare($draft, $world);

            return null;
        }
        if ($draft->busy_at?->isAfter(now()->subMinutes(self::LOST_MINUTES))) {
            return self::SOON;
        }
        if (! $this->calls->mayRead($file, $owner, $session, $world['lines'])) {
            return $this->fail($draft, LanguageSwitch::REASON); // also of a call that was read while its language was open
        }
        if (! $this->month->take($session->id, $owner, (int) $file->workspace_id)) {
            return $this->fail($draft, 'month'); // Nothing stood on it, so it was given back, and others took the last one meanwhile.
        }
        $wait = $this->untilRead($draft, $world, $transcript);
        if ($wait !== false) {
            return $wait;
        }
        if ($draft->text_hash !== null && $draft->text_hash !== $world['hash']) {
            if ($draft->rounds >= self::ROUNDS) {
                return $this->fail($draft, 'words');
            }
            $draft->fill(['state' => 'waiting', 'rounds' => $draft->rounds + 1, 'text_hash' => null, 'body' => null])->save();
        }

        return $draft->state === 'written' ? $this->check($draft, $world) : $this->write($draft, $world);
    }

    /** Something broke that nobody thought of: the owner is told, and can write the page himself. */
    public function gaveUp(string $draftId): void
    {
        $draft = ClientPageDraft::query()->withoutGlobalScopes()->find($draftId);
        $draft === null || in_array($draft->state, ['ready', 'failed'], true) ? null : $this->fail($draft, 'error');
    }

    /**
     * Whether the call still has to be read for facts, and when to look again. The owner waits for this very call, so it is read now
     * and not in a minute.
     *
     * @param  World  $world
     * @return int|null|false false: it was read
     */
    private function untilRead(ClientPageDraft $draft, array $world, Transcript $transcript): int|null|false
    {
        $state = static fn (): ?string => $world['door']->heardIn($world['session']->id)['state'];
        $is = $state();
        if ($is !== 'read' && $draft->wanted_at->isBefore(now()->subMinutes(self::PATIENCE_MINUTES)) && $transcript->updated_at?->isBefore(now()->subMinutes(self::PATIENCE_MINUTES))) {
            return $this->fail($draft, 'busy');
        }
        if (in_array($is, [null, 'skipped', 'failed'], true)) {
            if ($is === 'failed' && $draft->reason === 'asked') {
                return $this->fail($draft, 'reading'); // it was asked for once more already
            }
            $world['door']->waits(CallReader::source($world['session'], $transcript), reason: 'asked', again: true);
            $draft->fill(['reason' => 'asked'])->save();
        }
        if ($is !== 'read') {
            $next = $world['door']->nextToRead();
            if ($next !== null && ($next['edited'] || ($next['recording_id'] ?? null) === $world['session']->id)) {
                $this->reading->next($world['file']->id, (int) $world['file']->workspace_id, (int) $world['owner']->id);
            } elseif ($next !== null && $state() === 'waiting' && $this->calls->read($world['door'], $world['file'], $world['owner'], $world['session'], $transcript, null) !== null) {
                // Older calls of this person wait too, and this one is the one somebody looks at. It got no answer: not again at once.
                return self::LATER;
            }

            // The next step begins with what was just learned: the topics have their names only now.
            return $state() === 'read' ? 0 : self::SOON;
        }
        if (CallReader::voices($transcript->segments ?? []) !== [] && $world['door']->mySpeaker($world['session']->id, $transcript->id) === null) {
            // Nobody knows which of the two voices is the owner's. They say it (ReadForFacts::iAm) and ask for the page again.
            $draft->fill(['reason' => 'who'])->save();

            return null;
        }

        return false;
    }

    /** @param  World  $world */
    private function write(ClientPageDraft $draft, array $world): ?int
    {
        $languages = self::languages($draft);
        $points = $this->points($world);
        $save = function (array $written, string $state) use ($draft, $world, $points, $languages): bool {
            $made = PageLines::written($points, $world['call'], $written, $languages);
            $made = $state === 'written' ? $made : PageLines::named($made);

            return $this->save($draft, $world, $state, [...$made, 'not_said' => [], 'now' => $this->whatNow($points, $world), 'changed' => [], 'voice' => $world['voice']]);
        };
        if ($points->points === []) {
            // There is nothing to write. The reading can have missed it all, so a call with a price or a day in it is still looked at once.
            $save([], PageLines::isWorthALook($world['lines']) ? 'written' : 'ready');

            return $draft->refresh()->state === 'written' ? 0 : null;
        }

        return $this->ask($draft, 'page_write', $world, fn (Closure $pay): array => $this->writer->write(PageLines::sent($points->points, $world['call']), $languages, $pay), static fn (array $written): bool => $save($written, 'written'),
            // The thing beside its price needs no model. The owner has that to begin with, and writes the rest.
            static fn (): bool => $save([], 'failed'));
    }

    /** @param  World  $world */
    private function check(ClientPageDraft $draft, array $world): ?int
    {
        $body = $draft->body ?? throw new NotRead('shape');
        $languages = self::languages($draft);

        return $this->ask($draft, 'page_check', $world, fn (Closure $pay): array => $this->second->check(PageLines::shown($body['lines']), $world['lines'], OftenForgotten::asked(), $languages[0], $pay), function (array $verdict) use ($draft, $world, $body, $languages): bool {
            $points = $this->points($world);
            $made = PageLines::named(PageLines::checked($body, $verdict, $world['lines'], $world['call'], $points, $languages));

            return $this->save($draft, $world, 'ready', [...$body, ...$made, 'now' => $this->whatNow($points, $world, $made['lines']), 'not_said' => OftenForgotten::of($verdict['work'], $verdict['talked'])]);
        }, function () use ($draft, $world, $body, $languages): bool {
            // Nobody looked at these words a second time, so only those that code can write stay.
            $made = PageLines::named(PageLines::written($this->points($world), $world['call'], [], $languages));

            return $this->save($draft, $world, 'failed', [...$body, ...$made]);
        });
    }

    /**
     * One paid question, when no other job asks it at this moment.
     *
     * @template T of array
     *
     * @param  World  $world
     * @param  Closure(Closure(array{input_tokens: int, output_tokens: int, model: string}, Closure(int): array<string, mixed>): array<string, mixed>): T  $question
     * @param  Closure(T): bool  $save  false: the call has other words by now
     * @param  Closure(): bool  $without  what stays when nobody answers
     */
    private function ask(ClientPageDraft $draft, string $purpose, array $world, Closure $question, Closure $save, Closure $without): ?int
    {
        // It counts before it is sent: a worker that dies with it may have paid for it.
        $isMine = ClientPageDraft::query()->withoutGlobalScopes()->whereKey($draft->id)->where(['state' => $draft->state, 'tries' => $draft->tries])
            ->where(static fn ($free) => $free->whereNull('busy_at')->orWhere('busy_at', '<=', now()->subMinutes(self::LOST_MINUTES)))->update(['busy_at' => now(), 'tries' => $draft->tries + 1]) === 1;
        if (! $isMine) {
            return self::SOON;
        }
        $draft->refresh();
        if ($draft->tries > self::TRIES) {
            $without();

            return $this->fail($draft, 'lost');
        }
        try {
            $answer = $question($this->paying->of($world['file'], $purpose, $world['session']->id));
        } catch (NotRead $e) {
            $isOver = ! $e->later || ($e->asked && $draft->tries >= self::TRIES) || in_array($e->why, ['key', 'money'], true) || $draft->wanted_at->isBefore(now()->subMinutes(self::PATIENCE_MINUTES));
            if ($isOver) {
                $without();

                return $this->fail($draft, $e->why);
            }
            $draft->fill(['busy_at' => null, 'reason' => 'longer', 'tries' => $draft->tries - ($e->asked ? 0 : 1)])->save();

            return self::SOON * 2 * max(1, $draft->tries);
        } catch (ApiError $e) {
            $without();

            return $this->fail($draft, $e->apiCode() === 'ai_budget_reached' ? 'money' : 'key');
        } catch (Throwable $e) {
            $without();
            $this->fail($draft, 'error');

            throw $e;
        }
        $save($answer);
        $draft->refresh();

        return in_array($draft->state, ['ready', 'failed'], true) ? null : 0;
    }

    /**
     * Saves a step, unless the call got other words, went into the bin or to another person while it was made.
     *
     * @param  World  $world
     * @param  DraftBody  $body
     */
    private function save(ClientPageDraft $draft, array $world, string $state, array $body): bool
    {
        return DB::transaction(function () use ($draft, $world, $state, $body): bool {
            $row = ClientPageDraft::query()->withoutGlobalScopes()->lockForUpdate()->find($draft->id);
            $now = CaptureSession::acrossPeople()->find($draft->capture_session_id);
            if ($row === null || $now?->client_id !== $world['file']->id || $row->languages !== $draft->languages) {
                return false;
            }
            $words = $now->finalTranscript()->first();
            if ($words === null || CallReader::hash($words->segments ?? []) !== $world['hash'] || PageDrafts::voice($now, $world['file'], $world['owner']) !== $world['voice']) {
                $row->fill(['busy_at' => null, 'tries' => 0, 'text_hash' => $world['hash']])->save(); // the next step sees that the words are others

                return false;
            }

            if ($state === 'ready' && $body['lines'] === []) {
                $this->month->giveBack($row->capture_session_id); // Madad found nothing. When its owner writes a line, "Next" counts it.
            }

            return $row->fill(['state' => $state, 'reason' => null, 'tries' => 0, 'busy_at' => null, 'text_hash' => $world['hash'], 'body' => $body])->save();
        });
    }

    /**
     * The call has better words than those the page was made from. Code compares; no model is asked and no line changes. The owner
     * is told which lines are not heard like that any more, and nobody else is.
     *
     * @param  World  $world
     */
    private function compare(ClientPageDraft $draft, array $world): void
    {
        if ($draft->text_hash === $world['hash'] || $draft->body === null) {
            return;
        }
        $draft->fill(['text_hash' => $world['hash'], 'body' => [...$draft->body, 'changed' => LaterWords::changed($draft->body['lines'], $world['lines'])]])->save();
    }

    private function fail(ClientPageDraft $draft, string $why): null
    {
        ClientPageDraft::query()->withoutGlobalScopes()->whereKey($draft->id)->where('state', '!=', 'ready')->update(['state' => 'failed', 'reason' => $why, 'busy_at' => null]);
        $now = $draft->fresh();
        $now?->state === 'failed' && ($now->body['lines'] ?? []) === [] ? $this->month->giveBack($now->capture_session_id) : null;

        return null;
    }

    private function isWatched(ClientPageDraft $draft): bool
    {
        return $draft->wanted_at->isAfter(now()->subMinutes(self::LOOKS_MINUTES));
    }

    /** @return non-empty-list<string> */
    private static function languages(ClientPageDraft $draft): array
    {
        return explode(',', $draft->languages);
    }

    /** @return World */
    private function world(CaptureSession $session, Client $file, User $owner, Transcript $transcript): array
    {
        $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $owner->id);
        $lines = Lines::ofCall($transcript->segments ?? [], $door->mySpeaker($session->id, $transcript->id));
        $zone = $this->settings->timezoneFor($owner);
        // Where the owner lives says which riyals they mean, and where the other one lives as well.
        $country = (new DateTimeZone($zone))->getLocation()['country_code'] ?? null;
        $about = [
            'day' => $session->started_at->copy()->setTimezone($zone)->format('Y-m-d'),
            'countries' => [$country === '??' ? null : $country, Where::of($file)['country'] ?? null],
            'private' => self::private($door->privateRules()),
            'topics' => array_column($door->topics(), 'names', 'id'),
            'people' => self::people($session, $owner),
        ];

        return ['session' => $session, 'file' => $file, 'owner' => $owner, 'door' => $door, 'lines' => $lines, 'about' => $about, 'call' => Points::call($lines, $about), 'hash' => CallReader::hash($transcript->segments ?? []), 'voice' => PageDrafts::voice($session, $file, $owner)];
    }

    /**
     * The two of the page as far as their names are known, so that a line names them in both of its languages. What stands in a window or a
     * calendar can be a meeting or an app. A line calls somebody by their first name as well, so both ways to say it are one person.
     *
     * @return list<array<string, string>> the ways to call each of them
     */
    private static function people(CaptureSession $session, User $owner): array
    {
        $caller = in_array($session->caller_source, ['window_title', 'calendar'], true) || GenericTitles::namesNobody((string) $session->caller_name) ? '' : trim((string) $session->caller_name);

        $names = array_values(array_filter([trim((string) $owner->name), $caller]));

        return array_map(static fn (string $name): array => ['whole' => $name, 'first' => FirstName::of($name) ?? $name], $names);
    }

    /** @param  World  $world */
    private function points(array $world): Points
    {
        $facts = array_map(static fn (array $fact): array => [
            ...array_intersect_key($fact, array_flip(['id', 'topic_id', 'kind', 'value', 'status', 'said_by', 'quote', 'answer', 'verdict'])),
            'line' => $fact['source']['line'], 'start_ms' => $fact['source']['start_ms'], 'replaced' => $fact['replaced_at'] !== null, 'in_doubt' => $fact['in_doubt'],
        ], $world['door']->heardIn($world['session']->id)['facts']);

        return Points::of($facts, $world['lines'], $world['about']);
    }

    /**
     * The numbers of the owner's own rules, in every money of a page that they can be. They only stop a line: no model gets them.
     *
     * @param  list<array<string, mixed>>  $rules
     * @return list<array{0: int, 1: string}>
     */
    private static function private(array $rules): array
    {
        $out = [];
        foreach ($rules as $rule) {
            $value = $rule['value']['value'] ?? null;
            $said = $rule['value']['unit'] ?? null;
            foreach (is_int($value) || is_float($value) ? array_keys(PageWords::table()['money']['en']) : [] as $unit) {
                if (PageMoney::isUnit($unit) && ($said === null || $said === $unit || Lists::all()->sameMoney((string) $said, $unit))) {
                    $out[] = [(int) round($value * 10 ** PageMoney::places($unit)), $unit];
                }
            }
        }

        return $out;
    }

    /**
     * @param  World  $world
     * @param  list<Draft>  $lines  what stands on the draft: the second reader can have found more than the points hold
     * @return array{0: string, 1: string}
     */
    private function whatNow(Points $points, array $world, array $lines = []): array
    {
        $all = [...array_map(static fn (Point $point): array => ['group' => $point->group, 'value' => $point->value, 'options' => $point->options], $points->points), ...$lines];
        $prices = array_values(array_filter(array_map(static fn (array $one): ?array => isset($one['value']['money'], $one['value']['unit']) ? [$one['value']['money'], $one['value']['unit']] : null, $all)));
        usort($prices, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return WhatNow::for([
            'lines' => array_values(array_map(static fn (array $line): array => ['side' => $line['side'], 'lang' => $line['lang'], 'text' => $line['text']], $world['call']['lines'])),
            'price' => $prices[0] ?? null,
            // What only the second reader found has no amount yet, and is a price or a day all the same.
            'date' => array_any($all, static fn (array $one): bool => array_column([$one['value'], ...$one['options']], 'date') !== []) || array_any($lines, static fn (array $line): bool => $line['fact'] === null && $line['group'] === 'price_dates'),
            'task' => in_array('tasks', array_column($all, 'group'), true),
            'country' => $world['about']['countries'][0],
        ]);
    }
}
