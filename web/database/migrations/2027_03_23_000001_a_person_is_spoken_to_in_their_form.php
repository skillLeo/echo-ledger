<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a page after a call speaks to the person of a file: her, him or both (App\Services\Madad\SpeakTo). Empty: nobody was asked yet.
 *
 * Only a new column that may be empty: an older app does not know it, and nothing else reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->string('spoken_to_as', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn('spoken_to_as');
        });
    }
};
