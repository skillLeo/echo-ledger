<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\MadadCall;
use App\Services\Madad\ProjectFacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /api/madad/calls/{session}/agreement` (docs/MADAD_API.md, MM-12b): which saved agreement is the one of this call, for
 * the person whose call it is. The app has the deal from the relay and needs the id for its link. No word of the agreement,
 * no name and no number of it is in the answer.
 *
 * @phpstan-import-type AgreementRow from ProjectFacts
 */
final class AgreementOfCallController extends Controller
{
    public function __invoke(Request $request, string $session): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $mine = ['workspace_id' => (int) $device->workspace_id, 'user_id' => $device->user_id];
        // A recording in the Trash is not found, and neither is what was agreed in it.
        $recording = CaptureSession::query()->where($mine)->find($session) ?? throw new NotFoundHttpException;
        $chosen = MadadCall::query()->where($mine)->find($recording->id)?->client_id;

        // Where the call is filed. While it goes on, and until it is filed, also where the relay saves it: in the file that was
        // chosen for it. What was taken back there and not here is of a call that moved away, so it is no longer this call's.
        $made = $recording->client_id === null ? [] : self::of($recording->id, $recording->client_id, $mine);
        if ($chosen !== null && $chosen !== $recording->client_id) {
            $made = [...$made, ...array_filter(self::of($recording->id, $chosen, $mine), static fn (array $agreement): bool => $agreement['withdrawn_at'] === null)];
        }
        // One yes can make the next version of two agreements. When one of them is taken back later, the other still stands.
        $order = static fn (array $agreement): array => [$agreement['lines']['at'] ?? '', $agreement['withdrawn_at'] === null, $agreement['version']];
        usort($made, static fn (array $one, array $other): int => $order($other) <=> $order($one));
        $newest = $made[0] ?? throw new NotFoundHttpException;

        return response()->json(['data' => [
            'agreement' => $newest['id'],
            'version' => $newest['version'],
            'langs' => array_keys($newest['shown']),
            // The moment of the yes and nothing about what: the app must not send a version before the one its person just saw.
            // A point that went, or a price that counts again, is a later message about the same yes.
            'agreed_at' => $newest['lines']['yes_at'] ?? $newest['lines']['at'] ?? null,
            'taken_back' => $newest['withdrawn_at'] !== null,
        ]])->header('Cache-Control', 'no-store, private');
    }

    /**
     * What the call agreed in one file. Which call an agreement is of stands in its lines: it names no recording that is
     * filed elsewhere, and a later call may have made the version after it.
     *
     * @param  array{workspace_id: int, user_id: int}  $mine
     * @return list<AgreementRow>
     */
    private static function of(string $call, string $file, array $mine): array
    {
        if (! Client::query()->where($mine)->whereKey($file)->exists()) {
            return [];
        }

        return array_values(array_filter(ProjectFacts::of($file, $mine['workspace_id'], $mine['user_id'])->agreements(),
            static fn (array $agreement): bool => ($agreement['lines']['call'] ?? null) === $call));
    }
}
