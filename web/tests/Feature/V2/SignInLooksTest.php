<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The sign-in and sign-up card, calm and on the console's scale: no red star (every field on it is needed, and red is
 * kept for errors, recording and deleting; the inputs still say they are required), the title at the titles' weight,
 * the two-step code's six boxes shaped like the other fields and as wide as the button under them, Terms and Privacy in
 * the page's footer at the caption size, and a failed sign-in said in the apps' words. Those words stay the same when
 * the email is unknown or may not sign in there, on purpose (tests/Feature/Admin/AdminAuthTest.php).
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-23 10:00:00', 'UTC'));
    Filament::setCurrentPanel('app');
    Mail::fake();
    Http::preventStrayRequests();
    Fx::user(['name' => 'Farah Siddiqui', 'email' => 'farah@example.test', 'password' => 'a-good-password-42']);
});

afterEach(function () {
    app()->setLocale('en');
});

function signInCss(): string
{
    return (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
}

it('shows no required star on the sign-in card', function () {
    expect(signInCss())->toContain(".fi-simple-main .fi-fo-field-label-required-mark {\n    display: none;\n}");
});

it('sets the card\'s title at the titles\' weight and line', function () {
    expect(signInCss())->toContain(".fi-simple-main .fi-simple-header-heading {\n    font-size: 24px;\n    font-weight: 600;\n    line-height: 32px;\n");
});

it('draws the two-step code\'s boxes like the other fields, across the card', function () {
    expect(signInCss())
        ->toContain(".fi-simple-main .fi-one-time-code-input-ctn {\n    display: grid;\n    grid-template-columns: repeat(6, minmax(0, 1fr));\n    width: 100%;\n}")
        ->toContain(".fi-simple-main .fi-one-time-code-input-ctn > .fi-one-time-code-input-digit {\n    width: 100%;\n    height: 48px;\n    border: 1px solid var(--border-strong);\n    border-radius: var(--radius-field);\n");
});

it('puts Terms and Privacy in the page\'s footer at the caption size', function () {
    $html = view('filament.legal-links')->render();

    expect($html)->toContain('<footer class="el-legal-links">')->toContain('>Terms</a>')->toContain('>Privacy</a>')->not->toContain('opacity')
        ->and(signInCss())->toContain(".el-legal-links {\n    display: flex;\n    flex-wrap: wrap;\n    justify-content: center;\n    gap: var(--space-4);\n    padding: var(--space-4);\n    font-size: 12px;\n    line-height: 16px;\n    color: var(--text-muted);\n}")
        ->toContain("html[lang='ur'] .el-legal-links {\n    font-size: 14px;\n    line-height: 28px;\n}");
});

it('says a failed sign-in in plain words', function (string $language, string $words) {
    app()->setLocale($language);

    Livewire::test(Login::class)->fillForm(['email' => 'farah@example.test'])->call('authenticate')->assertSet('step', Login::STEP_PASSWORD)
        ->fillForm(['password' => 'not-the-password'])->call('authenticate')
        ->assertHasFormErrors(['email' => $words]);
})->with([
    'English' => ['en', 'The email or password is not right. Check both and try again.'],
    'Urdu' => ['ur', 'ای میل یا پاس ورڈ درست نہیں۔ دونوں دیکھ کر دوبارہ کوشش کریں۔'],
]);
