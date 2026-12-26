<?php

declare(strict_types=1);

// What the server has written down about the calls of a run, as JSON: the money, the streams it gave, the tickets and the
// numbers the relay sent, and what was agreed.

use App\Models\ClientAgreement;
use App\Services\Usage\AiRest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

/** @var Application $app */
$app = require __DIR__.'/start.php';
$app->make(Kernel::class)->bootstrap();

$rows = [];
foreach (['capture_sessions', 'usage_ledger', 'stt_grants', 'madad_calls', 'madad_numbers', 'client_agreements'] as $table) {
    $rows[$table] = DB::table($table)->get();
}
// The text of an agreement is encrypted in its row: here it is as the client's page shows it.
$rows['agreements_shown'] = ClientAgreement::query()->withoutGlobalScopes()->get()->map(static fn (ClientAgreement $one): array => ['id' => $one->id, 'version' => $one->version, 'shown' => $one->shown()]);
// What the admin's banner says while our account gets no answers from the models.
$rows['rests'] = AiRest::open();
echo json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
