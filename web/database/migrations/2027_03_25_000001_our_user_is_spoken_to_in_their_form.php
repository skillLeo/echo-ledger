<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How Arabic and Urdu speak of our user: her or him (App\Services\Madad\SpeakTo). Empty: not said, and that is how it begins, also for
 * every account there is. Only adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('spoken_to_as', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('spoken_to_as');
        });
    }
};
