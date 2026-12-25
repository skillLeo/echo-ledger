<?php

declare(strict_types=1);

use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The file picker (FilePond, inside Filament's file upload) in an Urdu console: Filament brings FilePond's words in
 * many languages but not Urdu, so "tap to cancel", "Upload complete" and "590 bytes" stayed English. The console's
 * head gives each picker the Urdu words as it starts.
 */

function filePondConsole(string $language): string
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $user = Fx::user();
    $user->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    Filament::setCurrentPanel('app');

    return (string) test()->actingAs($user->fresh(), 'web')->get('/app/settings/profile')->assertOk()->getContent();
}

it('gives the file picker its Urdu words in an Urdu console, and nothing in English', function () {
    expect(filePondConsole('ur'))->toContain("document.addEventListener('FilePond:init'")->toContain('labelTapToCancel')
        ->and(filePondConsole('en'))->not->toContain('FilePond:init');
});

it('has an Urdu line for every word of the picker, its {braces} kept for FilePond to fill', function () {
    $view = (string) file_get_contents(resource_path('views/filament/v2/filepond-urdu.blade.php'));
    preg_match_all("/__\\('((?:[^'\\\\]|\\\\.)*)'/", $view, $keys);
    $urdu = json_decode((string) file_get_contents(lang_path('ur.json')), true);

    // The 38 labels FilePond and its plugins show, Browse inside the first, Retry used twice.
    expect(array_unique($keys[1]))->toHaveCount(38);
    foreach ($keys[1] as $key) {
        expect($urdu)->toHaveKey($key);
        preg_match_all('/\{\w+\}/', $key, $braces);
        foreach ($braces[0] as $brace) {
            expect($urdu[$key])->toContain($brace);
        }
    }
});

it('lays the picker\'s lines and the photo dialog\'s note out right to left in Urdu', function () {
    // Each line of a file (its status, its size) takes its direction from its own first letter: "179 بائٹس" and
    // "اپ لوڈ ہو رہی ہے 43%" read right to left in FilePond's left-to-right panel, a file name left to right.
    expect((string) file_get_contents(resource_path('css/v2/console.css')))
        ->toContain("html[dir='rtl'] .fi-body .filepond--root :is(.filepond--file-status-main, .filepond--file-status-sub, .filepond--file-info-main,\n    .filepond--file-info-sub) {\n    unicode-bidi: plaintext;\n}");

    // The note starts with an Urdu word, so its line is right to left; the size is one run.
    $note = __('JPEG, PNG or WebP, up to 5 MB. It is cut to a square and shown beside your name on every device.', [], 'ur');
    expect(preg_match('/^[^A-Za-z\x{0600}-\x{06FF}]*[\x{0600}-\x{06FF}]/u', $note))->toBe(1)
        ->and($note)->toContain("\u{2068}5\u{00A0}MB\u{2069}");
});
