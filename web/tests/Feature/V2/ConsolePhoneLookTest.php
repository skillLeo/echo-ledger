<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\GetTheApps;
use App\Filament\Pages\Upload;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Models\CaptureSession;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| What a new customer sees in the console, above all on a phone: Settings shows its list at once, a call shows what was said,
| the search field names no keys, and a sentence never says the opposite of the line below it. The places themselves are
| measured in a browser; here stand the rules that make them. Invented people and words only.
*/

beforeEach(function (): void {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], []);
    }
    $this->person = Fx::user();
    Filament::setCurrentPanel('app');
    $this->page = function (string $path, string $language = 'en'): string {
        $this->person->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();

        return (string) $this->actingAs($this->person->fresh(), 'web')->get($path)->assertOk()->getContent();
    };
});

/** A call whose transcript failed with [$code]; its sound is on the server or it is not. */
function phoneLookFailed(object $test, ?string $code, bool $sound): CaptureSession
{
    $call = CaptureSession::factory()->create(['user_id' => $test->person->id, 'workspace_id' => $test->person->current_workspace_id, 'title' => 'Price call',
        'status' => SessionStatus::Completed, 'duration_ms' => 61_000]);
    if ($sound) {
        $call->recordings()->create(['role' => 'primary', 'mime' => 'audio/ogg', 'channels' => 2, 'declared_size_bytes' => 10, 'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => 10,
            'total_chunks' => 1, 'received_chunks' => [0], 'upload_status' => UploadStatus::Ready, 'stored_path' => 'x/'.$call->id]);
    }
    $call->transcripts()->create(['kind' => 'final', 'provider' => 'soniox', 'status' => TranscriptStatus::Failed, 'error_code' => $code, 'language' => 'en', 'text' => '']);

    return $call->refresh();
}

/** The rules of [$sheet], without comments and with single spaces. */
function phoneLookRules(string $sheet): string
{
    return (string) preg_replace(['~/\*.*?\*/~s', '/\s+/'], ['', ' '], (string) file_get_contents(resource_path($sheet)));
}

it('says that the sound is safe only while it is there', function (?string $code): void {
    $gone = ($this->page)('/app/sessions/'.phoneLookFailed($this, $code, false)->id);
    expect($gone)->toContain('Transcription failed.')->toContain('The audio did not fully reach the server, or it is no longer stored.')
        ->toContain('Audio is not available')->not->toMatch('~el-banner-body[^>]*>(?:(?!</p>).)*Your audio is safe~s');

    $there = ($this->page)('/app/sessions/'.phoneLookFailed($this, $code, true)->id);
    expect($there)->toMatch('~el-banner-body[^>]*>(?:(?!</p>).)*Your audio is safe~s')->not->toContain('no longer stored');
})->with(['an engine' => [null], 'interrupted' => ['interrupted'], 'turned off' => ['turned_off']]);

it('keeps every other reason as it is, with or without the sound', function (): void {
    expect(($this->page)('/app/sessions/'.phoneLookFailed($this, 'budget_exceeded', false)->id))->toContain('The monthly transcription limit was reached.')->not->toContain('no longer stored');
});

it('has the list of Settings in the page, and shows it wherever no panel stands beside the page, in place of a button that opens nothing there', function (): void {
    $html = ($this->page)('/app/settings');
    expect($html)->toMatch('~<nav class="el-settings-nav"[^>]* hidden>~')->toContain('data-nav="notifications"')->toContain('data-nav="appearance"');

    $rules = phoneLookRules('css/filament/admin/settings.css');
    expect($rules)->toContain("@layer base { @media not all and (min-width: 1024px) { .el-settings.is-framed:not([data-mode='page']) .el-settings-nav[hidden] { display: block !important; } } }")
        // While somebody searches, the field stays and only the groups make room for what was found.
        ->toContain("@media not all and (min-width: 1024px) { .el-settings.is-framed[data-mode='overview'] .el-settings-main { order: -1; } .el-settings.is-framed[data-mode='search'] .el-settings-nav > :not(.el-set-search) { display: none; } }");
    expect(phoneLookRules('css/v2/console.css'))->toContain('@media not all and (min-width: 1024px) { .el-set-show-groups { display: none; } }');
});

it('names no keys in the search field of a phone, and keeps them on a computer', function (): void {
    expect(($this->page)('/app'))->toMatch('~fi-input-wrp-label">\s*(?:⌘K|Ctrl K)~u');
    expect(phoneLookRules('css/v2/console.css'))->toContain('@media (max-width: 720px) { .v2-tb .fi-global-search-field .fi-input-wrp-suffix { display: none; } }');
});

it('puts the workspace line in reading order in Urdu, and leaves the English one as it was', function (): void {
    $this->person->currentWorkspace->forceFill(['name' => 'Harbor Studio'])->save();
    expect(($this->page)('/app/workspace', 'ur'))->toContain("\u{2068}Harbor Studio\u{2069} · ");
    expect(($this->page)('/app/workspace'))->toContain('Harbor Studio · You are an owner')->not->toContain("\u{2068}Harbor Studio");
});

it('gives the lines of an Urdu warning their room', function (): void {
    expect(phoneLookRules('css/filament/admin/theme.css'))->toContain("html[lang='ur'] .el-banner-body { line-height: var(--el-text-urdu-body-line); }");
});

it('leaves room for what was said above the player of a phone: one row of chips, one row of tools', function (): void {
    expect(phoneLookRules('css/v2/console.css'))->toContain('@media (max-width: 720px) { .el-recording-chips > .el-chips, .fi-body .el-player .el-tools { flex-wrap: nowrap; overflow-x: auto;');
});

it('keeps a line of the call beside the person who said it, whichever way its letters run', function (): void {
    // The row stays as wide as it was, so a press beside a short word still plays it; only its text stands at the speaker's side.
    expect(phoneLookRules('css/v2/console.css'))->toContain('.fi-body .el-player .el-line { text-align: match-parent; text-align: -webkit-match-parent; }')
        ->toContain('.fi-body .el-player .el-line > span { display: inline-block; max-width: 100%; text-align: start; unicode-bidi: plaintext; }')
        ->not->toMatch('/\.el-line \{[^}]*width: fit-content/');
    expect(phoneLookRules('css/filament/admin/theme.css'))->toContain("[dir='rtl'] .el-player .el-line[data-hit] { box-shadow: inset -3px 0 0 var(--el-unsure); }");
});

it('gives a new customer the first step on an empty Home, and only there', function (): void {
    foreach (['en' => ['Get the apps', 'Upload'], 'ur' => ['ایپس حاصل کریں', 'اپ لوڈ کریں']] as $language => [$apps, $upload]) {
        $first = Str::betweenFirst(($this->page)('/app', $language), 'data-home-first>', '</div>');
        expect($first)->toContain('href="'.GetTheApps::getUrl().'"')->toContain($apps)->toContain('href="'.Upload::getUrl().'"')->toContain($upload);
    }
    phoneLookFailed($this, null, true);
    expect(($this->page)('/app'))->toContain('data-home-recent')->not->toContain('data-home-first');
});

it('keeps the parts of the player inside its card on the narrowest screens', function (): void {
    expect(phoneLookRules('css/v2/console.css'))->toContain('@media (max-width: 720px) { .fi-body .el-player .el-dock { column-gap: clamp(var(--el-space-4), calc((100% - var(--el-space-40) * 6) / 5), var(--el-space-12)); } }');
});

it('gives the name of the Library view a line of its own where it has no room beside the way back', function (): void {
    expect(phoneLookRules('css/v2/console.css'))
        ->toContain("@media (max-width: 720px) { :root[data-lib-title='wraps'] .v2-lib-shell.is-right .v2-lib-crumbs { display: grid; grid-template-columns: minmax(0, 1fr); row-gap: 0; } }");
});

it('begins the hint of an empty question where the page begins to read', function (): void {
    expect(phoneLookRules('css/v2/console.css'))->toContain('.v2-po-ask-input:placeholder-shown { direction: inherit; text-overflow: ellipsis; }');
});

it('says the same of the sound beside the list of the Library as on the page of the call', function (): void {
    $words = function (bool $sound): string {
        $call = phoneLookFailed($this, null, $sound);
        $this->actingAs($this->person->fresh(), 'web');

        return (string) Livewire::test(ListCaptureSessions::class)->set('selected', $call->id)->html();
    };
    expect($words(false))->toContain('it is no longer stored')->not->toContain('Your audio is safe');
    expect($words(true))->toContain('Your audio is safe');
});

it('names the results of the search of Settings only once they are there', function (): void {
    expect(($this->page)('/app/settings'))->toContain('data-settings-search')->not->toContain('aria-controls="el-set-results"')->not->toContain('id="el-set-results"');
    $this->actingAs($this->person->fresh(), 'web');
    expect(Livewire::test(EditProfile::class)->set('settingsQuery', 'password')->html())->toContain('aria-controls="el-set-results"')->toContain('id="el-set-results"');
});

it('says why a call failed in the reader\'s language beside the list of the Library', function (): void {
    $call = phoneLookFailed($this, null, true);
    $this->person->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $this->actingAs($this->person->fresh(), 'web');
    app()->setLocale('ur');
    $banner = Str::betweenFirst((string) Livewire::test(ListCaptureSessions::class)->set('selected', $call->id)->html(), 'el-banner-body">', '</span>');
    // Livewire's own marks stand between the word and the colon.
    expect(preg_replace('/<!--.*?-->/s', '', $banner))->toContain('ناکام:')->not->toContain('Failed');
});
