<?php

declare(strict_types=1);

use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Services\AuditLog;

/*
 * A line of the audit log always fits its columns. The live database refuses one that is a letter too long, and AuditLog goes on
 * without it, so the line would be lost; SQLite takes any length, so the lengths are counted here.
 */

it('cuts a summary that is too long so that it fits with its three dots', function (string $letter): void {
    $summary = str_repeat($letter, 300);
    $line = app(AuditLog::class)->record('settings_changed', null, null, $summary);

    $saved = AuditEvent::query()->findOrFail($line?->id)->summary;
    expect(mb_strlen($saved))->toBeLessThanOrEqual(255)->and($saved)->toEndWith('…')->and($summary)->toStartWith(mb_substr($saved, 0, -1))
        ->and(mb_strlen($saved))->toBeGreaterThan(120);
})->with(['English' => ['a'], 'Urdu' => ['ک'], 'letters of double width' => ['語']]);

it('keeps a summary that fits as it is', function (): void {
    $summary = str_repeat('a', 254);

    expect(app(AuditLog::class)->record('settings_changed', null, null, $summary)?->refresh()->summary)->toBe($summary);
});

it('cuts the browser\'s name and the id of what it is about to their columns, with nothing added', function (): void {
    request()->headers->set('User-Agent', $browser = str_repeat('b', 300));
    $about = (new CaptureSession)->forceFill(['id' => $id = str_repeat('c', 60)]);
    $line = app(AuditLog::class)->record('session_deleted', null, $about, 'Recording deleted')?->refresh();

    expect($line?->user_agent)->toBe(substr($browser, 0, 255))->and($line?->subject_id)->toBe(substr($id, 0, 40));
});

it('keeps the line when the browser\'s name or the summary holds bytes that are no letters', function (string $bytes): void {
    request()->headers->set('User-Agent', "Browser {$bytes}");
    $line = app(AuditLog::class)->record('session_deleted', null, null, "Recording deleted: {$bytes}")?->refresh();

    expect($line?->user_agent)->toBe('Browser ?')->and($line?->summary)->toBe('Recording deleted: ?');
})->with(['an old Latin letter' => ["\xE9"], 'half a letter' => ["\xC3"]]);
