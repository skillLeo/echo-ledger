<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What one call may cost all together holds also while the relay has not reported yet what its checks did cost: until then the
 * reading of the finished call counts the most they can have cost (App\Services\Madad\Spending). Only adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('madad_calls', function (Blueprint $table): void {
            // US cents. Empty: the call is from before this.
            $table->unsignedInteger('live_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('madad_calls', function (Blueprint $table): void {
            $table->dropColumn('live_cents');
        });
    }
};
