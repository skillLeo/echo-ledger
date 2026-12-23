<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\CaptureSession;
use App\Models\SessionOpen;
use App\Services\InterfaceFlags;
use App\Services\Storage\AudioBin;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The recording page as the apps have it (bugs/PARITY.md, web rows): Delete says the recording goes to Recently deleted
 * and offers Undo, Mark as unread works on the open recording, and audio in the Trash shows a line with Restore audio
 * in place of the player.
 */

beforeEach(function () {
    Storage::fake('recordings');
    $this->owner = Fx::user();
    $this->device = Fx::device($this->owner);
    $this->session = Fx::session($this->owner, $this->device, ['title' => 'Supplier call', 'status' => SessionStatus::Completed]);
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->owner->fresh(), 'web');
});

/** The notices waiting for the next page, as JSON. */
function recordingPageNotices(): string
{
    app(NotificationMailbox::class)->flush();
    $notices = new Notifications;
    $notices->mount();
    $notices->pullNotificationsFromSession();

    return (string) json_encode($notices->notifications->toArray(), JSON_UNESCAPED_UNICODE);
}

it('says Delete moves the recording to Recently deleted, never that it cannot be undone, and brings it back with Undo', function () {
    $page = Livewire::test(ViewCaptureSession::class, ['record' => $this->session->id])
        ->assertActionExists('delete', fn (Action $a): bool => $a->getModalDescription() === 'Deletes the recording and transcript on every device. You can restore it from Recently deleted for '.CaptureSession::binWords().'.');

    $page->callAction('delete')->assertRedirect();
    $notices = recordingPageNotices();
    preg_match('/"token":"([A-Za-z0-9]{32})"/', $notices, $m);
    expect($notices)->toContain('1 recording moved to Recently deleted')->toContain('el-library-undo-delete')
        ->and(CaptureSession::onlyTrashed()->whereKey($this->session->id)->exists())->toBeTrue();

    Livewire::test(ListCaptureSessions::class)->dispatch('el-library-undo-delete', token: $m[1] ?? '')->assertNotified('1 recording is back');
    expect(CaptureSession::query()->whereKey($this->session->id)->exists())->toBeTrue();
});

it('offers no Undo for a recording still uploading, and none on the classic page', function () {
    $uploading = Fx::session($this->owner, $this->device, ['status' => SessionStatus::Uploading]);
    Livewire::test(ViewCaptureSession::class, ['record' => $uploading->id])->callAction('delete');
    expect(recordingPageNotices())->toContain('1 recording moved to Recently deleted')->not->toContain('el-library-undo-delete');

    app(InterfaceFlags::class)->set('ui_v2.library', false, 0, [], [], 'off');
    Livewire::test(ViewCaptureSession::class, ['record' => $this->session->id])
        ->assertActionExists('delete', fn (Action $a): bool => ! str_contains((string) $a->getModalDescription(), 'cannot be undone'))
        ->callAction('delete');
    expect(recordingPageNotices())->toContain('1 recording moved to Recently deleted')->not->toContain('el-library-undo-delete');
});

it('marks the open recording unread, and read again, for this person only', function () {
    $teammateOpen = SessionOpen::query()->create(['capture_session_id' => $this->session->id, 'user_id' => Fx::user()->id, 'opened_at' => now()]);
    $page = Livewire::test(ViewCaptureSession::class, ['record' => $this->session->id]);
    $mine = fn (): bool => SessionOpen::query()->where('capture_session_id', $this->session->id)->where('user_id', $this->owner->id)->exists();
    expect($mine())->toBeTrue();

    $page->assertActionExists('unread', fn (Action $a): bool => $a->getLabel() === 'Mark as unread')
        ->callAction('unread')->assertNotified('Marked as unread');
    expect($mine())->toBeFalse()->and($teammateOpen->fresh())->not->toBeNull();

    $page->assertActionExists('unread', fn (Action $a): bool => $a->getLabel() === 'Mark as read')
        ->callAction('unread')->assertNotified('Marked as read');
    expect($mine())->toBeTrue();
});

it('shows audio in the Trash in place of the player, with Restore audio, and says when it is gone for good', function () {
    $recording = Fx::readyRecording($this->session);
    app(AudioBin::class)->trash($this->session->fresh());
    $stream = route('admin.recordings.stream', ['recording' => $recording->id]);

    $this->get('/app/sessions/'.$this->session->id)->assertOk()
        ->assertSee('Audio is in the Trash. The transcript stays.')->assertSee('Restore audio')->assertDontSee($stream, false);

    Livewire::test(ViewCaptureSession::class, ['record' => $this->session->id])->call('restoreAudio')
        ->assertNotified('Audio restored')->assertRedirect('/app/sessions/'.$this->session->id);
    expect($this->session->fresh()->audio_deleted_at)->toBeNull();
    $this->get('/app/sessions/'.$this->session->id)->assertOk()->assertDontSee('Audio is in the Trash')->assertSee($stream, false);

    app(AudioBin::class)->trash($this->session->fresh());
    $this->travel(CaptureSession::binHours() + 1)->hours();
    $this->get('/app/sessions/'.$this->session->id)->assertOk()
        ->assertSee('This audio was deleted for good. The transcript stays.')->assertDontSee('Restore audio');
    Livewire::test(ViewCaptureSession::class, ['record' => $this->session->id])->call('restoreAudio')
        ->assertNotified('This recording can no longer be restored.')->assertNoRedirect();
});

it('keeps Restore audio from someone who may not bring the recording back', function () {
    Fx::readyRecording($this->session);
    app(AudioBin::class)->trash($this->session->fresh());
    Gate::before(fn ($user, string $ability) => $ability === 'restore' && $user->id === $this->owner->id ? false : null);

    $this->get('/app/sessions/'.$this->session->id)->assertOk()->assertSee('Audio is in the Trash. The transcript stays.')->assertDontSee('Restore audio');
    Livewire::test(ViewCaptureSession::class, ['record' => $this->session->id])->call('restoreAudio')->assertForbidden();
    expect($this->session->fresh()->audio_deleted_at)->not->toBeNull();
});

it('reads the new lines in Urdu', function () {
    app()->setLocale('ur');
    expect(__('Audio is in the Trash. The transcript stays.'))->toBe('آڈیو ردی میں ہے۔ ٹرانسکرپٹ موجود ہے۔')
        ->and(__('This audio was deleted for good. The transcript stays.'))->toBe('یہ آڈیو ہمیشہ کے لیے مٹ چکی ہے۔ ٹرانسکرپٹ موجود ہے۔')
        ->and(__('Restore audio'))->toBe('آڈیو واپس لائیں')
        ->and(__('Restoring…'))->toBe('واپس لائی جا رہی ہے…')
        ->and(__('Marked as unread'))->toBe('نہ پڑھی گئی کا نشان لگ گیا')
        ->and(__('Marked as read'))->toBe('پڑھی ہوئی کا نشان لگ گیا');
});
