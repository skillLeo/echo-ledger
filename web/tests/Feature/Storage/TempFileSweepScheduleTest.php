<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

/*
| SW-14: the temp-file sweep has its own schedule line, so a reconcile step that fails before it never skips it. Files
| parked in livewire-tmp for more than an hour go; newer ones (an upload still being filled in) stay.
*/

it('runs the temp-file sweep on its own every 10 minutes', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'files:sweep-temp'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('*/10 * * * *');
});

it('removes uploads parked in livewire-tmp for over an hour and keeps newer ones', function () {
    $disk = Storage::fake(FileUploadConfiguration::disk());
    $dir = FileUploadConfiguration::directory();
    $disk->put($dir.'/old-upload.bin', 'parked');
    $disk->put($dir.'/new-upload.bin', 'being filled in');
    touch($disk->path($dir.'/old-upload.bin'), time() - 2 * 3600);

    Artisan::call('files:sweep-temp');

    expect($disk->exists($dir.'/old-upload.bin'))->toBeFalse()->and($disk->exists($dir.'/new-upload.bin'))->toBeTrue();
});

it('leaves the files to a sweep already running', function () {
    $disk = Storage::fake(FileUploadConfiguration::disk());
    $dir = FileUploadConfiguration::directory();
    $disk->put($dir.'/old-upload.bin', 'parked');
    touch($disk->path($dir.'/old-upload.bin'), time() - 2 * 3600);
    $lock = Cache::lock('temp-files:sweep', 60);
    $lock->get();

    Artisan::call('files:sweep-temp');
    expect($disk->exists($dir.'/old-upload.bin'))->toBeTrue();

    $lock->release();
    Artisan::call('files:sweep-temp');
    expect($disk->exists($dir.'/old-upload.bin'))->toBeFalse();
});
