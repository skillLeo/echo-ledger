<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Support\SettingsContext;
use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\Device;
use App\Services\Assist\AssistPrepWork;
use App\Services\InterfaceFlags;
use App\Services\Storage\RecordingFiles;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/Support/prep_helpers.php';

/*
 * Get ready's new result in the console (PARITY row 90, behind ca_prep_v2 as on the desktop): the opening's Edit and
 * Shorter, each one of the prep's corrections in the desktop's own words, and "Save this CV for next time?" after the
 * first CV file, which keeps the file already read as a saved CV, never reading or paying for it again. Start stays in
 * the apps, and Practice this waits for the browser's metering.
 */

beforeEach(function () {
    assistRelaySetUp();
    Filament::setCurrentPanel('app');
    Storage::fake('recordings');
});

/** [$device]'s person signed in, with ca_prep_v2 [$on] for them, and a prep of [$type] of theirs. */
function prepV2Of(Device $device, bool $on, string $type = 'existing_client'): AssistPrep
{
    $user = $device->user->fresh();
    app(InterfaceFlags::class)->set('ca_prep_v2', false, 0, [], $on ? [$user->id] : [], null);
    test()->actingAs($user, 'web');

    return AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $user->id, 'meeting_type' => $type,
        'title' => 'Order portal', 'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
}

/** The original kept at [$path], decrypted with what it is bound to. */
function prepV2Plain(string $path, string $aad): string
{
    $plain = app(RecordingFiles::class)->decryptToMemory($path, $aad);
    $plain->rewind();

    return (string) $plain->fread(1 << 16);
}

describe('the opening', function () {
    it('edits the opening word for word and makes it shorter, each a correction with what is left', function () {
        $ai = fakePrepAi();
        $device = assistPerson('pro');
        $prep = prepV2Of($device, true);
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->set('drafts.client_asked', 'An order portal with login and payments.')->call('send', 'client_asked')->set('myName', 'Hassam')->call('getReady')
            ->assertSee('Your opening')->assertSee('Shown on the card when the call starts.')->assertSee('Quick update on the order portal')
            ->assertSee('Uses 1 correction. 5 left.')->assertDontSee('Start with this');

        $page->call('editOpening')->assertSet('editingOpening', true)->assertSet('openingDraft', $prep->fresh()->prep_result['opening'])
            ->set('openingDraft', '  Hi all, the order portal is done.  ')->call('saveOpening')
            ->assertSet('editingOpening', false)->assertSet('openingDraft', '')->assertSee('Uses 1 correction. 4 left.');
        expect(collect($ai->calls)->where('call', 'correct')->pluck('input')->all())->toBe(["Use this opening, word for word:\nHi all, the order portal is done."])
            ->and($prep->fresh()->corrections_used)->toBe(1);

        $page->call('shorterOpening')->assertSee('Uses 1 correction. 3 left.');
        expect(collect($ai->calls)->where('call', 'correct')->pluck('input')->last())->toBe('Make the opening shorter.')
            ->and($prep->fresh()->corrections_used)->toBe(2);

        // Cancel leaves it as it was, and an empty field sends nothing.
        $page->call('editOpening')->call('cancelOpening')->assertSet('editingOpening', false);
        $page->call('editOpening')->set('openingDraft', '   ')->call('saveOpening')->assertSet('editingOpening', true);
        expect($prep->fresh()->corrections_used)->toBe(2);
    });

    it('asks for Get ready again once the corrections are used, and hides Edit and Shorter while the result is stale', function () {
        $ai = fakePrepAi();
        $device = assistPerson('pro');
        $prep = prepV2Of($device, true);
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->set('drafts.client_asked', 'An order portal.')->call('send', 'client_asked')->set('myName', 'Hassam')->call('getReady');
        $prep->fresh()->forceFill(['corrections_used' => 5])->save();
        $page->call('$refresh')->assertSeeHtml('wire:click="shorterOpening"')->assertSee('Press Get ready again.')
            // Sent anyway (an old page): refused, worded from its code, nothing asked of the model.
            ->call('shorterOpening')->assertNotified('Press Get ready again.');
        expect(collect($ai->calls)->where('call', 'correct'))->toHaveCount(0);

        $page->set('drafts.my_work', 'Payments 70%.')->call('send', 'my_work')
            ->assertSee('You changed something since.')->assertDontSeeHtml('wire:click="shorterOpening"')->assertDontSeeHtml('wire:click="editOpening"');
    });

    it('keeps the read-only opening while ca_prep_v2 is off, and refuses its Edit and Shorter', function () {
        $ai = fakePrepAi();
        $device = assistPerson('pro');
        $prep = prepV2Of($device, false);
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->set('drafts.client_asked', 'An order portal.')->call('send', 'client_asked')->set('myName', 'Hassam')->call('getReady')
            ->assertSee('Start with this')->assertDontSee('Your opening')->assertDontSee('Uses 1 correction.')
            ->call('editOpening')->assertSet('editingOpening', false)
            ->set('openingDraft', 'Hi.')->call('saveOpening')->call('shorterOpening');
        expect(collect($ai->calls)->where('call', 'correct'))->toHaveCount(0)->and($prep->fresh()->corrections_used)->toBe(0);
        // Start stays in the apps either way.
        $page->assertSee('Start the call from the desktop or phone app.');
    });
});

describe('Save this CV for next time?', function () {
    it('offers the first CV file once it is read, and keeps it with its words, never read again', function () {
        $ai = fakePrepAi();
        $device = assistPerson('pro');
        $prep = prepV2Of($device, true, 'interview');
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->set('uploads.cv', UploadedFile::fake()->createWithContent('Ayesha CV.txt', 'Ayesha Khan. Sales executive, 2 years.'))
            ->assertSee('Save this CV for next time?')->assertSee('Ayesha CV.txt');
        $item = $prep->items()->sole();
        expect($page->get('cvOffer'))->toBe($item->id);

        $page->call('saveCv')->assertNotified('Saved for next time')->assertSet('cvOffer', null)->assertDontSee('Save this CV for next time?')
            // The CV just kept is the one already in About you: not offered again.
            ->assertDontSee('Use my saved CV');
        $saved = AssistLibraryFile::query()->withoutGlobalScopes()->sole();
        expect($saved->only(['user_id', 'kind', 'name', 'mime', 'status', 'text']))
            ->toBe(['user_id' => $device->user_id, 'kind' => 'cv', 'name' => 'Ayesha CV.txt', 'mime' => 'text/plain', 'status' => 'ready', 'text' => 'Ayesha Khan. Sales executive, 2 years.'])
            ->and($saved->size_bytes)->toBe($item->size_bytes)
            // Its original is a copy bound to the saved CV; the prep's bubble keeps its own.
            ->and($saved->path)->toBe('assist-library/'.$device->user_id.'/'.$saved->id.'.elr')
            ->and(prepV2Plain((string) $saved->path, $saved->id))->toBe('Ayesha Khan. Sales executive, 2 years.')
            ->and(app(RecordingFiles::class)->exists((string) $item->fresh()->path))->toBeTrue()
            // Nothing read by a model, for the file or the copy.
            ->and(collect($ai->calls)->whereIn('call', ['pdf', 'image']))->toHaveCount(0);

        // The next prep offers the saved CV, and no new offer after a CV file.
        $next = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'interview',
            'title' => 'Next round', 'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
        Livewire::test(AssistPrepPage::class, ['prep' => $next->id])->assertSee('Use my saved CV: Ayesha CV.txt')
            ->set('uploads.cv', UploadedFile::fake()->createWithContent('Other.txt', 'Another CV.'))
            ->assertSet('cvOffer', null)->assertDontSee('Save this CV for next time?');
    });

    it('goes with Not now, offers only a CV file of About you, and waits while a file is read', function () {
        fakePrepAi();
        $device = assistPerson('pro');
        $prep = prepV2Of($device, true, 'interview');
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->set('uploads.job', UploadedFile::fake()->createWithContent('job.txt', 'Sales Executive at Mehran Foods.'))->assertSet('cvOffer', null)
            ->set('uploads.cv', UploadedFile::fake()->createWithContent('cv.txt', 'Ayesha Khan.'))->assertSee('Save this CV for next time?')
            ->call('notNowCv')->assertSet('cvOffer', null)->assertDontSee('Save this CV for next time?');
        expect(AssistLibraryFile::query()->withoutGlobalScopes()->count())->toBe(0);
        // As on the desktop, the next CV file attached after Not now is offered again.
        $page->set('uploads.cv', UploadedFile::fake()->createWithContent('cv2.txt', 'Ayesha Khan, again.'))->assertSee('cv2.txt');
        expect($page->get('cvOffer'))->toBe($prep->items()->where('name', 'cv2.txt')->value('id'));

        // While a file is still being read the offer waits, and Save does nothing; a file that could not be read ends it.
        $item = $prep->items()->where('name', 'cv2.txt')->sole();
        $item->forceFill(['status' => 'reading'])->save();
        $page->call('$refresh')->assertDontSee('Save this CV for next time?')->call('saveCv');
        expect(AssistLibraryFile::query()->withoutGlobalScopes()->count())->toBe(0);
        $item->forceFill(['status' => 'failed', 'error' => 'file_unreadable'])->save();
        $page->call('$refresh')->assertSet('cvOffer', null);
    });

    it('is not offered while ca_prep_v2 is off, nor to a person who keeps a saved CV, and keeps to the plan', function () {
        fakePrepAi();
        $device = assistPerson('free');
        $prep = prepV2Of($device, false, 'interview');
        Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->set('uploads.cv', UploadedFile::fake()->createWithContent('cv.txt', 'Ayesha Khan.'))
            ->assertSet('cvOffer', null)->assertDontSee('Save this CV for next time?')
            ->call('saveCv');
        expect(AssistLibraryFile::query()->withoutGlobalScopes()->count())->toBe(0);

        // On, with a saved CV kept already (read or not): no offer.
        $other = prepV2Of($device, true, 'interview');
        $kept = AssistLibraryFile::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'kind' => 'cv',
            'name' => 'Old CV.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1000, 'status' => 'reading']);
        Livewire::test(AssistPrepPage::class, ['prep' => $other->id])
            ->set('uploads.cv', UploadedFile::fake()->createWithContent('cv.txt', 'Ayesha Khan.'))->assertSet('cvOffer', null);

        // A CV saved meanwhile (in an app) ends an open offer; the offer is the page's own, never the browser's.
        $kept->delete();
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $other->id])
            ->set('uploads.cv', UploadedFile::fake()->createWithContent('cv3.txt', 'Ayesha Khan, three.'))->assertSee('Save this CV for next time?');
        $offered = $page->get('cvOffer');
        AssistLibraryFile::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'kind' => 'cv',
            'name' => 'From the app.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1000, 'status' => 'ready', 'text' => 'CV']);
        $page->call('$refresh')->assertSet('cvOffer', null)->assertDontSee('Save this CV for next time?');
        expect(fn () => $page->set('cvOffer', $offered))->toThrow(CannotUpdateLockedPropertyException::class);
    });

    it('refuses past the plan\'s saved CVs, and a bubble that is not a read file', function () {
        fakePrepAi();
        $device = assistPerson('free');
        $prep = prepV2Of($device, true, 'interview');
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->set('uploads.cv', UploadedFile::fake()->createWithContent('cv.txt', 'Ayesha Khan.'))->assertSee('Save this CV for next time?');
        $item = $prep->items()->sole();
        // Free keeps one: a CV kept in an app between the offer and Save is refused with the plan's number, nothing kept.
        $limit = fn () => AssistLibraryFile::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
            'kind' => 'cv', 'name' => 'From the app.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1000, 'status' => 'ready', 'text' => 'CV']);
        $limit();
        try {
            app(AssistPrepWork::class)->saveItemAsCv($item);
            $this->fail('kept past the plan');
        } catch (ApiError $e) {
            expect([$e->apiCode(), $e->extra()['limit'], $e->extra()['value']])->toBe(['limit_reached', 'saved_cvs', 1])
                ->and(AssistPrepPage::problem($e->apiCode(), $e->extra()))->toBe('Your plan keeps 1 saved CVs.');
        }

        $text = app(AssistPrepWork::class)->addText($prep, 'cv', 'I sold textiles.');
        AssistLibraryFile::query()->withoutGlobalScopes()->delete();
        expect(fn () => app(AssistPrepWork::class)->saveItemAsCv($text))->toThrow(ApiError::class, 'This file could not be read.')
            ->and(AssistLibraryFile::query()->withoutGlobalScopes()->count())->toBe(0)
            ->and(Storage::disk('recordings')->allFiles('assist-library'))->toBe([])
            ->and($page->get('cvOffer'))->toBe($item->id);
    });
});

it('says the opening\'s lines and the offer in Urdu, with the desktop\'s words', function () {
    fakePrepAi();
    $device = assistPerson('pro');
    $prep = prepV2Of($device, true);
    $user = $device->user->fresh();
    $user->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $this->actingAs($user->fresh(), 'web');
    app()->setLocale('ur');

    $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
        ->set('drafts.client_asked', 'An order portal.')->call('send', 'client_asked')->set('myName', 'Hassam')->call('getReady');
    $words = str_replace(["\u{2068}", "\u{2069}"], '', $page->html());
    expect($words)->toContain('آپ کی شروعات')->toContain('کال شروع ہونے پر کارڈ پر دکھائی دیتی ہے۔')
        ->toContain('اس سے 1 درستی استعمال ہوگی۔ 5 باقی ہیں۔')->toContain('مختصر')->not->toContain('Your opening');

    $interview = prepV2Of($device, true, 'interview');
    $this->actingAs($user->fresh(), 'web');
    app()->setLocale('ur');
    Livewire::test(AssistPrepPage::class, ['prep' => $interview->id])
        ->set('uploads.cv', UploadedFile::fake()->createWithContent('cv.txt', 'Ayesha Khan.'))->assertSee('یہ CV اگلی بار کے لیے محفوظ کریں؟')
        ->call('saveCv')->assertNotified('اگلی بار کے لیے محفوظ ہو گیا');
    app()->setLocale('en');
});
