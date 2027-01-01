<?php

declare(strict_types=1);

use App\Services\Accounts\ErasedPeople;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What others have of an erased account is found without reading every row (App\Services\Accounts\ErasedPeople): an item in
 * somebody's bell has the number of the person it is about beside its words, where it has been since 25 November 2026 as
 * viewData.actor_id, and a link that is only for the people it names is found among all links. Then the items and rows about
 * accounts erased until now are cleaned, in small steps: what fails there is reported and never stops the update, and
 * `php artisan echoledger:forget-erased` does it again. Each step is done on its own, so a half-run migration finishes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('notifications', 'actor_id')) {
            Schema::table('notifications', fn (Blueprint $table) => $table->unsignedBigInteger('actor_id')->nullable());
        }
        foreach (['notifications' => 'actor_id', 'share_links' => 'audience'] as $name => $column) {
            if (! Schema::hasIndex($name, [$column])) {
                Schema::table($name, fn (Blueprint $table) => $table->index($column));
            }
        }

        app(ErasedPeople::class)->cleanUp();
    }

    public function down(): void
    {
        foreach (['notifications' => 'actor_id', 'share_links' => 'audience'] as $name => $column) {
            if (Schema::hasIndex($name, [$column])) {
                Schema::table($name, fn (Blueprint $table) => $table->dropIndex([$column]));
            }
        }
        if (Schema::hasColumn('notifications', 'actor_id')) {
            Schema::table('notifications', fn (Blueprint $table) => $table->dropColumn('actor_id'));
        }
    }
};
