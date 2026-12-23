<?php

declare(strict_types=1);

namespace App\Http\Controllers\Connector;

use App\Models\User;
use App\Services\Accounts\WebProof;
use App\Services\Connector\ConnectorCalls;
use App\Services\Connector\ConsentPage;
use App\Services\Workspaces\Workspaces;
use Illuminate\Http\Request;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport's Allow, only after "Confirm it's you" in the last 10 minutes (QA-H03 follow-up): the consent page shows
 * Allow only then, and a form sent without it (an old page, another tab) gets no code: it goes back to the consent page
 * to confirm again.
 */
final class ApproveController extends ApproveAuthorizationController
{
    public function approve(Request $request, ResponseInterface $psrResponse): Response
    {
        // A page left open past the proof's 10 minutes goes back to its consent address: "Confirm it's you", then Allow.
        $back = $request->session()->get(ConsentPage::AUTHORIZE_URL);
        if (! WebProof::fresh() && is_string($back) && str_starts_with($back, url('/oauth/authorize').'?')) {
            return redirect()->to($back);
        }
        abort_unless(WebProof::fresh(), 403, 'Confirm it is you first, then press Allow again.');
        // A page opened before the workspace's owner turned AI apps off (ConsentPage) gets no code either.
        $user = $request->user();
        $workspaces = app(Workspaces::class);
        $workspace = $user instanceof User ? $workspaces->current($user) : null;
        abort_if($user instanceof User && $workspace !== null && ! $workspaces->allowsAiApps($user, $workspace), 403, ConnectorCalls::AI_APPS_OFF);

        return parent::approve($request, $psrResponse);
    }
}
