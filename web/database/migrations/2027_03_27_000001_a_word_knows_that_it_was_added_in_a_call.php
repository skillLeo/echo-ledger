<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a word of a project was added as a name in a call ("Add this name", App\Http\Controllers\Api\Madad\NamesController). An
 * engine takes only the first names, some of them ten, so such a name stands near the front (App\Services\Madad\Pack\PackNames).
 * Empty for every other word, also for each that is there today. Only adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_keyterms', function (Blueprint $table): void {
            $table->timestamp('added_in_call_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('client_keyterms', function (Blueprint $table): void {
            $table->dropColumn('added_in_call_at');
        });
    }
};
