<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\Recording;
use App\Models\Transcript;
use App\Services\Workspaces\PlanLimits;
use App\Support\AppVersionHeader;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Renders every error of an `api/*` request as {"message", "code", ...} (docs/API.md "Error codes").
 * Messages are fixed texts: they never carry model class names, ids or internal paths.
 */
final class ApiExceptionRenderer
{
    /** Seconds a client waits when a 429 arrives without its own Retry-After value. */
    private const DEFAULT_RETRY_AFTER = 60;

    /** @var array<class-string, array{0: string, 1: string}> */
    private const NOT_FOUND = [
        CaptureSession::class => ['session_not_found', 'Session not found.'],
        Recording::class => ['recording_not_found', 'Recording not found.'],
        Transcript::class => ['transcript_not_found', 'Transcript not found.'],
        Client::class => ['client_not_found', 'Project not found.'],
    ];

    /** The first app version that knows `403 limit_reached` (since v1.6, docs/API.md "Entitlements"). */
    public const LIMIT_REACHED_SINCE = '1.6.0';

    /**
     * The first app version that knows `507 storage_full`, the desktop's and the phone's alike (STO-B; the apps learn it
     * in STO-C, after the 2.0.x releases and 2.1.0). A device below it gets the 403 its version knows instead, with the
     * same message and fields: shipped apps treat a 5xx as a server problem and try again forever, a 403 limit as
     * permanent for that upload.
     */
    public const STORAGE_FULL_SINCE = '2.2.0';

    private ?Request $request = null;

    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }
        $this->request = $request;

        return $this->render($e);
    }

    /**
     * Whether the app asking knows `limit_reached`: a device of version 1.6 or later, or (signing in) the version it
     * sends. Apps older than v1.6 keep the codes they know.
     */
    public static function knowsLimitReached(?Request $request): bool
    {
        return self::appAtLeast($request, self::LIMIT_REACHED_SINCE);
    }

    /**
     * Whether the caller understands `507 storage_full`: a browser (the console, a request link's page: no device and no
     * app version) or an app of STORAGE_FULL_SINCE or later. A device of an older or unknown version does not. Since
     * 2.0.0-am a device's valid `X-App-Version` header counts over its stored version, so the first call after an
     * update in place already gets the new code.
     */
    public static function knowsStorageFull(?Request $request): bool
    {
        if ($request === null) {
            return true;
        }
        if (! $request->user() instanceof Device && ! is_string($request->input('app_version'))) {
            return true;
        }

        return self::appAtLeast($request, self::STORAGE_FULL_SINCE);
    }

    /**
     * Whether the asking device (its X-App-Version header, else its stored version) or, signing in, the version it
     * sends is [$since] or later; unknown versions are not.
     */
    private static function appAtLeast(?Request $request, string $since): bool
    {
        if ($request === null) {
            return false;
        }
        $device = $request->user();
        $version = $device instanceof Device ? (AppVersionHeader::of($request) ?? $device->app_version) : $request->input('app_version');
        if (! is_string($version) || preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?/', $version, $m) !== 1) {
            return false;
        }

        return version_compare("{$m[1]}.{$m[2]}.".($m[3] ?? '0'), $since, '>=');
    }

    /**
     * Called after Laravel's prepareException(): model lookups arrive as NotFoundHttpException and authorization
     * failures (incl. Sanctum's missing ability) as AccessDeniedHttpException, each carrying the original as previous.
     */
    public function render(Throwable $e): ?JsonResponse
    {
        if ($e instanceof HttpResponseException) {
            return null; // a ready response chosen by the code that threw it
        }
        if ($e instanceof ApiError) {
            $code = $e->apiCode();
            $status = $e->getStatusCode();
            // Since STO-B: a full account is 507 storage_full, but an app that does not know it yet gets the 403 its
            // version knows (limit_reached since v1.6, storage_limit_reached before), with the same words and fields.
            if ($code === 'storage_full' && ! self::knowsStorageFull($this->request)) {
                [$status, $code] = [403, 'storage_limit_reached'];
            }
            if (in_array($code, PlanLimits::LEGACY_CODES, true) && isset($e->extra()['limit']) && self::knowsLimitReached($this->request)) {
                $code = 'limit_reached';
            }

            return $this->json($status, $code, $e->getMessage(), $e->extra(), $e->getHeaders());
        }
        if ($e instanceof ValidationException) {
            if ($e->response !== null) {
                return null;
            }

            return $this->json($e->status, 'validation_failed', $e->getMessage(), ['errors' => $e->errors()]);
        }
        if ($e instanceof AuthenticationException) {
            return $this->json(401, 'unauthenticated', 'Unauthenticated.');
        }
        if ($e->getPrevious() instanceof MissingAbilityException) {
            return $this->json(403, 'missing_ability', 'Invalid ability provided.');
        }
        if ($e instanceof NotFoundHttpException) {
            $previous = $e->getPrevious();
            [$code, $message] = $previous instanceof ModelNotFoundException
                ? (self::NOT_FOUND[$previous->getModel()] ?? ['not_found', 'Not found.'])
                : ['not_found', 'Not found.'];

            return $this->json(404, $code, $message);
        }
        if ($e instanceof MethodNotAllowedHttpException) {
            return $this->json(405, 'method_not_allowed', 'Method not allowed.', [], $e->getHeaders());
        }
        if ($e instanceof ThrottleRequestsException) {
            return $this->json(429, 'rate_limited', 'Too Many Attempts.', [], $e->getHeaders());
        }
        if ($e instanceof ConflictHttpException) {
            return $this->json(409, 'upload_complete', $this->messageOf($e, 409), [], $e->getHeaders());
        }
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();

            return $this->json($status, self::codeForStatus($status), $this->messageOf($e, $status), [], $e->getHeaders());
        }
        if (config('app.debug')) {
            return null; // Laravel's own answer with the trace, for local debugging only
        }

        return $this->json(500, 'server_error', 'Server Error');
    }

    /** Generic code for an HTTP status that has no dedicated business code. */
    public static function codeForStatus(int $status): string
    {
        return match ($status) {
            400 => 'bad_request',
            401 => 'unauthenticated',
            403 => 'forbidden',
            404 => 'not_found',
            405 => 'method_not_allowed',
            408 => 'request_timeout',
            409 => 'conflict',
            413 => 'too_large',
            416 => 'range_not_satisfiable',
            422 => 'validation_failed',
            429 => 'rate_limited',
            503 => 'service_unavailable',
            default => $status >= 500 ? 'server_error' : 'http_error',
        };
    }

    private function messageOf(Throwable $e, int $status): string
    {
        $message = trim($e->getMessage());

        return $message !== '' ? $message : (Response::$statusTexts[$status] ?? 'Error');
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, mixed>  $headers
     */
    private function json(int $status, string $code, string $message, array $extra = [], array $headers = []): JsonResponse
    {
        if ($status === 429 && ! array_key_exists('Retry-After', $headers)) {
            $headers['Retry-After'] = self::DEFAULT_RETRY_AFTER;
        }

        return new JsonResponse(['message' => $message, 'code' => $code, ...$extra], $status, $headers);
    }
}
