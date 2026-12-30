<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\InterfaceFlag;
use App\Models\User;
use App\Support\CallSoundOnSite;
use App\Support\FlagScope;
use Illuminate\Support\Facades\Schema;
use Laravel\Pennant\Feature;

/**
 * The interface flags (since 2.0.0-a, docs/API.md "Interface flags" and, since 2.0.0-g, "The design switch"): the
 * redesigned screens and Call Assistant, off by default (since 2.0.0-be the ON_BY_DEFAULT ones start on). Since 2.0.0-g
 * each flag has an availability (off: the admin's lists only; opt_in: whoever chose the new design, and the lists;
 * everyone) and each person a design choice (classic, v2 or none), decided in decide()'s order. The super admin turns
 * one on for everyone, for a share of accounts (the same accounts every time), for a workspace or for a person (Admin →
 * Interface flags). A person's "Switch back to classic" turns every ui_v2.* flag off for them; live_assist is not a
 * screen and stays as it is. Decided with Laravel Pennant (in memory, per request); the rules are the interface_flags
 * rows. A row for a flag not listed here is ignored.
 */
final class InterfaceFlags
{
    /** The redesigned screens, in the contract's order. */
    public const UI_V2 = [
        'ui_v2.shell', 'ui_v2.home', 'ui_v2.library', 'ui_v2.recording_controls', 'ui_v2.after_call', 'ui_v2.live',
        'ui_v2.ask', 'ui_v2.settings', 'ui_v2.setup_health', 'ui_v2.admin', 'ui_v2.website',
    ];

    public const LIVE_ASSIST = 'live_assist';

    /**
     * Since 2.0.0-r (docs/PLAN_V2_1_POLISH.md): v2.1's switches, where a quick way back may be needed. Like live_assist
     * they are not the design: off (the admin's lists only) or everyone, never opt-in, and the person's design choice
     * does not change them.
     */
    public const V21 = ['v21_aftercall_notify', 'v21_aftercall_card', 'v21_panel_flyout', 'v21_zoom', 'v21_preview_pane', 'v21_win_titlebar', 'v21_urdu'];

    /** Since 2.0.0-w (B5): the person's call rules on the server. Off (the admin's lists) or everyone, like V21. */
    public const CALL_RULES = 'call_rules';

    /**
     * Since 2.0.0-au (plan CA-C1): screen help in the Call Assistant, until every app ships it. Off (the admin's lists)
     * or everyone, like V21. The console's meter shows the looks only while it is on.
     */
    public const CA_SCREEN_HELP = 'ca_screen_help';

    /**
     * Since 2.0.0-av (plan CA-A1, D1): the assistant's new name, "Call Assistant", where people see it ("Live Assist"
     * without it; App\Support\AssistName). Off (the admin's lists) or everyone, like V21. The public website says the
     * new name only once it is on for everyone.
     */
    public const CA_NAMES = 'ca_names';

    /**
     * Since 2.0.0-aw (plan CA-A10, V23-15): the Call Assistant's counts in the plan comparisons (Get ready, Go deeper,
     * screen looks, Best model, project folder). Off (the admin's lists) or everyone, like V21: the console's plan
     * page shows them to the people it is on for; /pricing only once it is on for everyone. The counts themselves
     * apply either way.
     */
    public const CA_TIERS = 'ca_tiers';

    /**
     * Since 2.0.0-bd: the Call Assistant's switches the apps read and the server never served, so they could only be
     * off: screen help's project folder (CA-C4), the "Record?" prompt's second look (CA-A6), every window private in
     * calls with its own toggle (CA-A4/A5), the card v2 (CA-A2) and the Assistant page's three choices (CA-B1/B2). Off
     * (the admin's lists) or everyone, like V21; the apps decide what each changes.
     */
    public const CA_APPS = ['ca_project_folder', 'ca_mic_prompt_v2', 'ca_privacy_v2', 'ca_card_v2', 'ca_prep_v2'];

    /**
     * Since 2.0.0-bb (V23-33, docs/API_ASSIST.md 1.10.5): Show on my phone, the person's phone following their running
     * Call Assistant session read-only. Off (the admin's lists) or everyone, like V21. While it is off for the person,
     * the desktop offers no Show on my phone and `POST /api/assist/companion` answers 404.
     */
    public const CA_PHONE_VIEW = 'ca_phone_view';

    /**
     * Since 2.0.0-be: the desktop on Windows 10 records Their voice (the other side of the call) from the speaker or
     * headphones the call app plays on, not only from the default one. Off (the admin's lists) or everyone, like V21,
     * but on until the admin says otherwise (ON_BY_DEFAULT), as the desktop reads it when it is missing: turning it
     * off is the way back if the fix misbehaves. Not a Call Assistant flag, and the design choice does not change it.
     */
    public const AUD_WIN10_FOLLOW = 'aud_win10_follow';

    /**
     * Since 2.0.0-bq (SW-24): Export my data from the apps asks for a proof (POST /api/account/export), as deleting the
     * account does. Off (the admin's lists) or everyone, like V21: on for everyone once the apps that send the proof are
     * out, so today's apps can still export. A proof that is sent is checked either way. The apps need not read it.
     */
    public const EXPORT_PROOF = 'export_proof';

    /**
     * Since 2.0.0-cg: the person customizes the sidebar (hide, show, reorder, names under the icons, the phone's
     * bottom-bar tabs), kept on the server (SidebarLayout, GET and PUT /api/settings/sidebar). Off (the admin's lists)
     * or everyone, like V21, and off until the owner has tried it; while off its routes answer 404 and the sidebar is as
     * before.
     */
    public const SIDEBAR_CUSTOM = 'sidebar_custom';

    /**
     * Since 2.0.0-be: the flags on for everyone while they have no row, until the admin saves them otherwise. Every
     * other flag starts off.
     */
    public const ON_BY_DEFAULT = [self::AUD_WIN10_FOLLOW];

    /**
     * Since 2.0.0-bm: the desktop's windows in calls (the captions window and the Call Assistant card) small by default,
     * with S, M and L sizes. Off (the admin's lists) or everyone, like V21, and off until the admin turns it on: off is
     * today's windows, unchanged. The design choice does not change it.
     */
    public const UI_COMPACT_FLOATING = 'ui_compact_floating';

    /**
     * Since 2.0.0-cc: request links take a message with voice notes, screenshots and files, sent as one submission.
     * Off (the admin's lists) or everyone, like V21, and off until the admin turns it on; decided for the link's maker,
     * and the design choice does not change it.
     */
    public const REQUEST_MESSAGES = 'request_messages';

    /**
     * Since 2.0.0-cf: a list's rows like a chat app's (the desktop first; the console and the phone read it later): no
     * hover buttons or box, one arrow under the time and a right-click opening one menu kept inside the window, the
     * row's state drawn on it, and selection mode. Off (the admin's lists) or everyone, like V21, and off until the admin
     * turns it on: off is today's rows, unchanged. The design choice does not change it.
     */
    public const ROW_MENU_V2 = 'row_menu_v2';

    /**
     * Since 2.0.0-cj (proposed in 2.0.0-cd): the redesigned Projects: the sidebar's project list with each project's
     * newest items, the All projects page, a project's page and the New project dialog, in the apps and the console. Off
     * (the admin's lists) or everyone, like V21, and off until the admin turns it on: off is today's Projects, unchanged.
     * The design choice does not change it. The rest of 2.0.0-cd (icon, colour, description, Overview) lands with its
     * server part; until then the new Projects draws each project's initials on a colour picked from its name.
     */
    public const PROJECTS_V2 = 'projects_v2';

    /**
     * Since 2.0.0-ce: labels v2 (docs/API.md "Labels v2"): the suggested labels and Restore default labels, the label
     * editor with an icon and more colours, names of at most 30 characters, at most 100 labels, and Undo after a
     * delete from any device. Off (the admin's lists) or everyone, like V21, and off until the admin turns it on: off,
     * lists work as since 2.0.0-m. New accounts get the default labels at sign-up once it is on for everyone. The design
     * choice does not change it.
     */
    public const LABELS_V2 = 'labels_v2';

    /**
     * Card payments (Freemius, the merchant of record): the console's "Pay by card" on an upgrade request's Pay step and
     * the checkout behind it. Off (the admin's lists) or everyone, like V21, and off until the admin turns it on; the
     * design choice does not change it. Only the server reads it: it is not in `ui_flags` (SERVER_ONLY), so the apps'
     * payload stays as it is.
     */
    public const CARD_PAYMENTS = 'card_payments';

    /**
     * Madad, the help during calls that is being built: nine switches, one for each part (LABELS says what each turns
     * on). Each is off (the admin's lists) or everyone, like V21, and off until the admin turns it on; the design choice
     * does not change it. They are not in names() (SERVER_ONLY), so the apps' payload stays as it is; the ones an app
     * may know (MADAD_TOLD) are told to a person's app only while they are on for that person.
     */
    public const GT_CAPTIONS = 'gt_captions';

    public const GT_DOUBT = 'gt_doubt';

    public const GT_VOICE = 'gt_voice';

    public const GT_READ_ONLY = 'gt_read_only';

    public const MD_WINDOW = 'md_window';

    public const MD_EAR2 = 'md_ear2';

    /** The second ear also hears our user's lines without a number or a name (App\Services\Madad\CallRights, `ear2_me`). */
    public const MD_EAR2_ME = 'md_ear2_me';

    /** A model translates every finished line of a call, not only a doubtful one (App\Services\Madad\EveryLine). */
    public const MD_EVERY_LINE = 'md_every_line';

    public const MD_CHECK = 'md_check';

    public const MD_PEOPLE = 'md_people';

    public const MD_AGREED = 'md_agreed';

    /** The page after a call that the other person reads and answers (App\Services\Madad\PageSwitch). */
    public const MD_PAGE = 'md_page';

    /** The agreement both sides sign, made from such a page (App\Services\Madad\Signing\SignSwitch). It needs md_page too. */
    public const MD_SIGN = 'md_sign';

    /** Madad's care for numbers on the whole server (App\Services\NumberChecks): only "everyone" turns it on. */
    public const GT_NUMBERS = 'gt_numbers';

    /**
     * The people of the trial: for them a check that is off by its number (App\Services\Madad\CheckSwitches) shows its cards,
     * each with the word "test". Nobody but the admin's lists (LISTS_ONLY).
     */
    public const MADAD_TRIAL = 'madad_trial';

    /**
     * The flags that are on for the workspaces and the people of the admin's lists, and for nobody else: "everyone" and a share
     * of the accounts are neither saved nor read.
     */
    public const LISTS_ONLY = [self::MADAD_TRIAL];

    /** The flags outside names(): the admin page lists them, `ui_flags` (for()) leaves them out, but for MADAD_TOLD while on. */
    public const SERVER_ONLY = [
        self::CARD_PAYMENTS, self::GT_CAPTIONS, self::GT_DOUBT, self::GT_VOICE, self::GT_READ_ONLY,
        self::MD_WINDOW, self::MD_EAR2, self::MD_CHECK, self::MD_PEOPLE, self::MD_AGREED, self::MD_PAGE, self::MD_SIGN, self::GT_NUMBERS,
        self::MD_EAR2_ME, self::MD_EVERY_LINE, self::MADAD_TRIAL,
    ];

    /**
     * Madad's switches that an app may know. `ui_flags` has one of them only as `true`: while Madad's door is open
     * (MADAD_OPEN) and the switch is on for the person who asks. In every other answer its name is not there at all.
     * With MD_WINDOW the computer app records a call only after everybody's yes. For GT_DOUBT, GT_VOICE and MD_AGREED no
     * app does anything yet. The second ear, every line, the signing and the trial's list stay with the server and the relay.
     */
    public const MADAD_TOLD = [
        self::GT_CAPTIONS, self::GT_DOUBT, self::GT_VOICE, self::GT_READ_ONLY,
        self::MD_WINDOW, self::MD_CHECK, self::MD_PEOPLE, self::MD_AGREED, self::MD_PAGE,
    ];

    /** The nine console flags: "the new design" a person can try, and what `ui_design.current` reads. */
    public const CONSOLE = [
        'ui_v2.shell', 'ui_v2.home', 'ui_v2.library', 'ui_v2.recording_controls', 'ui_v2.after_call', 'ui_v2.live',
        'ui_v2.ask', 'ui_v2.settings', 'ui_v2.setup_health',
    ];

    /** Since 2.0.0-g: who a flag is open to. live_assist has no opt_in. */
    public const AVAILABILITIES = ['off', 'opt_in', 'everyone'];

    /** A person's own design choice (null: never chose). */
    public const DESIGNS = ['classic', 'v2'];

    /** What each flag turns on, for the admin page. */
    public const LABELS = [
        'ui_v2.shell' => 'New frame: navigation, header, search',
        'ui_v2.home' => 'New Home',
        'ui_v2.library' => 'New Library',
        'ui_v2.recording_controls' => 'New recording controls',
        'ui_v2.after_call' => 'New after-call screen',
        'ui_v2.live' => 'New live captions and translate screens',
        'ui_v2.ask' => 'New Ask',
        'ui_v2.settings' => 'New Settings',
        'ui_v2.setup_health' => 'New setup and health checks',
        'ui_v2.admin' => 'New admin panel',
        'ui_v2.website' => 'New website',
        'live_assist' => 'Call Assistant',
        'v21_aftercall_notify' => 'v2.1 phone: the after-call notification (Transcribe, Delete)',
        'v21_aftercall_card' => 'v2.1 desktop: the small after-call card',
        'v21_panel_flyout' => 'v2.1: the panel opens over the page under 1200 px',
        'v21_zoom' => 'v2.1 desktop and web: zoom in Settings › Appearance',
        'v21_preview_pane' => 'v2.1 desktop and web: the Library\'s preview pane',
        // Since 2.0.0-s.
        'v21_win_titlebar' => 'v2.1 desktop on Windows: the custom title row',
        // Since 2.0.0-v (an addition, no new letter).
        'v21_urdu' => 'v2.1 desktop: the app in the account\'s language (Urdu)',
        // Since 2.0.0-w.
        'call_rules' => 'Call rules: After each call and the rules per contact and app, kept for the whole account',
        // Since 2.0.0-au.
        'ca_screen_help' => 'Call Assistant: screen help (pictures of one window), and its looks on the meter',
        // Since 2.0.0-av.
        'ca_names' => 'Call Assistant: the new name in the apps and the console (the website once it is on for everyone)',
        // Since 2.0.0-aw.
        'ca_tiers' => 'Call Assistant: Get ready, Go deeper, screen looks and models in the plan comparisons (Pricing once it is on for everyone)',
        // Since 2.0.0-bd.
        'ca_project_folder' => 'Call Assistant desktop: screen help can read the call\'s project folder (on plans that include it)',
        'ca_mic_prompt_v2' => 'Desktop: the "Record?" prompt\'s second look, which names the app or website using the microphone',
        'ca_privacy_v2' => 'Desktop and phone: every window of the app private in calls by default, each with its own Show in screen shares switch',
        'ca_card_v2' => 'Call Assistant desktop and phone: the card v2, Natural first, with fewer buttons',
        'ca_prep_v2' => 'Call Assistant desktop: the Assistant page with three equal choices and Get ready\'s new result',
        // Since 2.0.0-bb.
        'ca_phone_view' => 'Call Assistant: Show on my phone (the phone follows the running session, read-only)',
        // Since 2.0.0-be (in Urdu too, lang/ur.json).
        'aud_win10_follow' => 'Desktop on Windows 10: Their voice recorded from the speaker or headphones the call app plays on (on by default)',
        // Since 2.0.0-bm (in Urdu too, lang/ur.json).
        'ui_compact_floating' => 'Desktop: the windows shown in calls (captions and the Call Assistant card) small by default, in sizes S, M and L',
        // Since 2.0.0-cf (in Urdu too, lang/ur.json).
        'row_menu_v2' => 'Desktop: rows with one menu (an arrow and a right-click), kept inside the window, and selection mode',
        // Since 2.0.0-cj (in Urdu too, lang/ur.json).
        'projects_v2' => 'Apps and console: the redesigned Projects (the sidebar list, All projects, the project page and the New project dialog)',
        // Since 2.0.0-ce (in Urdu too, lang/ur.json).
        'labels_v2' => 'Labels: suggested labels, the label editor with icons and more colours, at most 100 labels, and Undo after a delete',
        // Since 2.0.0-bq.
        'export_proof' => 'Apps: Export my data asks for the password or a code first (on after the app release that sends it)',
        // Since 2.0.0-cc (in Urdu too, lang/ur.json).
        'request_messages' => 'Request links: the sender writes a message, records voice notes and adds screenshots and files, sent together',
        // Since 2.0.0-cg.
        'sidebar_custom' => 'Apps and console: hide, show and reorder the sidebar\'s items and choose the phone\'s bottom-bar tabs, kept for the person',
        // Card payments (in Urdu too, lang/ur.json).
        'card_payments' => 'Console: Pay by card on an upgrade request, through Freemius (the server only; the apps never read it)',
        // Madad, the help during calls (the server only for now).
        'gt_captions' => 'Madad: translated captions in calls (Pro, Business and the trial; the plan feature shows only while this is on)',
        'gt_doubt' => 'Madad: a red line under words it is not sure about; it listens again and, if still not sure, gives a question to ask',
        'gt_voice' => 'Madad: the translation, or a suggested sentence, read aloud in the user\'s own headphones, never into the call',
        'gt_read_only' => 'Madad: the choice "Read only, keep nothing" at the start of a call: no recording, text or session is kept after it',
        'md_window' => 'Madad: the new call window',
        'md_ear2' => 'Madad: a second engine also hears every finished line, to catch wrong amounts, dates and names',
        'md_ear2_me' => 'Madad: the second engine also hears every line of the user\'s own side, not only the ones with a number or a name. The privacy page says so from the moment the second engine is on for anybody',
        'md_every_line' => 'Madad: an AI model translates every finished line of a call, not only a line in doubt. Which one is a setting of the server, and it is asked only while the privacy page names its company',
        'md_check' => 'Madad: Check (warnings with their proof) and What to say, in a strip in the call window',
        'md_people' => 'Madad: People & projects, a file for each person, company or project with its facts and their proof',
        'md_agreed' => 'Madad: an agreement read back for both sides to say yes, then a card and a page where the other side confirms it',
        'md_page' => 'Madad: a page after a call that the other person opens with a link, reads, and answers with yes, no or a change',
        'md_sign' => 'Madad: an agreement made from a confirmed page, which both sides sign. Keep it off until a lawyer has read its sentences. It also needs the page after a call',
        'gt_numbers' => 'Madad: numbers, dates and names in summaries, Ask and reports are checked against the recording and marked (verify) when nobody said them',
        'madad_trial' => 'Madad: the people of the trial. They also get the warnings that are not good enough for customers yet, each with the word "test"',
    ];

    /** @var array<string, InterfaceFlag>|null */
    private ?array $rules = null;

    /** @return list<string> every flag the apps read (`ui_flags`), in the contract's order */
    public static function names(): array
    {
        return [...self::UI_V2, self::LIVE_ASSIST, ...self::V21, self::CALL_RULES, self::CA_SCREEN_HELP, self::CA_NAMES, self::CA_TIERS, ...self::CA_APPS, self::CA_PHONE_VIEW,
            self::AUD_WIN10_FOLLOW, self::UI_COMPACT_FLOATING, self::EXPORT_PROOF, self::REQUEST_MESSAGES, self::ROW_MENU_V2, self::SIDEBAR_CUSTOM, self::PROJECTS_V2, self::LABELS_V2];
    }

    /** @return list<string> every flag: the apps' ones (names()), then the ones only the server reads (SERVER_ONLY) */
    public static function all(): array
    {
        return [...self::names(), ...self::SERVER_ONLY];
    }

    /** What [$flag] is while it has no row (since 2.0.0-be): everyone for ON_BY_DEFAULT, else off. */
    public static function defaultAvailability(string $flag): string
    {
        return in_array($flag, self::ON_BY_DEFAULT, true) ? 'everyone' : 'off';
    }

    /** Whether [$flag] can be opt-in: only the design's ui_v2.* flags; live_assist and the v21 flags are off or everyone. */
    public static function hasOptIn(string $flag): bool
    {
        return in_array($flag, self::UI_V2, true);
    }

    /** Defines every flag with Pennant; called once at boot. */
    public static function define(): void
    {
        foreach (self::all() as $name) {
            Feature::define($name, fn (FlagScope $scope): bool => app(self::class)->decide($name, $scope));
        }
    }

    /**
     * Every flag's answer for [$user] in [$workspaceId] (their current workspace when null), as `ui_flags` gives it: the
     * apps' own (names()), then those of Madad's that are on for this person now (MADAD_TOLD). `gt_numbers` is one switch
     * for the whole server and has nothing to do with the door (NumberChecks), so it is told while it is on for everyone.
     *
     * @return array<string, bool>
     */
    public function for(User $user, ?int $workspaceId = null): array
    {
        $scope = self::scope($user, $workspaceId);
        $answers = [];
        foreach (self::names() as $name) {
            $answers[$name] = Feature::for($scope)->active($name);
        }
        if (config('madad.open') === true) {
            foreach (self::MADAD_TOLD as $name) {
                if (Feature::for($scope)->active($name)) {
                    $answers[$name] = true;
                }
            }
        }
        if (NumberChecks::on()) {
            $answers[self::GT_NUMBERS] = true;
        }

        return $answers;
    }

    public function active(string $flag, User $user, ?int $workspaceId = null): bool
    {
        return in_array($flag, self::all(), true) && Feature::for(self::scope($user, $workspaceId))->active($flag);
    }

    /** Whether any ui_v2.* flag is on for [$user], classic aside: the "Switch back to classic" shows only then. */
    public function anyUiV2(User $user, ?int $workspaceId = null): bool
    {
        $choice = self::choiceOf($user);
        $scope = new FlagScope((int) $user->id, $workspaceId ?? $user->current_workspace_id, false, $choice === 'classic' ? null : $choice);
        foreach (self::UI_V2 as $name) {
            if (Feature::for($scope)->active($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rule of one flag, for [$scope] (contract 2.0.0-g), the first that applies: the person chose classic → off;
     * no row yet → the flag's default (off, but ON_BY_DEFAULT on, since 2.0.0-be); on for everyone → on; the person
     * chose v2 and the flag is opt-in → on; the admin's lists → on; else off.
     */
    public function decide(string $flag, FlagScope $scope): bool
    {
        $design = in_array($flag, self::UI_V2, true);
        if ($design && $scope->classic) {
            return false;
        }
        $rule = $this->rules()[$flag] ?? null;
        if ($rule === null) {
            return self::defaultAvailability($flag) === 'everyone';
        }
        $availability = self::availabilityOf($rule);
        $listsOnly = in_array($flag, self::LISTS_ONLY, true);
        if ($availability === 'everyone' && ! $listsOnly) {
            return true;
        }
        if ($design && $availability === 'opt_in' && $scope->design === 'v2') {
            return true;
        }

        return in_array($scope->userId, array_map('intval', $rule->user_ids ?? []), true)
            || ($scope->workspaceId !== null && in_array($scope->workspaceId, array_map('intval', $rule->workspace_ids ?? []), true))
            || (! $listsOnly && self::bucket($flag, $scope->userId) < max(0, min(100, $rule->percent)));
    }

    /**
     * A row's availability. Null (a row not filled by the 2.0.0-g migration, or made without it) reads as before
     * 2.0.0-g: everyone when its "everyone" is on, else off. Only the ui_v2.* flags have opt_in (hasOptIn).
     */
    public static function availabilityOf(InterfaceFlag $rule): string
    {
        $availability = in_array($rule->availability ?? null, self::AVAILABILITIES, true) ? $rule->availability : ($rule->everyone ? 'everyone' : 'off');
        if ($rule->everyone) {
            return 'everyone';
        }

        return $availability === 'opt_in' && ! self::hasOptIn($rule->flag) ? 'off' : $availability;
    }

    /** The account's place, 0–99, for one flag: the same every time, and not the same accounts for every flag. */
    public static function bucket(string $flag, int $userId): int
    {
        return (int) (crc32($flag.':'.$userId) % 100);
    }

    /**
     * Saves who [$flag] is on for; an unknown flag is ignored. [$availability] null keeps the flag's own (2.0.0-a callers):
     * `$everyone` true is "everyone", false leaves an opt_in as it is.
     *
     * @param  array<int|string>  $workspaceIds
     * @param  array<int|string>  $userIds
     */
    public function set(string $flag, bool $everyone, int $percent, array $workspaceIds, array $userIds, ?string $availability = null): void
    {
        if (! in_array($flag, self::all(), true)) {
            return;
        }
        if ($availability === null || ! in_array($availability, self::AVAILABILITIES, true)) {
            $current = isset($this->rules()[$flag]) ? self::availabilityOf($this->rules()[$flag]) : self::defaultAvailability($flag);
            $availability = $everyone ? 'everyone' : ($current === 'everyone' ? 'off' : $current);
        }
        if ($availability === 'opt_in' && ! self::hasOptIn($flag)) {
            $availability = 'off';
        }
        if (in_array($flag, self::LISTS_ONLY, true)) {
            [$availability, $percent] = ['off', 0];
        }
        $said = CallSoundOnSite::shown();
        InterfaceFlag::query()->updateOrCreate(['flag' => $flag], [
            'everyone' => $availability === 'everyone',
            'availability' => $availability,
            'percent' => max(0, min(100, $percent)),
            'workspace_ids' => array_values(array_unique(array_map('intval', $workspaceIds))),
            'user_ids' => array_values(array_unique(array_map('intval', $userIds))),
        ]);
        $this->forget();
        // The privacy page follows three of these switches: the day it changed is kept with the change.
        CallSoundOnSite::remember($said);
    }

    /** Sets [$user]'s "Switch back to classic" (2.0.0-a): true is the design "classic", false no choice. */
    public function setClassic(User $user, bool $classic): void
    {
        $this->setDesign($user, $classic ? 'classic' : null);
    }

    /** Sets [$user]'s own design choice (since 2.0.0-g); ui_classic is kept equal to "classic". */
    public function setDesign(User $user, ?string $design): void
    {
        $design = in_array($design, self::DESIGNS, true) ? $design : null;
        $user->forceFill(['ui_design' => $design, 'ui_classic' => $design === 'classic'])->save();
        $this->forget();
    }

    /**
     * `ui_design` (contract 2.0.0-g): the person's choice, the design they see now, and which of the two switches to show.
     *
     * @return array{choice: string|null, current: string, can_try: bool, can_switch_back: bool}
     */
    public function design(User $user, ?int $workspaceId = null): array
    {
        $workspaceId ??= $user->current_workspace_id;
        $current = $this->anyConsole(self::scope($user, $workspaceId)) ? 'v2' : 'classic';
        $wouldTry = $this->anyConsole(new FlagScope((int) $user->id, $workspaceId, false, 'v2'));

        return [
            'choice' => self::choiceOf($user),
            'current' => $current,
            'can_try' => $current === 'classic' && $wouldTry,
            'can_switch_back' => $current === 'v2',
        ];
    }

    private function anyConsole(FlagScope $scope): bool
    {
        foreach (self::CONSOLE as $name) {
            if (Feature::for($scope)->active($name)) {
                return true;
            }
        }

        return false;
    }

    private static function choiceOf(User $user): ?string
    {
        $design = $user->ui_design ?? null;
        if (in_array($design, self::DESIGNS, true)) {
            return $design;
        }

        return $user->ui_classic ? 'classic' : null;
    }

    /** @return array<string, InterfaceFlag> the saved rules, by flag */
    public function rules(): array
    {
        if ($this->rules === null) {
            $this->rules = Schema::hasTable('interface_flags')
                ? InterfaceFlag::query()->whereIn('flag', self::all())->get()->keyBy('flag')->all()
                : [];
        }

        return $this->rules;
    }

    /** Whether [$flag] is on for everyone (the public website, whose visitors are not signed in, follows only this). */
    public function forEveryone(string $flag): bool
    {
        $rule = in_array($flag, self::LISTS_ONLY, true) ? null : $this->rules()[$flag] ?? null;

        return $rule !== null ? (bool) $rule->everyone : self::defaultAvailability($flag) === 'everyone';
    }

    /** Drops what this request already decided, after a change. */
    public function forget(): void
    {
        $this->rules = null;
        Feature::purge();
        Feature::flushCache();
    }

    private static function scope(User $user, ?int $workspaceId): FlagScope
    {
        $choice = self::choiceOf($user);

        return new FlagScope((int) $user->id, $workspaceId ?? $user->current_workspace_id, $choice === 'classic', $choice);
    }
}
