<?php

declare(strict_types=1);

namespace App\Http\Controllers\Madad;

use App\Exceptions\ApiError;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SecurityHeaders;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\MadadCall;
use App\Models\User;
use App\Services\Assist\RelayToken;
use App\Services\Madad\CallTicket;
use App\Services\Madad\FollowedCall;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The page that follows a running call in the browser (docs/MADAD_API.md, MC-13), for the person whose call it is and for
 * nobody else. It only reads: the page itself holds no word of the call and no ticket, and the ticket it asks for opens
 * this one call for reading, for 15 minutes. The ticket goes to the relay in a header, never in an address.
 */
final class FollowCallController extends Controller
{
    /** Where the relay gives a running call to a page that reads it. */
    public const READ_PATH = '/v1/call/view';

    /**
     * The page's script and look, built from the computer app's sources (desktop/scripts/callPage.mjs) and copied into this
     * folder of the public one at a deploy. Its manifest carries the hash of each file, and the browser checks it too.
     */
    public const BUILT = 'call-page';

    public const SCRIPT = 'src/madad/web/site.tsx';

    private const PRIVATE = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow'];

    public function __construct(private readonly Workspaces $workspaces, private readonly SettingsRepository $settings) {}

    public function page(Request $request, string $session): Response|RedirectResponse
    {
        [$user, $workspaceId] = $this->asking($request);
        $call = CaptureSession::query()->where(['user_id' => $user->id, 'workspace_id' => $workspaceId])->find($session) ?? throw new NotFoundHttpException;
        $recording = CaptureSessionResource::getUrl('view', ['record' => $call], panel: 'app');
        if (! FollowedCall::goesOn($call)) {
            return redirect()->to($recording)->withHeaders(self::PRIVATE);
        }

        return response()->view('madad.follow-call', [
            'script' => self::built() ? self::SCRIPT : null,
            'built' => self::BUILT,
            'page' => [
                'call' => $call->id,
                'ticket' => route('madad.calls.follow.ticket', ['session' => $call->id], false),
                'lang' => app()->getLocale(),
                'file' => $this->file($call),
                'links' => ['home' => url('/app/sessions'), 'recording' => $recording],
            ],
        ])->withHeaders(self::PRIVATE + ['Content-Security-Policy' => $this->policy()]);
    }

    /** The page looks at the status alone; the code is there for whoever reads the answer (docs/API.md "Error codes"). */
    public function ticket(Request $request, CallTicket $tickets, string $session): JsonResponse
    {
        [$user, $workspaceId] = $this->asking($request);
        $limit = 'madad-view-ticket:'.$user->id;
        try {
            if (! RateLimiter::attempt($limit, (int) config('madad.MC-13.tickets_per_minute'), static fn (): bool => true)) {
                throw new ApiError(429, 'rate_limited', 'Too many requests. Try again in a minute.', headers: ['Retry-After' => (string) max(1, RateLimiter::availableIn($limit))]);
            }
            $ticket = $tickets->view($user, $workspaceId, $session);
            if (! FollowedCall::goesOn(CaptureSession::query()->findOrFail($session))) {
                throw new ApiError(409, 'session_not_recording', 'This call is over.');
            }
        } catch (ApiError $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->apiCode()], $e->getStatusCode(), $e->getHeaders() + self::PRIVATE);
        }

        return response()->json(['url' => $this->relay().self::READ_PATH] + $ticket)->withHeaders(self::PRIVATE);
    }

    /** @return array{User, int} who asks, and the workspace they are in now */
    private function asking(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();

        return [$user, $this->workspaces->current($user)->id ?? throw new NotFoundHttpException];
    }

    /**
     * Whose file the call reads: the project chosen for the call, or else the recording's own.
     *
     * @return array{name: string}|null
     */
    private function file(CaptureSession $call): ?array
    {
        $chosen = MadadCall::query()->find($call->id)->client_id ?? $call->client_id;
        $file = $chosen === null ? null : Client::query()->where(['user_id' => $call->user_id, 'workspace_id' => $call->workspace_id])->find($chosen);

        return $file instanceof Client ? ['name' => $file->name] : null;
    }

    /** The website's strict policy, and this page alone may also reach the relay. */
    private function policy(): string
    {
        $relay = $this->relay();

        return str_replace("connect-src 'self'; ", "connect-src 'self'".($relay === null ? '' : ' '.$relay).'; ', SecurityHeaders::publicCsp());
    }

    /** The relay's address for a page, `https://<host>`; null while none is set. */
    private function relay(): ?string
    {
        $url = RelayToken::url($this->settings->get('relay.url'));

        return $url === null ? null : 'https://'.parse_url($url, PHP_URL_HOST);
    }

    /** Whether the page's script was copied into this website. */
    private static function built(): bool
    {
        return rescue(static fn (): bool => Vite::asset(self::SCRIPT, self::BUILT) !== '', false, false);
    }
}
