<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Pages\LiveAssist\AssistPreps;
use App\Filament\Pages\LiveAssist\AssistSessions;
use App\Filament\Support\ConsoleV2;
use App\Models\AssistPrep;
use App\Services\Assist\AssistRecords;
use App\Services\Workspaces\ConsoleAccess;
use App\Support\AssistName;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Assistant (v2.0, docs/v2/IA.md 3, named Live until the launch polish gave it the desktop's name): everything during a call. On the web that is a voice note recorded in the browser and,
 * where it is on, Call Assistant's sessions and preps; recording calls and meetings, Live Translate, Dictation and
 * Captions are in the apps, so they are listed with where to find them, never hidden. Only under ui_v2.shell.
 *
 * Where Call Assistant is on, its part is the apps' Assistant hub (Hub.tsx): how it works on the first visit, three
 * equal choices that each open Get ready, and More types. Practice needs the microphone and the call's sound, so on
 * the web it says where it is.
 */
class Live extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'live';

    protected string $view = 'filament.v2.live';

    public static function canAccess(): bool
    {
        return ConsoleV2::shell();
    }

    /**
     * The kinds of call (the apps' prep.ts KIND_WORDS): the three choices, then More types. Each is named as its meeting
     * type is (AssistRecords::MEETING_TYPES); Practice has none here, it is in the apps.
     */
    public const KINDS = [
        'client' => ['type' => 'existing_client', 'line' => 'A meeting about your work. Starts with your update.', 'icon' => 'users'],
        'interview' => ['type' => 'interview', 'line' => 'Applying for a job. Uses the job post and your CV.', 'icon' => 'user'],
        'practice' => ['type' => null, 'line' => 'A mock interview, out loud. No call is recorded.', 'icon' => 'mic'],
        'new_client' => ['type' => 'new_client', 'line' => 'A first talk with someone who may hire you.', 'icon' => 'chat'],
        'general' => ['type' => 'general', 'line' => 'Any other call you want help with.', 'icon' => 'chat'],
    ];

    public const MAIN_KINDS = ['client', 'interview', 'practice'];

    public const MORE_KINDS = ['new_client', 'general'];

    public function getTitle(): string|Htmlable
    {
        return __('Assistant');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $record = Upload::canAccess() ? Upload::getUrl(['record' => 1]) : null;
        $apps = GetTheApps::getUrl();

        return [
            'sections' => [
                [
                    'title' => __('Record'),
                    'rows' => [
                        ['icon' => 'mic', 'title' => __('Voice note'), 'help' => __('Record yourself now, in this browser'), 'url' => $record,
                            'reason' => __('Your role in this workspace can\'t add recordings.')],
                        ['icon' => 'phone', 'title' => __('Record calls and meetings'), 'help' => __('WhatsApp and phone calls on Android; Meet, Zoom and Teams on a computer'),
                            'url' => null, 'reason' => __('In the phone and computer apps'), 'link' => $apps, 'linkLabel' => __('Get the apps')],
                    ],
                ],
                ...(AssistSessions::canAccess() ? [[
                    'title' => __('During a call'),
                    'hub' => $this->hub(),
                    'rows' => [
                        ['icon' => 'headset', 'title' => AssistName::t('Call Assistant sessions'), 'help' => __('Past sessions, reports and practice'), 'url' => AssistSessions::getUrl(), 'reason' => null],
                        ['icon' => 'file', 'title' => __('Preps'), 'help' => __('Get ready for a meeting or an interview'), 'url' => AssistPreps::canAccess() ? AssistPreps::getUrl() : null, 'reason' => null],
                    ],
                ]] : []),
                [
                    'title' => __('Tools'),
                    'rows' => [
                        ['icon' => 'globe', 'title' => __('Live Translate'), 'help' => __('Games and videos, translated on screen'), 'url' => null, 'reason' => __('In the Android app')],
                        ['icon' => 'mic', 'title' => __('Dictation'), 'help' => __('Speak instead of typing, in any app'), 'url' => null, 'reason' => __('In the phone and computer apps')],
                        ['icon' => 'captions', 'title' => __('Captions'), 'help' => __('Live words of a call on screen'), 'url' => null, 'reason' => __('In the phone and computer apps')],
                    ],
                ],
            ],
        ];
    }

    /** A choice or a More type: its Get ready, on a draft prep of that kind (AssistPreps::draftFor). */
    public function getReady(string $kind): void
    {
        $type = self::KINDS[$kind]['type'] ?? null;
        $prep = is_string($type) ? AssistPreps::draftFor($type) : null;
        abort_unless($prep instanceof AssistPrep, 403);
        $this->redirect(AssistPrepPage::getUrl(['prep' => $prep->id]));
    }

    /**
     * The hub's part of the page (the apps' Hub.tsx).
     *
     * @return array{line: string, how: string, can: bool, choices: list<array<string, mixed>>, more: list<array<string, mixed>>, apps: string}
     */
    private function hub(): array
    {
        $kind = fn (string $key): array => ['key' => $key, 'name' => __(AssistRecords::MEETING_TYPES[self::KINDS[$key]['type'] ?? ''] ?? 'Practice'),
            'line' => __(self::KINDS[$key]['line']), 'icon' => self::KINDS[$key]['icon'], 'here' => self::KINDS[$key]['type'] !== null];

        return [
            'line' => AssistName::t('Get ready for an interview or a client call. Get help while you talk, on a private card hidden from screen share.'),
            'how' => AssistName::t('How Call Assistant works'),
            'can' => ! ConsoleAccess::readOnly(),
            'choices' => array_map($kind, self::MAIN_KINDS),
            'more' => array_map($kind, self::MORE_KINDS),
            'apps' => GetTheApps::getUrl(),
        ];
    }
}
