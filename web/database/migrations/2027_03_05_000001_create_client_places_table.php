<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the person of a project is: a country, and a city when it is one of the list. Our user says it with one tap, and it
 * goes with the project. Not a column of `clients`: a change there makes every device fetch the project again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_places', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('client_id')->unique()->constrained()->cascadeOnDelete();
            // Null: our user was asked and did not say, or took it away. Without a row nobody has asked yet.
            $table->char('country', 2)->nullable();
            // Its id in resources/madad/places/cities.json.
            $table->string('city', 32)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_places');
    }
};
