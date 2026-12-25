<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\Rules;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Your rules" of a file (docs/MADAD_API.md, MM-15a), for the person who made the file and nobody else. A rule is made from
 * the words they typed: there is no field for where it came from, so no call, file, page or AI can make one.
 */
final class RulesController extends Controller
{
    /** GET /api/madad/projects/{project}/rules */
    public function index(Request $request, string $project): JsonResponse
    {
        return self::answer($this->rules($request, $project)->all());
    }

    /** POST /api/madad/projects/{project}/rules/read-back: what the words mean; nothing is saved. */
    public function readBack(Request $request, string $project): JsonResponse
    {
        return self::answer($this->rules($request, $project)->readBack($this->typed($request, saves: false)));
    }

    /** POST /api/madad/projects/{project}/rules */
    public function store(Request $request, string $project): JsonResponse
    {
        return self::answer($this->rules($request, $project)->add($this->typed($request)), 201);
    }

    /** PUT /api/madad/projects/{project}/rules/{rule}: the whole rule again, in the same place of the list. */
    public function update(Request $request, string $project, string $rule): JsonResponse
    {
        $rules = $this->rules($request, $project);
        $typed = $this->typed($request);
        // What the screen showed when the person typed: without it a change made on another screen meanwhile would be lost unseen.
        $seen = $request->validate(['updated_at' => ['required', 'date']])['updated_at'];

        return self::answer($rules->change($rule, $typed, Carbon::parse((string) $seen)));
    }

    /** DELETE /api/madad/projects/{project}/rules/{rule} */
    public function destroy(Request $request, string $project, string $rule): JsonResponse
    {
        $this->rules($request, $project)->remove($rule);

        return self::answer(null, 204);
    }

    private function rules(Request $request, string $project): Rules
    {
        /** @var Device $device */
        $device = $request->user();

        return Rules::of(Client::query()->whereKey($project)->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->first()
            ?? throw new NotFoundHttpException);
    }

    /** @return array{text: string, op?: string|null, kind?: string|null, topic_id?: string|null, language?: string|null} */
    private function typed(Request $request, bool $saves = true): array
    {
        /** @var array{text: string, op?: string|null, kind?: string|null, topic_id?: string|null, language?: string|null} $typed */
        $typed = $request->validate([
            'text' => ['required', 'string', 'max:'.config('madad.MM-15a.letters'), self::plain()],
            'op' => [$saves ? 'required' : 'nullable', Rule::in(Rules::OPS)],
            'kind' => [$saves ? 'required_without:topic_id' : 'nullable', 'nullable', Rule::in(Rules::KINDS)],
            'topic_id' => ['nullable', 'string', 'max:26'],
            'language' => ['nullable', Rule::in(Rules::LANGUAGES)],
        ]);

        return $typed;
    }

    /** One line of words: control characters are no words a person typed. */
    private static function plain(): Closure
    {
        return static function (string $field, mixed $value, Closure $fail): void {
            if (is_string($value) && preg_match('/\p{Cc}/u', $value) !== 0) {
                $fail('validation.regex')->translate();
            }
        };
    }

    private static function answer(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($status === 204 ? null : ['data' => $data], $status)->header('Cache-Control', 'no-store, private');
    }
}
