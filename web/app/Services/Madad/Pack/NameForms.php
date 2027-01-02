<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Jobs\MakeNameFormsJob;
use App\Models\Client;
use App\Models\UsageLedgerEntry;
use App\Services\Entitlements\Entitlements;
use App\Services\Madad\AiSteps;
use App\Services\Madad\FirstEar;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Spending;
use App\Services\Usage\AiResting;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\PaidCall;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * The names of a project in the other two alphabets: an engine that hears Arabic writes "خالد" when it was told "خالد",
 * and is little helped by "Khalid". A small model is asked once for each new name, before a call and never in one. What it
 * writes is kept only when code finds the same name in it (SameName); without a form the name goes out as it was typed.
 *
 * They are kept as topics of the kind person whose id begins with `name-` (ProjectFacts::nameForms). None of them is a name
 * of the project by itself: it only says how one that is there is written, so nobody who was deleted comes back through it.
 */
final readonly class NameForms
{
    /** Its name in the usage of the person. */
    public const USE_CASE = 'name_forms';

    private const TOPIC = 'name-';

    /** How many names one question holds. The rest comes with the next one, right behind it. */
    private const AT_ONCE = 40;

    /** So often in a day a question about the same names may get no answer: each of them may have been paid. */
    private const LOST_A_DAY = 3;

    public function __construct(private NameWriter $writer, private AiSteps $steps, private BudgetGuard $budget, private Spending $spending) {}

    /** The id of the topic that keeps the forms of [$name]: the same for every way to write its letters. */
    public static function idOf(string $name): string
    {
        return self::TOPIC.substr(hash('sha256', Text::fold(Str::squish($name), KeyFacts::guessLang($name))), 0, 24);
    }

    public static function isOne(string $topicId): bool
    {
        return preg_match('/^'.self::TOPIC.'[0-9a-f]{24}$/', $topicId) === 1;
    }

    /**
     * What is to do for [$file]: the names nobody was asked about yet, the likeliest first, and the forms of names that are gone.
     * Names that got no answer too often today are not among them, until tomorrow or until there is another name.
     *
     * @return array{new: array<string, array{string, string}>, gone: list<string>} by their id: the language of its letters, and the name as it was typed
     */
    public static function todo(Client $file): array
    {
        $asked = self::door($file)->nameForms();
        $may = self::may($file);
        $new = $there = [];
        foreach (LikelyNames::all($file) as $name) {
            $id = self::idOf(PackNames::typed($name));
            // Two contacts that turned out to be one name keep what was found for each: nobody is asked twice.
            $there += array_fill_keys(array_map(self::idOf(...), array_values(PackNames::words($name))), true);
            if ($may && ! isset($asked[$id]) && count(PackNames::words($name)) < 3) {
                $new[$id] = [(string) array_key_first(PackNames::words($name)), PackNames::typed($name)];
            }
        }

        $isLost = $new !== [] && RateLimiter::tooManyAttempts(self::lost($file, $new), self::LOST_A_DAY);

        return ['new' => $isLost ? [] : $new, 'gone' => array_keys(array_diff_key($asked, $there))];
    }

    /** Has that done behind the page, at most once in ten minutes: a company that is down is not asked again and again. */
    public static function wanted(Client $file): void
    {
        if (self::todo($file) !== ['new' => [], 'gone' => []] && Cache::add(self::waits($file), true, now()->addMinutes(10))) {
            MakeNameFormsJob::dispatch($file->id);
        }
    }

    /** Every night: the forms of names that were deleted go, also in a project nobody opens any more. Asks nobody. */
    public static function forgetGone(): void
    {
        foreach (ProjectFacts::withNameForms() as $id) {
            $file = Client::query()->withoutGlobalScopes()->find($id);
            if ($file !== null) {
                // One project that cannot be read keeps no other one waiting.
                rescue(static fn () => self::door($file)->dropNameForms(self::todo($file)['gone']));
            }
        }
    }

    /** Asks for the names of [$file] that are new and keeps what is right. Returns how many it now knows more about. */
    public function make(Client $file): int
    {
        ['new' => $new, 'gone' => $gone] = self::todo($file);
        self::door($file)->dropNameForms($gone);
        $lost = self::lost($file, $new);
        $new = array_slice($new, 0, self::AT_ONCE);
        $names = array_column($new, 1);
        // What is asked before a call, and the small model itself, both in Admin.
        $may = $names === [] || $this->budget->aiStopped() || $this->spending->isUsedUp($file) ? null : $this->steps->ask('before_call', 0, 0.0, NameWriter::mostCents($names));
        if ($may === null || $this->steps->openModels([NameWriter::MODEL]) === []) {
            return 0;
        }
        try {
            $answer = PaidCall::forProject($file, null, fn (): array => $this->writer->write($names, (int) $may['timeout_ms']));
        } catch (AiResting) {
            return 0; // Nobody was asked: the page wants them again later (wanted()).
        } catch (Throwable $e) {
            PaidCall::lostOnTheWay($e) && RateLimiter::hit($lost, 86_400);

            throw $e;
        }
        $this->bill($file, $answer['input_tokens'], $answer['output_tokens']);
        if ($answer['names'] === []) {
            // It refused, or its answer cannot be read: nobody was told anything about these names. Asked again tomorrow.
            Cache::put(self::waits($file), true, now()->addDay());

            return 0;
        }
        foreach (array_keys($new) as $n => $id) {
            [$language, $typed] = $new[$id];
            // Without any form too: a name is asked about once.
            self::door($file)->saveTopic($id, 'person', [$language => $typed, ...self::right($language, $typed, $answer['names'][$n] ?? [])], 'ai');
        }

        return count($names);
    }

    /**
     * Counts the questions about [$new] that got no answer. Other names are another count.
     *
     * @param  array<string, array{string, string}>  $new
     */
    private static function lost(Client $file, array $new): string
    {
        $ids = array_keys($new);
        sort($ids);

        return "madad-names-lost:{$file->id}:".hash('xxh128', implode(',', $ids));
    }

    /** While this is there, nobody is asked about the names of [$file]. */
    private static function waits(Client $file): string
    {
        return "madad-names:{$file->id}";
    }

    /**
     * Those of [$written] that are the name [$typed].
     *
     * @param  array<string, string>  $written  by language
     * @return array<string, string>
     */
    public static function right(string $language, string $typed, array $written): array
    {
        $written = array_filter(array_map(Str::squish(...), array_diff_key($written, [$language => 0])), static fn (string $form): bool => $form !== '' && PackNames::isSafe($form));
        if ($language !== 'en') {
            // Arabic and Urdu letters are compared through the Latin ones, and with each other for the names that are kept apart.
            $latin = isset($written['en']) && SameName::is($written['en'], $typed) ? $written['en'] : null;
            $same = static fn (string $form): bool => Text::fold($form, 'ar') === Text::fold($typed, 'ar')
                || ($latin !== null && SameName::is($latin, $form) && ! SameName::keptApart($typed, $form));

            return array_filter(['en' => $latin, ...array_filter(array_diff_key($written, ['en' => 0]), $same)], static fn (?string $form): bool => $form !== null);
        }

        return array_filter($written, static fn (string $form): bool => SameName::is($typed, $form));
    }

    /** The person's own switch for this project, and calls with captions in their plan: only those have ears to tell names to. */
    private static function may(Client $file): bool
    {
        return $file->ai_notes && app(Entitlements::class)->allows((int) $file->workspace_id, (int) $file->user_id, FirstEar::FEATURE);
    }

    private static function door(Client $file): ProjectFacts
    {
        return ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
    }

    private function bill(Client $file, int $in, int $out): void
    {
        [$perIn, $perOut] = NameWriter::PRICES;
        UsageLedgerEntry::query()->withoutGlobalScopes()->create([
            'user_id' => $file->user_id, 'workspace_id' => $file->workspace_id, 'client_id' => $file->id, 'report_id' => 'names/'.$file->id.'/'.Str::ulid(),
            'source' => UsageLedgerEntry::SOURCE_SERVER, 'use_case' => self::USE_CASE, 'provider' => 'claude', 'model' => NameWriter::MODEL, 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0,
            'input_tokens' => $in, 'output_tokens' => $out, 'unit_price_usd' => 0, 'cost_usd' => round(($in * $perIn + $out * $perOut) / 1_000_000, 6), 'billable' => true, 'occurred_at' => now(),
        ]);
    }
}
