<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card payments: each Freemius license paid by card, as its signed webhooks last described it (one row per license,
 * updated in place), with the account, workspace and plan it was matched to and the plan request it paid for. An event
 * older than `last_event_at` is ignored, so a late delivery cannot undo a newer state; `ended_at` marks a license that
 * expired or was deleted, which only a newer event granting it again brings back. `applied_plan_key` is the plan the
 * workspace was on when this license last changed it, so a plan staff or a bank transfer gave since is never
 * overwritten. It goes with the person's account, and with the workspace.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('freemius_licenses', function (Blueprint $table): void {
            $table->id();
            $table->string('fs_license_id', 20)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('upgrade_request_id')->nullable()->constrained()->nullOnDelete();
            $table->string('plan_key', 64);
            $table->string('applied_plan_key', 64)->nullable();
            $table->string('fs_plan_id', 20);
            $table->string('fs_user_id', 20)->nullable();
            $table->timestamp('expiration')->nullable();
            $table->boolean('is_cancelled')->default(false);
            $table->timestamp('last_event_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'expiration']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('freemius_licenses');
    }
};
