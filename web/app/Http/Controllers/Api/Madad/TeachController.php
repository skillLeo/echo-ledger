<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\Teach;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Teach Madad" (docs/MADAD_API.md, MM-15), for the person who made the file and nobody else: what it was taught from, and
 * pasted text as one more source.
 */
final class TeachController extends Controller
{
    /** GET /api/madad/projects/{project}/sources */
    public function index(Request $request, string $project): JsonResponse
    {
        ['sources' => $sources, 'total' => $total] = $this->teach($request, $project)->sources();

        return self::answer(['data' => $sources, 'meta' => ['total' => $total]]);
    }

    /** POST /api/madad/projects/{project}/sources/text: 201 with the new source, 200 with the one the same text made a moment ago. */
    public function text(Request $request, string $project): JsonResponse
    {
        $teach = $this->teach($request, $project);
        /** @var array{text: string, name?: string|null} $typed */
        $typed = $request->validate([
            'text' => ['required', 'string', 'max:'.config('madad.MM-15.letters'), self::hasWords()],
            'name' => ['nullable', 'string', 'max:200', self::oneLine()],
        ]);
        ['source' => $source, 'new' => $new] = $teach->addText($typed['text'], $typed['name'] ?? null);

        return self::answer(['data' => $source], $new ? 201 : 200);
    }

    private function teach(Request $request, string $project): Teach
    {
        /** @var Device $device */
        $device = $request->user();

        return Teach::of(Client::query()->whereKey($project)->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->first()
            ?? throw new NotFoundHttpException);
    }

    private static function hasWords(): Closure
    {
        return static function (string $field, mixed $value, Closure $fail): void {
            if (is_string($value) && Teach::clean($value) === '') {
                $fail('validation.required')->translate();
            }
        };
    }

    private static function oneLine(): Closure
    {
        return static function (string $field, mixed $value, Closure $fail): void {
            if (is_string($value) && preg_match('/\p{Cc}/u', $value) !== 0) {
                $fail('validation.regex')->translate();
            }
        };
    }

    /** @param  array<string, mixed>  $body */
    private static function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store, private');
    }
}
