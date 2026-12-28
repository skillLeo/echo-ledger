<?php

declare(strict_types=1);

namespace App\Http\Controllers\Madad;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\User;
use App\Services\Madad\Agreed\OnlyThisChange;
use App\Services\Madad\ProjectFacts;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\Workspaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Send a page with only this change" (docs/MADAD_PACK.md, section 6): one press of the owner of a page that both sides said yes to. It
 * makes a draft and leads to Send, where they can open it before it goes out; nothing goes to anybody.
 */
final class OnlyThisChangeController extends Controller
{
    public function __invoke(Request $request, Workspaces $workspaces, string $page): RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $workspace = (int) ($workspaces->current($user)->id ?? throw new NotFoundHttpException);
        $door = ProjectFacts::ofAgreement($page, $workspace, (int) $user->id) ?? throw new NotFoundHttpException;
        $file = Client::query()->where(['workspace_id' => $workspace, 'user_id' => $user->id])->findOrFail($door->projectId);
        $fact = $request->input('fact');
        // Words of somebody else are no words of this project, whoever's page they are sent with.
        is_string($fact) && $door->fact($fact) !== null || throw new NotFoundHttpException;
        // After that, so nobody else learns from a 403 that this page is there.
        abort_unless(ConsoleAccess::full(), 403);
        // Something else was said, fixed or agreed on since: there is nothing to send any more.
        $made = OnlyThisChange::make($file, $page, $fact) ?? abort(409);
        $open = route('madad.pages.send', ['page' => $made]);
        $private = ['Cache-Control' => 'no-store, private'];

        return $request->expectsJson() ? response()->json(['open' => $open], 200, $private) : redirect()->to($open, 303)->withHeaders($private);
    }
}
