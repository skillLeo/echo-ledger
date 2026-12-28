<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A page after a call whose call was filed under another person or project since (App\Models\CaptureSession, when it is updated): which
 * call that was. What such a page says is no agreement with the person it stands under, also when the call is deleted later; without
 * this it looks like a page that was made without a call. Empty for every other page, also for each that is there today. No foreign
 * key: it must stay when the call goes. Only adds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_agreements', function (Blueprint $table): void {
            $table->char('left_call', 26)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('client_agreements', function (Blueprint $table): void {
            $table->dropIndex(['left_call']);
            $table->dropColumn('left_call');
        });
    }
};
