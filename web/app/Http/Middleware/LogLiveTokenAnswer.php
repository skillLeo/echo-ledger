<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\SttUseCase;
use App\Services\Assist\PracticeSpeech;
use App\Services\Usage\LiveTokenAnswers;
use App\Services\Usage\SttGrants;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Since 2.0.0-ca: notes each answer to a live session's key, given or why not (App\Services\Usage\LiveTokenAnswers),
 * outside the route's other checks so their refusals count too. `translate` for Live Translate; otherwise the kind
 * comes from the request's use case. A failure here is reported, never answered.
 */
final class LogLiveTokenAnswer
{
    public function __construct(private readonly LiveTokenAnswers $answers) {}

    public function handle(Request $request, Closure $next, ?string $kind = null): Response
    {
        $response = $next($request);
        try {
            $this->answers->record($request, $response, $kind ?? match ($request->input('use_case')) {
                SttUseCase::LiveCaptions->value => SttGrants::KIND_CAPTIONS,
                SttUseCase::Dictation->value => SttGrants::KIND_DICTATION,
                PracticeSpeech::USE_CASE => SttGrants::KIND_PRACTICE,
                default => 'unknown',
            });
        } catch (Throwable $e) {
            report($e);
        }

        return $response;
    }
}
