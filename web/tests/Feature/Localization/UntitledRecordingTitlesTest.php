<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Models\CaptureSession;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Titles\GenericTitles;
use Illuminate\Support\Facades\App;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
| An untitled recording is called by its app ("Phone call", "WhatsApp Business call"). The console in Urdu says it in
| Urdu, like the line under it; the API and what is stored stay English.
*/

function untitledCall(User $owner, SourceApp $app): CaptureSession
{
    return Fx::session($owner, null, ['source_app' => $app, 'title' => null]);
}

it('names untitled recordings in the page\'s language', function () {
    App::setLocale('ur');
    expect(CaptureSession::fallbackTitleFor(SourceApp::PhoneCall))->toBe('فون کال')
        ->and(CaptureSession::fallbackTitleFor(SourceApp::VoiceNote))->toBe('وائس نوٹ')
        ->and(CaptureSession::fallbackTitleFor(SourceApp::Other))->toBe('ریکارڈنگ')
        ->and(CaptureSession::fallbackTitleFor(SourceApp::WhatsAppBusiness))->toContain('WhatsApp Business')->toEndWith('کال');

    App::setLocale('en');
    expect(CaptureSession::fallbackTitleFor(SourceApp::PhoneCall))->toBe('Phone call')
        ->and(CaptureSession::fallbackTitleFor(SourceApp::WhatsAppBusiness))->toBe('WhatsApp Business call');
});

it('still knows a stored English app title as generic on a console in Urdu', function () {
    App::setLocale('ur');

    expect(GenericTitles::is('WhatsApp call'))->toBeTrue()
        ->and(GenericTitles::is('Phone call'))->toBeTrue()
        ->and(GenericTitles::exactNames())->toContain('voice note')->not->toContain('وائس نوٹ');
});

it('shows them in Urdu in the Library of a console set to Urdu, and keeps the stored title empty', function () {
    // The console speaks Urdu in the new frame (ConsoleLanguage).
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $owner = Fx::user();
    $owner->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $call = untitledCall($owner, SourceApp::PhoneCall);

    $this->actingAs($owner->fresh(), 'web')->get('/app/sessions')->assertOk()->assertSee('فون کال')->assertDontSee('Phone call');
    expect($call->fresh()->title)->toBeNull();
});

it('keeps the API in English', function () {
    $owner = Fx::user();
    $owner->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    [, $token] = $this->enroll($owner);
    untitledCall($owner, SourceApp::WhatsAppBusiness);

    expect(collect($this->asToken($token)->getJson('/api/library')->assertOk()->json('data'))->pluck('title')->all())->toContain('WhatsApp Business call');
});
