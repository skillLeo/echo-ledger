<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * STO-B (docs/PLAN_STORAGE.md §6): bonus storage staff give one person, with an optional end and the reason, on top of
 * the plan (App\Services\Storage\StorageAccount). Each grant is also in the audit log. Rollback drops the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_bonuses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('bytes');
            $table->timestamp('expires_at')->nullable();
            $table->string('reason', 500);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_bonuses');
    }
};
