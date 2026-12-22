<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Free's description (the pricing page's line under its name) said transcripts come only from the person's own Groq
 * key or the computer; since the launch's values Free has 120 transcription minutes a month made on the platform. The
 * description the default plans migration wrote is replaced by one that says so, on a Free plan that has those minutes
 * (production does, since 16 Dec). A description edited in Admin › Plans, or a Free plan without the minutes, is left
 * as it is. down() puts the earlier text back only while the description is exactly the new one.
 */
return new class extends Migration
{
    private const BEFORE = 'Record, organise, search and share. Transcripts with your own free Groq key, or on your computer.';

    private const AFTER = 'Record, organise, search and share. Transcription on EchoLedger: 120 minutes a month.';

    public function up(): void
    {
        DB::table('plans')->where('key', 'free')->where('description', self::BEFORE)->where('monthly_minutes', 120)
            ->update(['description' => self::AFTER]);
    }

    public function down(): void
    {
        DB::table('plans')->where('key', 'free')->where('description', self::AFTER)->update(['description' => self::BEFORE]);
    }
};
