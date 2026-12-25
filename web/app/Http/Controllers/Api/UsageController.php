<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Assist\PracticeSpeech;
use App\Services\LiveTranslate\LiveTranslateBudget;
use App\Services\Usage\CaptionTime;
use App\Services\Usage\UsageLedger;
use App\Services\Usage\UsageSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * POST /api/usage — idempotent streaming usage report (docs/API.md). Accepted even while the monthly limit is
 * reached: the spend already happened and the ledger must know about it. Since v1.5 a report counts only for streaming
 * this device was granted, and a viewer's device has none (403 not_allowed). Since 2.0.0-ax use case `practice` with the
 * person's practice session is a practice's speech, one channel, billed to the Practice budget when it counts against
 * one of this device's practice grants (PracticeSpeech::report); else it is dictation, as is a report with a session of
 * theirs that is not a practice, or none, on the channels it reports or its device's last token had, the more;
 * someone else's session answers 404.
 */
final class UsageController extends Controller
{
    public function store(Request $request, UsageLedger $ledger, UsageSummary $usage, PracticeSpeech $practices): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $data = $request->validate([
            'report_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{8,64}$/'],
            'use_case' => ['required', 'string', Rule::in([
                SttUseCase::LiveCaptions->value, SttUseCase::Dictation->value, SttUseCase::GameTranslate->value, SttUseCase::WatchTranslate->value,
                PracticeSpeech::USE_CASE,
            ])],
            // Live Translate is always Soniox (POST /api/live-translate/token).
            'provider' => ['required', 'string', Rule::enum(SttProviderKey::class),
                Rule::when(in_array($request->input('use_case'), LiveTranslateBudget::useCases(), true), [Rule::in([SttProviderKey::Soniox->value])])],
            'session_id' => ['nullable', 'string', 'size:26'],
            'streamed_ms' => ['required', 'integer', 'min:0', 'max:86400000'],
            'channels' => ['required', 'integer', 'min:1', 'max:2'],
            'ended_at' => ['nullable', ...SessionController::instantRules()],
            // Since 2.0.0-bx: the grant it streamed under (`grant_id` of its token); a 0 ms report naming one settles it.
            'grant_id' => ['nullable', 'string', 'ulid'],
        ]);

        $practice = $data['use_case'] === PracticeSpeech::USE_CASE ? $practices->session($device, $data['session_id'] ?? null) : null;

        ['entry' => $entry, 'duplicate' => $duplicate] = match (true) {
            $practice !== null => $practices->report($device, $practice, $data, $ledger),
            // Named a practice, but no practice of theirs: dictation, at least on the channels of the device's last token.
            $data['use_case'] === PracticeSpeech::USE_CASE => $ledger->recordStreaming($device,
                [...$data, 'use_case' => SttUseCase::Dictation->value, 'channels' => $practices->dictationChannels($device, (int) $data['channels'])]),
            default => $ledger->recordStreaming($device, $data),
        };
        if (! $duplicate) {
            app(CaptionTime::class)->checkReport($entry);
        }

        return response()->json([
            'report' => [
                'id' => $entry->id,
                'report_id' => $entry->report_id,
                'use_case' => $entry->use_case,
                'provider' => $entry->provider,
                // A practice's report names its Live Assist session.
                'session_id' => $entry->capture_session_id ?? ($entry->use_case === PracticeSpeech::USE_CASE ? $practice?->id : null),
                'streamed_ms' => $entry->duration_ms,
                'channels' => $entry->channels,
                'billed_ms' => $entry->billed_ms,
                'cost_usd' => round((float) $entry->cost_usd, 4),
                'occurred_at' => $entry->occurred_at->utc()->toAtomString(),
                'duplicate' => $duplicate,
            ],
            'usage' => $usage->toArray($device->workspace_id),
            // Since v1.3: Live Translate's own budget, so the phone can warn at 80 % and pause at 100 %.
            'live_translate' => app(LiveTranslateBudget::class)->state($device->workspace_id),
        ], $duplicate ? 200 : 201);
    }
}
