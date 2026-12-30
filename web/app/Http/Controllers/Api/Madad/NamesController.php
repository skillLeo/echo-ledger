<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Models\MadadCall;
use App\Services\Madad\Pack\PackNames;
use App\Services\Madad\RememberedNames;
use App\Stt\KeytermPolicy;
use App\Support\Api\FieldErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `POST /api/madad/projects/{project}/names` (docs/MADAD_API.md, MX-44): "Add this name" on a word of the captions. The name goes
 * among the words of this project of our user, where they also see it and can take it away again. The call pack reads them, so the
 * relay has it with its next look. A name the pack would leave out is refused: nobody is told that something is known that is not.
 */
final class NamesController extends Controller
{
    public function __invoke(Request $request, string $project, RememberedNames $names): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $file = Client::query()->whereKey($project)->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->first() ?? throw new NotFoundHttpException;
        ['name' => $typed] = FieldErrors::validate($request->all(), ['name' => ['required', 'string', 'max:200']]);

        $name = KeytermPolicy::sanitize([$typed])[0] ?? '';
        if (preg_match('/[\p{L}\p{N}]/u', $name) !== 1 || KeytermPolicy::validate($name) !== null || PackNames::isAddress($name)) {
            throw FieldErrors::fail(['name' => [['invalid', 'Type one name, at most five words.']]]);
        }
        if (KeytermPolicy::carriesNumber($name) || ! PackNames::isSafe($name)) {
            throw new ApiError(422, 'name_is_number', 'A name with a number, a day or a time in it cannot be added.');
        }
        $kept = $names->add($file, $name, inCall: true) ?? throw new ApiError(409, 'names_full', 'This project has as many words as fit. Remove one first.');

        return response()->json(['name' => $kept, 'in_call' => self::isKnown($file, $kept)], 201)->header('Cache-Control', 'no-store, private');
    }

    /**
     * Whether a call that runs now knows [$name] from the next line on: the relay asks for the names of [$file] only with the right
     * to checks, and no ear is told a day, a month or a price word ("June"), which stays the month it is in the captions too. Else
     * the name is on the list, and nobody is told that it is known.
     */
    private static function isKnown(Client $file, string $name): bool
    {
        if (KeytermPolicy::forEngines([$name]) === []) {
            return false;
        }
        $call = MadadCall::query()->where(['workspace_id' => $file->workspace_id, 'user_id' => $file->user_id, 'client_id' => $file->id])
            ->where('ticket_ends_at', '>', now())->latest('updated_at')->first();

        return in_array('checks', $call->rights ?? [], true);
    }
}
