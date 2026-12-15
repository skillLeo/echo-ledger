<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * STO-B (docs/PLAN_STORAGE.md §3): the storage level a person is at (notice, warning, urgent, full; null below the
 * first level) and what was sent to them about it, per channel (App\Services\Storage\StorageAlerts), so no level is
 * told more often than the admin's counts. Rollback drops both columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'alert_level')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('alert_level', 16)->nullable();
                $table->json('alert_sent_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'alert_level')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn(['alert_level', 'alert_sent_at']);
            });
        }
    }
};
