<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\ClientAgreementAnswer;
use App\Models\ClientAgreementLink;
use App\Models\Device;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\ProjectFacts;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The app's addresses for the client's page of an agreement (docs/MADAD_API.md, MM-13b), for the person who made the
 * agreement and nobody else. `{agreement}` is the id of any of its versions. Nothing is sent from here: the app gets the
 * address once and opens WhatsApp or the share sheet, and a person presses send.
 *
 * @phpstan-import-type AgreementRow from ProjectFacts
 *
 * @phpstan-type Agreement array{door: ProjectFacts, version: AgreementRow, first: string, sent: AgreementRow|null, keys: array{agreement_id: string, workspace_id: int, user_id: int}}
 */
final class AgreementLinkController extends Controller
{
    /** How long the same `client_ref` gets the same address: an app that lost the answer asks again within seconds. */
    public const SAME_REQUEST_MINUTES = 15;

    /** The newest answers an app gets. The first yes to the version that was sent last is always told besides. */
    public const ANSWERS = 50;

    public function __construct(private readonly AgreementLinks $links) {}

    /** GET /api/madad/agreements/{agreement}/links: whether a link is open, and what came back. Never an address. */
    public function show(Request $request, string $agreement): JsonResponse
    {
        ['sent' => $sent, 'keys' => $keys] = $this->agreement($request, $agreement);
        $links = ClientAgreementLink::acrossPeople()->where($keys)->orderByDesc('created_at')->orderByDesc('id')->get();
        // The page shows nothing of an agreement that was taken back, whatever its links say.
        $open = $sent === null || $sent['withdrawn_at'] !== null ? $links->take(0) : $links->filter->isOpen();
        $answers = ClientAgreementAnswer::query()->whereIn('link_id', $links->modelKeys())
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::ANSWERS)->get();

        return self::answer([
            'state' => match (true) {
                $links->isEmpty() => null,
                $open->isNotEmpty() => 'open',
                $links->first()->withdrawn_at !== null || ($sent['withdrawn_at'] ?? null) !== null => 'taken_back',
                default => 'ended',
            },
            'open' => $open->count(),
            'ends_at' => $open->max('ends_at')?->toAtomString(),
            'sent' => $links->isEmpty() || $sent === null ? null : ['version' => $sent['version'], 'at' => $links->max('last_sent_at')?->toAtomString()],
            'first_yes' => ($sent['client_answer'] ?? null) !== 'yes' ? null : ['version' => $sent['version'], 'at' => $sent['client_answered_at']?->toAtomString()],
            'answers' => $answers->map(fn (ClientAgreementAnswer $given): array => [
                'version' => $given->version,
                'answer' => $given->answer,
                'line' => $given->line,
                'words' => $given->words,
                'at' => $given->created_at->toAtomString(),
            ])->values()->all(),
        ]);
    }

    /**
     * POST /api/madad/agreements/{agreement}/links: this version is sent from now on, and here is a new address for it. The
     * address is told once; only the same press asked again gets it again.
     */
    public function store(Request $request, string $agreement): JsonResponse
    {
        /** @var array{client_ref: string} $asked */
        $asked = $request->validate(['client_ref' => ['required', 'string', 'max:64', 'regex:/\A[A-Za-z0-9_-]+\z/']]);
        ['door' => $door, 'version' => $version, 'first' => $first, 'sent' => $sent, 'keys' => $keys] = $this->agreement($request, $agreement);
        // The page always shows the newest version that was sent: an older one would go out under words nobody chose.
        if (self::isNewer($sent, $version)) {
            throw self::newerVersion();
        }

        $press = 'madad-agreement-link:'.hash('sha256', json_encode([...$keys, $version['id'], $asked['client_ref']], JSON_THROW_ON_ERROR));
        try {
            return Cache::lock($press.':lock', 20)->block(5, function () use ($request, $door, $version, $first, $keys, $press): JsonResponse {
                $before = Cache::get($press);
                if (is_string($before)) {
                    return $this->sameAgain($before);
                }
                ['link' => $link, 'url' => $url] = self::oneAtATime($first)->block(5, fn (): array => DB::transaction(function () use ($request, $door, $version, $first, $keys): array {
                    if (! $door->markSent($version['id'])) {
                        // Asked again, because the answer above can be old by now.
                        throw self::isNewer($this->agreement($request, $version['id'])['sent'], $version) ? self::newerVersion()
                            : new ApiError(409, 'agreement_taken_back', 'This agreement was taken back, so it cannot be sent.');
                    }

                    return $this->links->make($first, $door->projectId, $keys['workspace_id'], $keys['user_id']);
                }, 3));
                Cache::put($press, Crypt::encryptString(json_encode(['link' => $link->id, 'url' => $url], JSON_THROW_ON_ERROR)), now()->addMinutes(self::SAME_REQUEST_MINUTES));

                return self::made($link, $url);
            });
        } catch (LockTimeoutException) {
            throw new ApiError(409, 'busy', 'This link is being made. Try again in a moment.');
        }
    }

    /** DELETE /api/madad/agreements/{agreement}/links: no link to any version opens from the next request on. */
    public function destroy(Request $request, string $agreement): JsonResponse
    {
        ['first' => $first, 'keys' => $keys] = $this->agreement($request, $agreement);
        $takeBack = fn () => $this->links->takeBack($first, $keys['workspace_id'], $keys['user_id']);
        try {
            // A link that is being made right now is taken back too, so it waits for that one.
            self::oneAtATime($first)->block(5, $takeBack);
        } catch (LockTimeoutException) {
            $takeBack();
        }

        return self::answer(null, 204);
    }

    /** Making a link to an agreement and taking its links back wait for each other. */
    private static function oneAtATime(string $first): Lock
    {
        return Cache::lock('madad-agreement-links:'.$first, 20);
    }

    /**
     * @param  AgreementRow|null  $sent
     * @param  AgreementRow  $version
     */
    private static function isNewer(?array $sent, array $version): bool
    {
        return $sent !== null && $sent['version'] > $version['version'];
    }

    private static function newerVersion(): ApiError
    {
        return new ApiError(409, 'newer_version', 'A newer version of this agreement was sent. Send that one.');
    }

    /** What the first answer to this press said, while its link opens. One that was taken back since does not come back. */
    private function sameAgain(string $sealed): JsonResponse
    {
        /** @var array{link: string, url: string} $before */
        $before = json_decode(Crypt::decryptString($sealed), true, flags: JSON_THROW_ON_ERROR);
        $link = ClientAgreementLink::acrossPeople()->whereKey($before['link'])->first();
        if ($link?->isOpen() !== true) {
            throw new ApiError(409, 'link_taken_back', 'This link was taken back. Send the agreement again for a new one.');
        }

        return self::made($link, $before['url']);
    }

    /**
     * The agreement of [$id], when it is the asking person's own in the workspace they ask from.
     *
     * @return Agreement `version`: the one of [$id]; `first`: version 1's id, which the links lead to; `sent`: the newest that was sent
     */
    private function agreement(Request $request, string $id): array
    {
        /** @var Device $device */
        $device = $request->user();
        $door = ProjectFacts::ofAgreement($id, $device->workspace_id, $device->user_id) ?? throw new NotFoundHttpException;
        $all = collect($door->agreements());
        $version = $all->firstWhere('id', $id) ?? throw new NotFoundHttpException;
        $first = $version['root_id'] ?? $version['id'];
        $sent = $all->filter(fn (array $row): bool => ($row['root_id'] ?? $row['id']) === $first && $row['sent_at'] !== null)->sortByDesc('version')->first();

        return ['door' => $door, 'version' => $version, 'first' => $first, 'sent' => $sent,
            'keys' => ['agreement_id' => $first, 'workspace_id' => (int) $device->workspace_id, 'user_id' => $device->user_id]];
    }

    private static function made(ClientAgreementLink $link, string $url): JsonResponse
    {
        return self::answer(['url' => $url, 'ends_at' => $link->ends_at->toAtomString()], 201);
    }

    private static function answer(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($status === 204 ? null : ['data' => $data], $status)->header('Cache-Control', 'no-store, private');
    }
}
