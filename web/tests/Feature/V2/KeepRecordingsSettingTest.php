<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\Recording;
use App\Models\User;
use App\Models\Workspace;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * STO-A: the console's Settings › Storage › Keep recordings for and What to delete, the same setting the apps show.
 */

beforeEach(function () {
    app(SettingsRepository::class)->set('retention_days', 365);
    $this->owner = Fx::user();
    $this->plan = Plan::query()->create(['key' => 'k-'.Str::lower(Str::random(6)), 'name' => 'Keep', 'retention_days' => 30, 'retention_from' => now()->subYears(5)]);
    Workspace::query()->findOrFail($this->owner->current_workspace_id)->forceFill(['plan_id' => $this->plan->id])->save();
    Plan::query()->create(['key' => 'longer', 'name' => 'Longer', 'on_offer' => true, 'sort_order' => 1, 'retention_days' => 365]);
    $this->actingAs($this->owner, 'web');
    Filament::setCurrentPanel('app');
});

it('shows the person\'s days and what goes on the Storage page', function () {
    $this->get('/app/settings/storage')->assertOk()->assertSee('Keep recordings for')->assertSee('30 days')->assertSee('What to delete')->assertSee('Audio only');

    $this->owner->forceFill(['retention_days' => 7, 'retention_scope' => 'all'])->save();
    $this->get('/app/settings/storage')->assertOk()->assertSee('7 days')->assertSee('Everything');
});

it('saves a choice, a custom number of days, and the plan default again', function () {
    Livewire::test(EditProfile::class, ['subpage' => 'storage'])->callAction('keepRecordings', ['choice' => '14'])->assertHasNoActionErrors();
    expect($this->owner->fresh()->retention_days)->toBe(14);

    Livewire::test(EditProfile::class, ['subpage' => 'storage'])->callAction('keepRecordings', ['choice' => 'custom', 'custom' => 21])->assertHasNoActionErrors();
    expect($this->owner->fresh()->retention_days)->toBe(21);

    Livewire::test(EditProfile::class, ['subpage' => 'storage'])->callAction('keepRecordings', ['choice' => 'default'])->assertHasNoActionErrors();
    expect($this->owner->fresh()->retention_days)->toBeNull();

    Livewire::test(EditProfile::class, ['subpage' => 'storage'])->callAction('retentionScope', ['scope' => 'all'])->assertHasNoActionErrors();
    expect($this->owner->fresh()->retention_scope)->toBe('all');
});

it('names the plan for longer choices and never saves them', function () {
    Livewire::test(EditProfile::class, ['subpage' => 'storage'])->mountAction('keepRecordings')
        ->assertFormFieldExists('choice', 'mountedActionSchema0', fn (Select $select): bool => $select->getOptions()['60'] === '60 days · Available on Longer'
            && $select->getOptions()['never'] === 'Never delete · Not available' && $select->getOptions()['30'] === '30 days');
    Livewire::test(EditProfile::class, ['subpage' => 'storage'])->callAction('keepRecordings', ['choice' => '90']);
    expect($this->owner->fresh()->retention_days)->toBeNull();
});

it('shows what a shorter period moves before it is saved', function () {
    $device = Fx::device($this->owner);
    $session = Fx::session($this->owner, $device);
    Recording::query()->forceCreate(['capture_session_id' => $session->id, 'role' => 'primary', 'mime' => 'audio/ogg', 'stored_path' => 'x/a.ogg', 'stored_size_bytes' => 5 * 1024 ** 2,
        'declared_size_bytes' => 5 * 1024 ** 2, 'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => 1024, 'total_chunks' => 1, 'received_chunks' => [0], 'upload_status' => 'ready']);
    CaptureSession::query()->withoutGlobalScopes()->whereKey($session->id)->update(['created_at' => now()->subDays(20), 'status' => 'completed']);

    $below = fn (string $field, string $words): Closure => fn ($component): bool => str_contains(html_entity_decode((string) $component->getChildSchema('below_content')?->toHtmlString()), $words);
    Livewire::test(EditProfile::class, ['subpage' => 'storage'])->mountAction('keepRecordings')->fillForm(['choice' => '14'])
        ->assertFormFieldExists('choice', 'mountedActionSchema0', $below('choice', 'The audio of 1 recordings (5 MB) moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days.'))
        ->fillForm(['choice' => '30'])
        ->assertFormFieldExists('choice', 'mountedActionSchema0', fn ($component): bool => ! $below('choice', 'moves to Trash')($component))
        ->fillForm(['choice' => 'custom', 'custom' => 10])
        ->assertFormFieldExists('custom', 'mountedActionSchema0', $below('custom', 'Audio of recordings older than 10 days will be deleted The audio of 1 recordings (5 MB) moves to Trash'));
    expect(User::query()->find($this->owner->id)->retention_days)->toBeNull();
});

it('says in Urdu when a shorter period moves the recordings: at the next daily cleanup, then 7 days in Trash', function () {
    $device = Fx::device($this->owner);
    $session = Fx::session($this->owner, $device);
    Recording::query()->forceCreate(['capture_session_id' => $session->id, 'role' => 'primary', 'mime' => 'audio/ogg', 'stored_path' => 'x/a.ogg', 'stored_size_bytes' => 5 * 1024 ** 2,
        'declared_size_bytes' => 5 * 1024 ** 2, 'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => 1024, 'total_chunks' => 1, 'received_chunks' => [0], 'upload_status' => 'ready']);
    CaptureSession::query()->withoutGlobalScopes()->whereKey($session->id)->update(['created_at' => now()->subDays(20), 'status' => 'completed']);
    app()->setLocale('ur');

    $below = fn (string $words): Closure => fn ($component): bool => str_contains(html_entity_decode((string) $component->getChildSchema('below_content')?->toHtmlString()), $words);
    Livewire::test(EditProfile::class, ['subpage' => 'storage'])->mountAction('keepRecordings')->fillForm(['choice' => '14'])
        ->assertFormFieldExists('choice', 'mountedActionSchema0', $below('ریکارڈنگز کی آڈیو'))
        // The numbers come wrapped in direction marks; the words around them are the agreed ones.
        ->assertFormFieldExists('choice', 'mountedActionSchema0', $below('اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں'))
        ->assertFormFieldExists('choice', 'mountedActionSchema0', $below('دن رہے گی۔'));
});
