<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Filament\Pages\Ask;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\Notice;
use App\Filament\Support\NoticeTargets;
use App\Filament\Support\Refusal;
use App\Models\UsageLedgerEntry;
use App\Services\ClientAi\AnswerCut;
use App\Services\ClientAi\ClientAi;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Projects\FilingRules;
use App\Services\SettingsRepository;
use App\Services\Usage\AiOff;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * What Ask says when it can't answer, in Urdu on an Urdu page: the Ask page and a project's Ask tab. The server's refusal
 * (ApiError) keeps its English sentence for the API and says it in the page's language for the console (said()), with
 * the project page's other refusals (a name taken, a file or a filing rule) the same way.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->person = Fx::user(['name' => 'Bilal Qureshi']);
    $this->project = Fx::client($this->person, 'Acme');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    // The Ask page and the project's Settings are in the redesigned console.
    foreach ([...InterfaceFlags::UI_V2, InterfaceFlags::PROJECTS_V2] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->person, 'web');
});

/** What is shown, without the marks that keep a Latin name or an amount in its own direction (RtlIsolates). */
function shownWords(?string $text): string
{
    return str_replace(["\u{2068}", "\u{2069}"], '', (string) $text);
}

/** Asks on both pages, in [$language], and gives what each says. @return list<string|null> */
function askRefusedWith(string $language): array
{
    // As the console's language middleware sets it for someone who chose it.
    app()->setLocale($language);
    $ask = Livewire::test(Ask::class)->set('project', (string) test()->project->id)->set('question', 'When do we launch?')->call('ask');
    $tab = Livewire::test(ViewClient::class, ['record' => test()->project->id])->call('setTab', 'ask')->set('question', 'When do we meet?')->call('ask');
    foreach ([$ask, $tab] as $page) {
        $page->assertSee($page->get('askError'));
    }

    return [$ask->get('askError'), $tab->get('askError')];
}

dataset('reasons Ask can\'t answer', [
    'not set up' => [function () {
        app(CredentialVault::class)->forget('anthropic', 'api_key');
    }, 'AI is not set up yet. Try again later.', 'AI ابھی سیٹ اپ نہیں ہوا۔'],
    'turned off' => [function () {
        app(SettingsRepository::class)->set(AiOff::SETTING, [AiOff::PROJECT_AI]);
    }, 'AI is turned off for now. Try again later.', 'AI ابھی بند ہے۔'],
    'the month\'s budget used' => [function () {
        app(SettingsRepository::class)->set('client_ai.monthly_usd', 1);
        $project = test()->project;
        UsageLedgerEntry::query()->create(['workspace_id' => $project->workspace_id, 'user_id' => $project->user_id, 'client_id' => $project->id, 'source' => 'server',
            'report_id' => 'client-ai/ask-errors', 'use_case' => 'client_ask', 'provider' => 'claude', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0,
            'unit_price_usd' => 0, 'cost_usd' => 1, 'billable' => true, 'occurred_at' => now()]);
    }, 'This month\'s AI budget ($1.00) is used up. Raise it in Settings → AI.', 'اس مہینے کا AI بجٹ ($1.00) ختم ہو گیا ہے۔ اسے ترتیبات › AI میں بڑھائیں۔'],
    'the provider down' => [function () {
        test()->mock(ClientAi::class)->shouldReceive('ask')->andThrow(new RuntimeException('Overloaded.'));
    }, 'The AI could not answer right now. Try again in a minute.', 'AI ابھی جواب نہیں دے سکا۔ ایک منٹ بعد دوبارہ کوشش کریں۔'],
    'an answer cut short' => [function () {
        test()->mock(ClientAi::class)->shouldReceive('ask')->andThrow(new AnswerCut(AnswerCut::MESSAGE, ['input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-test']));
    }, 'The answer was too long to finish. Ask a narrower question.', 'جواب اتنا لمبا تھا کہ پورا نہ ہو سکا۔ ذرا محدود سوال پوچھیں۔'],
]);

it('says why Ask can\'t answer in Urdu, on the Ask page and in the project', function (Closure $given, string $english, string $urdu) {
    $given();
    foreach (askRefusedWith('ur') as $said) {
        expect(shownWords($said))->toContain($urdu)->not->toContain($english);
    }
})->with('reasons Ask can\'t answer');

it('says the same in English on an English page', function (Closure $given, string $english) {
    $given();
    expect(askRefusedWith('en'))->toBe([$english, $english]);
})->with('reasons Ask can\'t answer');

it('has Urdu for the API\'s reasons about a recording with no transcript too', function (string $reason) {
    expect(__($reason, [], 'ur'))->not->toBe($reason);
})->with(['This recording has no transcript to ask about yet.', 'None of your recordings has a transcript to ask about yet.',
    'This question is still being answered. Its answer comes in a moment.', "This month's AI credits (:amount) are used up. They come back next month, or with a bigger plan.",
    "AI is paused for now: this month's AI limit is reached. Try again later.", 'AI notes are not in your plan']);

it('keeps a name or an amount out of the sentence its Urdu is found by, and the API\'s English as it was', function () {
    // A project's name is never looked up as a sentence, whatever is in it.
    $refused = new ApiError(409, 'rule_exists', '“:name” already has this rule.', values: ['name' => 'auth.failed :name']);
    expect($refused->getMessage())->toBe('“auth.failed :name” already has this rule.')->and($refused->said())->toBe($refused->getMessage());

    app()->setLocale('ur');
    expect($refused->getMessage())->toBe('“auth.failed :name” already has this rule.')
        ->and(shownWords($refused->said()))->toBe('“auth.failed :name” میں یہ قاعدہ پہلے سے موجود ہے۔')
        // No Urdu for it: its English, not nothing.
        ->and((new ApiError(409, 'x', 'A sentence nobody has put in Urdu.'))->said())->toBe('A sentence nobody has put in Urdu.');
});

it('shows a refusal as a notice in the page\'s language, with the page that can put it right', function () {
    app()->setLocale('ur');
    $notice = Refusal::notice(new ApiError(403, 'ai_budget_reached', "This month's AI budget (:amount) is used up. Raise it in Settings → AI.", values: ['amount' => '$5.00']));
    expect(shownWords((string) $notice->getTitle()))->toBe('اس مہینے کا AI بجٹ ($5.00) ختم ہو گیا ہے۔ اسے ترتیبات › AI میں بڑھائیں۔')
        ->and($notice->getStatus())->toBe('danger')
        ->and($notice->toArray())->toEqual(Notice::make($notice->getId())->title($notice->getTitle())
        ->url(NoticeTargets::forError(new ApiError(403, 'ai_budget_reached', 'x')))->danger()->toArray());
});

it('says a project page\'s other errors in Urdu: a name taken, a file and a rule refused', function () {
    $other = Fx::client($this->person, 'Beta');
    app(FilingRules::class)->add($other, 'title', 'invoice');
    app()->setLocale('ur');
    $page = Livewire::test(ViewClient::class, ['record' => $this->project->id]);

    $page->set('ruleKind', 'title')->set('ruleValue', 'Invoice')->call('addRule');
    expect(shownWords($page->errors()->first('ruleValue')))->toBe('“Beta” میں یہ قاعدہ پہلے سے موجود ہے۔');
    $page->set('ruleKind', 'contact')->set('ruleValue', 'nobody')->call('addRule');
    expect($page->errors()->first('ruleValue'))->toBe('فون نمبر یا ای میل پتا دیں۔');
    $page->set('upload', UploadedFile::fake()->create('song.zip', 4, 'application/zip'));
    expect($page->errors()->first('upload'))->toContain('ٹیکسٹ یا مارک ڈاؤن فائل، یا کوئی تصویر شامل کریں۔');

    $page->call('setTab', 'settings')->set('settingsName', 'Beta')->call('saveSettings');
    expect($page->errors()->first('settingsName'))->toBe('اس فولڈر میں اس نام کا پروجیکٹ پہلے سے موجود ہے۔');
});
