<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Health\Uptime;
use Illuminate\Http\JsonResponse;

/**
 * GET /healthz for an outside uptime monitor (QA-H10, docs/ADMIN_GUIDE.md "Outside monitoring"): 200 with
 * {"status": "ok"} when every check passes, 503 with {"status": "fail"} and the failing check's name otherwise. Outside
 * the web middleware, so a monitor's visit starts no session. Names only, never an error's text.
 */
final class HealthzController
{
    public function __invoke(Uptime $uptime): JsonResponse
    {
        $checks = $uptime->checks();
        $ok = Uptime::healthy($checks);

        return response()->json(['status' => $ok ? 'ok' : 'fail', 'checks' => $checks], $ok ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
