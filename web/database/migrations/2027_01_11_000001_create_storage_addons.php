<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * STO-D (docs/PLAN_STORAGE.md §5, §6): storage add-ons bought without changing plan.
 *
 * - `storage_addons`: the packs staff offer (name, size, a monthly price and an optional yearly one in whole units of the
 *   currency, which plans may buy it (null = every plan that takes add-ons), on or off, the order shown). A pack is
 *   switched off, never deleted, so what people bought keeps its name.
 * - `user_addons`: the storage a person bought, from `starts_at` until `ends_at`. App\Services\Storage\StorageAccount
 *   counts a row while `ends_at` is in the future. Ending one (its period over, or a refund) sets `ends_at` and
 *   `ended_reason`; nothing the person stored is ever deleted for it.
 *
 * Rollback drops both tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_addons', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->unsignedBigInteger('bytes');
            $table->unsignedInteger('price');
            $table->unsignedInteger('yearly_price')->nullable();
            $table->string('currency', 3)->default('PKR');
            $table->json('plan_keys')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(50);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['active', 'sort_order']);
        });

        Schema::create('user_addons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('storage_addon_id')->nullable()->constrained('storage_addons')->nullOnDelete();
            $table->ulid('upgrade_request_id')->nullable()->index();
            $table->unsignedBigInteger('bytes');
            $table->string('period', 8)->default('month');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->string('ended_reason', 16)->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['user_id', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_addons');
        Schema::dropIfExists('storage_addons');
    }
};
