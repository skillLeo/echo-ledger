<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The student offer (PR-H06): 30% off Pro for a person who confirmed a university email address by the link we send
 * there (App\Services\Entitlements\StudentOffer). `student_pending_email` waits for its link (sent at
 * `student_sent_at`); once opened it becomes `student_email`, confirmed at `student_verified_at`. One university
 * address counts for one account at a time: `student_email` is unique (kept lower case, without its plus part). An
 * upgrade request priced with the offer says so (`offer` = student,
 * its percent in `percent` as a promo code's).
 *
 * Rollback drops the columns: the offer ends for everyone, requests already made keep their price and percent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('student_email')->nullable();
            $table->string('student_pending_email')->nullable();
            $table->timestamp('student_sent_at')->nullable();
            $table->timestamp('student_verified_at')->nullable();
            $table->unique('student_email');
        });
        Schema::table('upgrade_requests', function (Blueprint $table): void {
            $table->string('offer', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('upgrade_requests', function (Blueprint $table): void {
            $table->dropColumn('offer');
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['student_email']);
            $table->dropColumn(['student_email', 'student_pending_email', 'student_sent_at', 'student_verified_at']);
        });
    }
};
