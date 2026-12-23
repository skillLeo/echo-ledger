<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The pre-launch audit's S0: a new address's code remembers whether its sign-up passed the anti-bot check (Cloudflare
 * Turnstile answered yes), so the account it makes gets the free trial only then while the check is on (Trials).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_codes', function (Blueprint $table): void {
            $table->timestamp('human_checked_at')->nullable()->after('ip');
        });
    }

    public function down(): void
    {
        Schema::table('email_codes', function (Blueprint $table): void {
            $table->dropColumn('human_checked_at');
        });
    }
};
