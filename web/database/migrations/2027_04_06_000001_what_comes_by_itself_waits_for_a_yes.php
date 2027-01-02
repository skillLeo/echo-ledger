<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A recording that came into its project by itself waits (`link_waits`): no share link of a project opens it before the yes of
 * that project's maker (`clients.link_yes_at`; App\Services\Sharing\LinkYes). Of what is in a project already, those wait that
 * say themselves how they came: by a caller, a rule or a request link. The others cannot be told apart from what a person
 * put there, and stay as they are. Stopped between the two tables, it goes on when it runs again. down() drops the two columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('capture_sessions', 'link_waits')) {
            Schema::table('capture_sessions', function (Blueprint $table): void {
                $table->boolean('link_waits')->default(false)->after('filed_by');
            });
        }
        if (! Schema::hasColumn('clients', 'link_yes_at')) {
            Schema::table('clients', function (Blueprint $table): void {
                $table->timestamp('link_yes_at')->nullable();
            });
        }
        DB::table('capture_sessions')->whereNotNull('client_id')
            ->where(fn (Builder $q) => $q->whereIn('filed_by', ['contact', 'rule'])->orWhere('origin', 'requested'))->update(['link_waits' => true]);
    }

    public function down(): void
    {
        foreach (['clients' => 'link_yes_at', 'capture_sessions' => 'link_waits'] as $in => $column) {
            if (Schema::hasColumn($in, $column)) {
                Schema::table($in, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
