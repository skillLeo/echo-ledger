<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The translator of a call has money of its own beside that of the call (App\Services\Madad\Spending), and it is held back from
 * the person's month for as long as the call goes on. Only adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('madad_calls', function (Blueprint $table): void {
            // US cents. Empty: this call's translator has none, and what it asks is paid with the money of the call.
            $table->unsignedInteger('translator_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('madad_calls', function (Blueprint $table): void {
            $table->dropColumn('translator_cents');
        });
    }
};
