<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A running call loses Madad when its language is closed for customers (App\Services\Madad\LanguageSwitch), so the call remembers
 * which languages its app named with the newest ticket. Only adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('madad_calls', function (Blueprint $table): void {
            // {"me": "ur", "them": null}. Empty: from before this, so nobody has said them.
            $table->json('langs')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('madad_calls', function (Blueprint $table): void {
            $table->dropColumn('langs');
        });
    }
};
