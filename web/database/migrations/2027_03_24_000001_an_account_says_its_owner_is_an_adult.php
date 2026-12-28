<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a person ticked "I am 18 or older" at sign-up (App\Services\Accounts\SignUp), beside the time of the Terms. Empty for
 * every account made before, and for one made in an app too old to ask: nobody is asked again. Never a birth date. Only adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('adult_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('adult_confirmed_at');
        });
    }
};
