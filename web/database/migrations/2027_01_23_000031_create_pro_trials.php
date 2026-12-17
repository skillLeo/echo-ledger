<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The free Pro trial (PR-H06): a new account's own workspace gets the trial plan for 7 days, with no payment. The
 * workspace keeps its own plan (the default one); the trial only lays the trial plan over it until `trial_ends_at`
 * (App\Services\Entitlements\Trials). `trial_ended_at` is when the hourly run closed it and told the person.
 *
 * `trial_claims` keeps who already had a trial, once per person: a keyed hash of the email address (its plus part and
 * a Gmail address's dots left out) and of the Google account's id. Only the hash is kept, so a deleted account's
 * address is not, and a new account with the same address or Google account starts on Free.
 *
 * Rollback drops both: running trials end at once (their workspaces are on their own plan already).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->timestamp('trial_started_at')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('trial_ended_at')->nullable();
            $table->index(['trial_ends_at', 'trial_ended_at']);
        });
        Schema::create('trial_claims', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 16);
            $table->char('digest', 64);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['kind', 'digest']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trial_claims');
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropIndex(['trial_ends_at', 'trial_ended_at']);
            $table->dropColumn(['trial_started_at', 'trial_ends_at', 'trial_ended_at']);
        });
    }
};
