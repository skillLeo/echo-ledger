<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Madad\AfterCall;
use App\Services\Madad\Correction;
use App\Services\Madad\ProjectFacts;
use App\Services\SettingsRepository;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the person says about a fact Madad learned (docs/MADAD_API.md, MM-04a): Right, Fix, Not important, which of two
 * values is right, and which of two readings of one statement (`first`, `second` or `neither`; then `fact` can be null). For the page after a call, the page before the next one and the person's own page. The answer brings the
 * fact as it stands now; the same press sent twice does no harm.
 */
final class FactAnswerController extends Controller
{
    /** What a person types in place of a value: one line, not a story. */
    public const LETTERS = 200;

    /** Of what two engines heard differently: which reading is right. */
    private const READINGS = ['first', 'second', 'neither'];

    /** POST /api/madad/facts/{fact}/answer */
    public function fact(Request $request, string $fact): JsonResponse
    {
        $door = $this->door($request, ProjectFacts::ofFact(...), $fact);
        /** @var array{answer: string, text?: string|null} $asked */
        $asked = $request->validate([
            'answer' => ['required', Rule::in(['right', 'fix', 'not_important', ...self::READINGS])],
            'text' => ['required_if:answer,fix', 'nullable', 'string', 'max:'.self::LETTERS, self::oneLine()],
        ]);
        if (in_array($asked['answer'], self::READINGS, true)) {
            $said = $door->isAsked($fact) ? $door->heardRight($fact, $asked['answer']) : null;
            // A reading of older words stands as their own entry, as after "Fix".
            $now = $said === 'stands' ? $door->fact($fact) : null;

            return $said === 'out' ? self::answer(null) : self::stands($request, $door, ($now['verdict'] ?? null) === 'fixed' ? $now['replaced_by'] : ($now['id'] ?? null));
        }
        $now = match ($asked['answer']) {
            'right' => $door->confirm($fact) ? $fact : null,
            'not_important' => $door->notImportant($fact) ? $fact : null,
            default => $this->fix($door, $fact, trim((string) ($asked['text'] ?? '')), self::zone($request)),
        };

        return self::stands($request, $door, $now);
    }

    /** POST /api/madad/topics/{topic}/answer: "Two prices. Which one is right?", with the right one's id, or later. */
    public function topic(Request $request, string $topic): JsonResponse
    {
        $door = $this->door($request, ProjectFacts::ofTopic(...), $topic);
        /** @var array{fact_id?: string|null, later?: bool} $asked */
        $asked = $request->validate(['fact_id' => ['required_without:later', 'nullable', 'string', 'max:26'], 'later' => ['sometimes', 'accepted', 'prohibits:fact_id']]);
        if (! isset($asked['fact_id'])) {
            $door->askedAbout($topic);

            return self::answer(null);
        }
        $picked = $door->fact($asked['fact_id']);
        if ($picked === null || $picked['topic_id'] !== $topic) {
            throw new NotFoundHttpException;
        }

        // One that nobody said yes to cannot be a deal itself: the person's own entry stands for it then.
        return self::stands($request, $door, $door->choose($topic, $picked['id']));
    }

    /** @return string|null the id of what the person typed; null when it is too late */
    private function fix(ProjectFacts $door, string $id, string $text, string $zone): ?string
    {
        $old = $door->fact($id);
        if ($old === null) {
            return null;
        }
        $read = Correction::read($text, $old, $zone);
        $byAnother = $old['kind'] === 'promise' && ! Correction::isOnlyDayOrNumber($text);

        return $door->fix($id, $text, $read['value'], $read['language'], $read['value'] === null ? null : $read['reader'], $byAnother);
    }

    /** @param  Closure(string, int|null, int|null): (ProjectFacts|null)  $open */
    private function door(Request $request, Closure $open, string $id): ProjectFacts
    {
        /** @var Device $device */
        $device = $request->user();

        return $open($id, $device->workspace_id, $device->user_id) ?? throw new NotFoundHttpException;
    }

    /** The fact with [$id] as it stands now. Null: it was answered another way before, or its words are gone. */
    private static function stands(Request $request, ProjectFacts $door, ?string $id): JsonResponse
    {
        $fact = $id === null ? null : $door->fact($id);
        if ($fact === null) {
            throw new ApiError(409, 'fact_changed', 'This was answered or changed somewhere else meanwhile. Look at it again.');
        }

        return self::answer(AfterCall::entry($fact, array_column($door->topics(), null, 'id'), self::zone($request)));
    }

    /** The person's own time zone: a call has its day there. */
    private static function zone(Request $request): string
    {
        /** @var Device $device */
        $device = $request->user();

        return app(SettingsRepository::class)->timezoneFor($device->user);
    }

    /** Control characters are no words a person typed. */
    private static function oneLine(): Closure
    {
        return static function (string $field, mixed $value, Closure $fail): void {
            if (is_string($value) && preg_match('/\p{Cc}/u', $value) !== 0) {
                $fail('validation.regex')->translate();
            }
        };
    }

    /** @param  array<string, mixed>|null  $fact */
    private static function answer(?array $fact): JsonResponse
    {
        return response()->json(['fact' => $fact])->header('Cache-Control', 'no-store, private');
    }
}
