<?php

declare(strict_types=1);

namespace App\Http\Controllers\Connector;

use App\Services\Accounts\WebProof;
use Illuminate\Http\Request;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport's Allow, only after "Confirm it's you" in the last 10 minutes (QA-H03 follow-up): the consent page shows
 * Allow only then, and a form sent without it (an old page, another tab) gets no code.
 */
final class ApproveController extends ApproveAuthorizationController
{
    public function approve(Request $request, ResponseInterface $psrResponse): Response
    {
        abort_unless(WebProof::fresh(), 403, 'Confirm it is you first, then press Allow again.');

        return parent::approve($request, $psrResponse);
    }
}
