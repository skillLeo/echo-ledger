<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Labels v2 (contract 2.0.0-ce, docs/API.md "Labels v2"): a list keeps an icon from the shared list (none, the coloured
 * dot, for every list there is); the server keeps what a deleted list took away for a minute, so Undo brings it back
 * from any device of the person (label_list_undos: same owner and workspace keys as label_lists, so it is the person's
 * own in one workspace); and an account remembers when its default labels were settled (given, or left out because it
 * had labels), so it gets them once. Additions only: no row changes, every existing row reads as before (no icon,
 * nothing to undo, defaults not settled yet). Down drops exactly these.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('label_lists', 'icon')) {
            Schema::table('label_lists', function (Blueprint $table): void {
                $table->string('icon', 40)->nullable()->after('color');
            });
        }
        if (! Schema::hasTable('label_list_undos')) {
            Schema::create('label_list_undos', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                // As label_lists.label_key: the name in lower case, compared byte for byte on MySQL and MariaDB.
                $key = $table->string('label_key', 160);
                if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                    $key->collation('utf8mb4_bin');
                }
                $table->string('name', 160);
                $table->string('color', 7)->nullable();
                $table->string('icon', 40)->nullable();
                $table->unsignedInteger('position');
                // The label as each recording spelt it => the recordings that lost it.
                $table->json('labels');
                $table->timestamp('restore_until');
                $table->timestamps();
                $table->unique(['workspace_id', 'user_id', 'label_key']);
                $table->index('restore_until');
            });
        }
        if (! Schema::hasColumn('users', 'default_labels_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestamp('default_labels_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('label_list_undos');
        if (Schema::hasColumn('label_lists', 'icon')) {
            Schema::table('label_lists', function (Blueprint $table): void {
                $table->dropColumn('icon');
            });
        }
        if (Schema::hasColumn('users', 'default_labels_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('default_labels_at');
            });
        }
    }
};
