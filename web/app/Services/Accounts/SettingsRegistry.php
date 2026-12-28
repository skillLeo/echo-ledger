<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Filament\Support\ConsoleV2;
use App\Services\BrowserNotifications;
use App\Support\AssistName;

/**
 * Every setting of the console's Settings (since v1.7), in the order the pages show them: one entry per row, and one
 * per page the root list opens. The pages render their rows from these entries, and Settings search reads them, so a
 * row and its search result never drift apart (SettingsIndexTest checks both ways).
 *
 * An entry: `id`, `title`, `page` (the Settings page it lives on, the address /app/settings/{page}), `section` (the
 * root header it sits under), `kind` (page, switch, choice, segmented, action, link, info, list, help), `description`,
 * `options` (labels, searchable for choice and segmented), `aliases` (titles searched but never shown), `keywords`,
 * `ru` (Roman Urdu), `ur` (Urdu), `requires` (what makes it available; see SettingsContext), `resettable`, `default`.
 * A help entry carries `answer` and `target` (the setting it opens).
 */
final class SettingsRegistry
{
    /** The root sections in their order, and the pages under each. */
    public const SECTIONS = [
        // Since the parity work: the account's own part of the apps' Calls & meetings, while call rules are on.
        'Recording' => ['calls'],
        'Transcription' => ['language', 'transcription-key'],
        'App' => ['appearance', 'notifications', 'storage', 'labels', 'shortcuts'],
        'Account' => ['profile', 'plan', 'security', 'devices', 'workspace', 'privacy'],
        'Support' => ['help'],
    ];

    /** Page slug => the id of its root row. */
    public const PAGES = [
        'calls' => 'calls',
        'language' => 'transcription.language',
        'transcription-key' => 'key',
        'appearance' => 'appearance',
        'notifications' => 'notifications',
        'storage' => 'storage',
        'labels' => 'labels',
        'shortcuts' => 'shortcuts',
        'profile' => 'profile',
        'plan' => 'plan',
        'security' => 'security',
        'devices' => 'devices',
        'workspace' => 'workspace',
        'privacy' => 'privacy',
        'help' => 'help',
    ];

    /** Shortcut queries: a query equal to a key lists these ids first (the available ones). */
    public const PINS = [
        'pro' => ['plan.upgrade'], 'business' => ['plan.upgrade'], 'premium' => ['plan.upgrade'], 'price' => ['plan.upgrade'], 'upgrade' => ['plan.upgrade'],
        'package' => ['plan'], 'plan' => ['plan'],
        'payment' => ['plan.payment_details'],
        '2fa' => ['security.two_step'], 'otp' => ['security.two_step'],
        'color' => ['appearance.wallpaper', 'appearance.theme'], 'colour' => ['appearance.wallpaper', 'appearance.theme'], 'rang' => ['appearance.wallpaper', 'appearance.theme'],
    ];

    /** @var list<string> */
    public const LANGUAGES = ['Automatic', 'English', 'Urdu', 'Arabic', 'French', 'German', 'Spanish', 'Italian', 'Portuguese', 'Dutch', 'Turkish', 'Russian'];

    /**
     * @return list<array<string, mixed>>
     */
    public static function entries(): array
    {
        $e = static fn (string $id, string $title, ?string $page, string $kind, array $more = []): array => [
            'id' => $id, 'title' => $title, 'page' => $page, 'kind' => $kind, 'section' => null, 'description' => '', 'options' => [],
            'aliases' => [], 'keywords' => [], 'ru' => [], 'ur' => [], 'requires' => [], 'resettable' => false, 'default' => null, ...$more,
        ];

        $list = [
            // Recording: the account's After each call, When to ask, Short calls and call rules (the apps' settingsRegistry.ts
            // ids), while the person's call_rules flag is on; the apps' own per-device rows aren't here.
            $e('calls', 'Calls & meetings', 'calls', 'page', ['section' => 'Recording', 'requires' => ['call_rules' => true],
                'keywords' => ['call recording', 'auto record', 'meeting', 'whatsapp call', 'call'], 'ru' => ['call', 'kol', 'call record', 'mulaqat'], 'ur' => ['کال', 'ریکارڈنگ', 'میٹنگ']]),
            $e('calls.after', 'After each call', 'calls', 'choice', ['requires' => ['call_rules' => true], 'resettable' => true, 'default' => 'ask',
                'aliases' => ['After a call', 'Auto-record calls'], 'options' => ['Ask me', 'Transcribe every call', 'Save audio only', "Don't record calls"],
                'keywords' => ['save', 'save audio', 'audio only', 'transcribe', 'delete', 'ask before saving', 'card after the call', "don't record", 'automatic', 'record calls', 'auto record'],
                'ru' => ['baad mein', 'save karo', 'khud record'], 'ur' => ['ہر کال کے بعد', 'کال کے بعد', 'خودکار ریکارڈ']]),
            $e('calls.ask_when', 'When to ask', 'calls', 'choice', ['requires' => ['call_rules' => true], 'resettable' => true, 'default' => 'after',
                'options' => ['After the call (recommended)', 'At the start of the call'], 'keywords' => ['ask at the start', 'banner', 'start of the call', 'after the call'],
                'ru' => ['kab poochen'], 'ur' => ['کب پوچھیں']]),
            $e('calls.short_calls', "Don't keep short calls", 'calls', 'switch', ['requires' => ['call_rules' => true], 'resettable' => true, 'default' => true,
                'keywords' => ['short calls', 'skip', 'minimum length', 'missed calls'], 'ru' => ['chhoti call'], 'ur' => ['مختصر کال']]),
            $e('calls.rules', 'Call rules', 'calls', 'list', ['requires' => ['call_rules' => true],
                'keywords' => ['rule', 'contact', 'per app', "don't record", 'always transcribe'], 'ru' => ['call ke qawaid'], 'ur' => ['کال کے قواعد']]),
            $e('calls.offers_reset', 'Show these offers again', 'calls', 'action', ['requires' => ['call_rules' => true],
                'keywords' => ['offer', 'always for', 'turned down', 'declined', 'ask again'], 'ru' => ['dobara poochen'], 'ur' => ['پیشکشیں دوبارہ']]),

            // Transcription
            $e('transcription.language', 'Language', 'language', 'choice', ['section' => 'Transcription', 'aliases' => ['Transcription language'],
                'description' => 'The language your recordings are transcribed in.', 'options' => self::LANGUAGES,
                'keywords' => ['language', 'roman urdu', 'english', 'urdu'], 'ru' => ['zuban', 'zaban', 'boli', 'angrezi', 'arabi', 'roman'],
                'ur' => ['زبان', 'اردو', 'انگریزی'], 'resettable' => true, 'default' => '']),
            $e('key', 'Transcription key', 'transcription-key', 'page', ['section' => 'Transcription', 'requires' => ['free_or_key' => true],
                'keywords' => ['groq', 'api key', 'own key', 'whisper', 'free transcription'], 'ru' => ['chabi', 'key'], 'ur' => ['چابی']]),
            $e('key.saved', 'Your Groq key', 'transcription-key', 'info', ['requires' => ['free_or_key' => true, 'key' => true], 'keywords' => ['saved key']]),
            $e('key.remove', 'Remove key', 'transcription-key', 'action', ['requires' => ['free_or_key' => true, 'key' => true], 'keywords' => ['delete key']]),

            // App
            $e('appearance', 'Appearance', 'appearance', 'page', ['section' => 'App', 'keywords' => ['look', 'display', 'theme'], 'ru' => ['shakal', 'rang'], 'ur' => ['ظاہری شکل']]),
            $e('appearance.theme', 'Theme', 'appearance', 'segmented', ['options' => ['System', 'Light', 'Dark'], 'resettable' => true, 'default' => 'system',
                'keywords' => ['dark mode', 'night mode', 'light mode', 'black'], 'ru' => ['raat', 'andhera', 'roshni', 'kala'], 'ur' => ['ڈارک', 'تھیم']]),
            $e('appearance.sidebar', 'Sidebar style', 'appearance', 'segmented', ['options' => ['Light', 'Dark', 'Soft grey'], 'resettable' => true, 'default' => 'light',
                'keywords' => ['sidebar colour', 'menu']]),
            $e('appearance.density', 'Density', 'appearance', 'segmented', ['options' => ['Comfortable', 'Compact'], 'resettable' => true, 'default' => 'comfortable',
                'keywords' => ['spacing', 'compact', 'dense']]),
            // The apps' setting (settingsRegistry.ts), for the new frame's rail.
            $e('appearance.compact_rail', 'Compact rail (icons only)', 'appearance', 'switch', ['requires' => ['v2_frame' => true, 'sidebar' => false], 'resettable' => true, 'default' => false,
                'description' => 'The rail shows its icons without their names. Point at an icon to see its name.',
                'keywords' => ['rail', 'icons only', 'hide names', 'hide labels', 'labels', 'compact', 'smaller'], 'ru' => ['sirf icons', 'naam chhupao'], 'ur' => ['صرف آئیکن']]),
            // Since 2.0.0-cg, the person's own sidebar (sidebar_custom), as the apps' settingsRegistry.ts has it.
            $e('appearance.sidebar_items', 'Sidebar items', 'appearance', 'list', ['requires' => ['v2_frame' => true, 'sidebar' => true],
                'description' => 'The order of the sidebar\'s items, and which are shown.',
                'keywords' => ['customize sidebar', 'reorder sidebar', 'hide sidebar items', 'show sidebar items', 'move', 'order', 'rail'], 'ru' => ['sidebar tarteeb'], 'ur' => ['سائیڈ بار']]),
            $e('appearance.sidebar_names', 'Show names under icons', 'appearance', 'switch', ['requires' => ['v2_frame' => true, 'sidebar' => true],
                'description' => 'Off: the sidebar shows its icons only. Point at an icon to see its name.',
                'keywords' => ['icons only', 'hide names', 'labels', 'compact rail'], 'ru' => ['sirf icons'], 'ur' => ['صرف آئیکن']]),
            $e('appearance.sidebar_customize', 'Customize on the sidebar', 'appearance', 'action', ['requires' => ['v2_frame' => true, 'sidebar' => true],
                'description' => 'Drag and hide items right on the sidebar, or right-click the sidebar.', 'keywords' => ['customize sidebar', 'drag', 'edit sidebar']]),
            $e('appearance.sidebar_reset', 'Reset the sidebar', 'appearance', 'action', ['requires' => ['v2_frame' => true, 'sidebar' => true],
                'description' => 'The original order, with every item shown.', 'keywords' => ['reset sidebar', 'default sidebar', 'original order', 'show all'], 'ur' => ['ری سیٹ']]),
            $e('appearance.clock', 'Times', 'appearance', 'segmented', ['options' => ['12-hour', '24-hour'], 'resettable' => true, 'default' => '12h',
                'keywords' => ['clock', 'time format', 'am pm'], 'ru' => ['waqt', 'ghanta'], 'ur' => ['وقت']]),
            $e('appearance.library_view', 'Library view', 'appearance', 'segmented', ['options' => ['List', 'Table'], 'resettable' => true, 'default' => 'list',
                'keywords' => ['table', 'list', 'layout']]),
            // Since 2.0.0-g: the design switch both ways (shown while the other design is open to this person).
            $e('appearance.design', 'Try the new design', 'appearance', 'action', ['aliases' => ['Switch back to classic'],
                'keywords' => ['new design', 'classic', 'old design', 'redesign', 'new look']]),
            $e('notifications', 'Notifications', 'notifications', 'page', ['section' => 'App', 'keywords' => ['alerts', 'push', 'notification', 'email', 'emails'],
                'ru' => ['ittila', 'ittilaat', 'alert', 'ghanti'], 'ur' => ['اطلاع', 'اطلاعات']]),
            // Since PARITY 95, as the apps' Notifications: the browser's own notifications while the console is open.
            $e('notifications.enabled', 'Show notifications', 'notifications', 'switch', ['resettable' => true, 'default' => false,
                'description' => 'In this browser, while the console is open.',
                'keywords' => ['browser notifications', 'desktop notifications', 'push', 'turn off notifications', 'mute', 'silence', 'alerts'], 'ru' => ['band karo'], 'ur' => ['اطلاعات']]),
            $e('notifications.sounds', 'Play sounds', 'notifications', 'switch', ['resettable' => true, 'default' => true,
                'keywords' => ['sound', 'silent', 'chime'], 'ru' => ['awaz'], 'ur' => ['آواز']]),
            $e('notifications.quiet', 'Quiet hours', 'notifications', 'switch', ['resettable' => true, 'default' => false,
                'keywords' => ['do not disturb', 'dnd', 'night', 'sleep', 'silent'], 'ru' => ['khamosh', 'neend', 'raat'], 'ur' => ['خاموش']]),
            $e('notifications.quiet_from', 'Quiet hours from', 'notifications', 'choice', ['resettable' => true, 'default' => '22:00', 'keywords' => ['start time']]),
            $e('notifications.quiet_to', 'Quiet hours to', 'notifications', 'choice', ['resettable' => true, 'default' => '07:00', 'keywords' => ['end time']]),
        ];
        foreach (BrowserNotifications::KINDS as $key => [$title, $description]) {
            $list[] = $e('notifications.kind.'.$key, $title, 'notifications', 'switch', ['section' => 'Notify me about', 'resettable' => true, 'default' => true,
                'description' => $description, 'keywords' => ['notify', 'browser notifications']]);
        }
        $list[] = $e('notifications.test', 'Send a test notification', 'notifications', 'action', ['keywords' => ['test', 'browser notification']]);
        foreach (EmailPreferences::CATEGORIES as $key => $category) {
            $list[] = $e('notifications.email.'.$key, $category['label'], 'notifications', 'switch', [
                'keywords' => ['email', 'mail'], 'ru' => ['email'], 'ur' => ['ای میل'], 'resettable' => true, 'default' => $category['default']]);
        }
        $list = [...$list,
            $e('notifications.email.account', 'Account & security', 'notifications', 'info', [
                'keywords' => ['email', 'mail', 'sign in alert'], 'ru' => ['email'], 'ur' => ['ای میل']]),
            $e('notifications.email.plan_payments', 'Plan & payments', 'notifications', 'info', [
                'keywords' => ['email', 'mail', 'receipt email'], 'ru' => ['email'], 'ur' => ['ای میل']]),

            $e('storage', 'Storage', 'storage', 'page', ['section' => 'App', 'keywords' => ['space', 'storage', 'disk', 'full', 'gb'], 'ru' => ['jagah', 'memory'], 'ur' => ['جگہ', 'اسٹوریج']]),
            // STO-C: the page in WhatsApp's order: what is used and by what, the plan, extra storage, Free up space, how
            // long recordings are kept, and what the apps do when storage is full.
            $e('storage.used', 'Your storage', 'storage', 'info', ['keywords' => ['used space', 'quota', 'audio', 'screen moments', 'files', "what's using space"]]),
            $e('storage.plan', 'Plan', 'storage', 'info', ['keywords' => ['change plan', 'storage plan']]),
            $e('storage.extra', 'Extra storage', 'storage', 'action', ['keywords' => ['add-on', 'addon', 'add-ons', 'get more storage', 'buy storage', 'more space'],
                'ru' => ['zyada jagah', 'aur jagah'], 'ur' => ['اضافی', 'مزید']]),
            $e('storage.free_up', 'Free up space', 'storage', 'action', ['keywords' => ['free up', 'clean up', 'clear space', 'delete old audio', 'empty trash'],
                'ru' => ['jagah khali', 'safai'], 'ur' => ['خالی'], 'requires' => ['own_content' => true]]),
            // STO-A: the person's own retention and what it deletes, the same on every device.
            $e('storage.retention', 'Keep recordings for', 'storage', 'choice', ['aliases' => ['Recordings kept'],
                'options' => ['7 days', '14 days', '30 days', '60 days', '90 days', 'Custom…', 'Never delete'],
                'keywords' => ['retention', 'auto delete', 'how long', 'days', 'delete old recordings', 'never delete'], 'ru' => ['kitne din', 'purani recording'], 'ur' => ['ریکارڈنگز کتنے دن رکھیں']]),
            $e('storage.retention_scope', 'What to delete', 'storage', 'choice', ['options' => ['Audio only', 'Everything'],
                'keywords' => ['audio only', 'keep transcripts', 'delete audio'], 'ru' => ['sirf audio'], 'ur' => ['کیا حذف ہو', 'صرف آڈیو']]),
            $e('storage.bin', 'Trash', 'storage', 'info', ['aliases' => ['Bin', 'Recently deleted'], 'keywords' => ['trash', 'deleted', 'restore', 'recently deleted'], 'ru' => ['kachra', 'mitaya hua']]),
            $e('storage.when_full', 'When storage is full', 'storage', 'info', ['keywords' => ['full', 'kept on phone', 'kept on computer', 'offline', 'safety net']]),
            // labels_v2 (contract 2.0.0-ce): the person's labels with their colours and counts, and the suggested ones.
            $e('labels', 'Labels', 'labels', 'page', ['section' => 'App', 'requires' => ['labels_v2' => true],
                'description' => "Your labels' names, colours and icons, and the suggested ones.",
                'keywords' => ['label', 'tags', 'tag', 'lists', 'colours', 'icons', 'suggested labels', 'default labels', 'restore default labels'],
                'ru' => ['label', 'labels'], 'ur' => ['لیبل', 'لیبلز']]),
            $e('shortcuts', 'Keyboard shortcuts', 'shortcuts', 'page', ['section' => 'App', 'keywords' => ['hotkeys', 'keys', 'keyboard']]),

            // Account
            $e('profile', 'Profile', 'profile', 'page', ['section' => 'Account', 'keywords' => ['name', 'email', 'account', 'me'], 'ru' => ['naam', 'mera account'], 'ur' => ['پروفائل', 'نام']]),
            $e('profile.name', 'Name', 'profile', 'action', ['keywords' => ['change name'], 'ru' => ['naam'], 'ur' => ['نام']]),
            $e('profile.email', 'Email', 'profile', 'action', ['keywords' => ['change email'], 'ru' => ['email'], 'ur' => ['ای میل']]),
            $e('profile.timezone', 'Time zone', 'profile', 'choice', ['keywords' => ['timezone', 'zone', 'time', 'clock'], 'ru' => ['waqt'], 'ur' => ['ٹائم زون', 'وقت']]),
            // BE-06 (contract 2.0.0-r §6): the apps' profile in the console. The month's use (PR-H02) is under Plan & billing.
            $e('profile.photo', 'Photo', 'profile', 'action', ['keywords' => ['picture', 'avatar', 'profile picture', 'photo'], 'ru' => ['tasveer', 'photo'], 'ur' => ['تصویر']]),
            $e('profile.color', 'Colour', 'profile', 'choice', ['requires' => ['v2' => true], 'keywords' => ['color', 'colour', 'initials', 'avatar colour'],
                'ru' => ['rang'], 'ur' => ['رنگ']]),
            $e('profile.language', 'Language', 'profile', 'segmented', ['requires' => ['v2_shell' => true], 'keywords' => ['language', 'urdu', 'english', 'app language'],
                'ru' => ['zuban', 'zaban', 'urdu', 'angrezi'], 'ur' => ['زبان', 'اردو', 'انگریزی']]),
            $e('profile.spoken_to_as', 'Man or woman', 'profile', 'segmented', ['requires' => ['madad' => true], 'keywords' => ['gender', 'arabic', 'urdu', 'translation'],
                'ru' => ['mard', 'aurat'], 'ur' => ['مرد', 'خاتون']]),
            $e('profile.workspace', 'Workspace', 'profile', 'info', ['keywords' => ['team', 'role'], 'ru' => ['team'], 'ur' => ['ٹیم'], 'requires' => ['team_member' => true]]),

            $e('plan', 'Plan & usage', 'plan', 'page', ['section' => 'Account', 'keywords' => ['plan', 'package', 'subscription', 'billing', 'usage', 'limits', 'minutes'],
                'ru' => ['package', 'pakage', 'plan', 'qeemat', 'keemat'], 'ur' => ['پلان', 'پیکج']]),
            $e('plan.current', 'Current plan', 'plan', 'info', ['keywords' => ['free', 'pro', 'business', 'my plan'], 'ru' => ['mera plan']]),
            $e('plan.upgrade', 'Upgrade', 'plan', 'action', ['requires' => ['can_upgrade' => true],
                'keywords' => ['upgrade', 'buy', 'premium', 'pro', 'business', 'price', 'pricing', 'subscribe'], 'ru' => ['khareedo', 'upgrade'], 'ur' => ['اپ گریڈ', 'خریدیں']]),
            $e('plan.change', 'Change plan', 'plan', 'action', ['requires' => ['can_change_plan' => true],
                'keywords' => ['downgrade', 'lower plan', 'cheaper plan', 'smaller plan', 'switch plan', 'move to free'], 'ru' => ['plan badlo', 'downgrade', 'sasta plan'], 'ur' => ['پلان تبدیل', 'چھوٹا پلان']]),
            // PR-H02: the month's minutes, the one meter for them (Profile has none).
            $e('plan.usage.minutes', 'Transcription minutes', 'plan', 'info', ['keywords' => ['minutes left', 'free minutes', 'this month', 'limit', 'usage', 'quota', 'meter'],
                'ru' => ['minute', 'had', 'kitne minute'], 'ur' => ['منٹ', 'باقی منٹ']]),
            // PR-C02: Call Assistant's minutes left this month, for a person who has Call Assistant; its name as the
            // ca_names flag says for the person (both names find it).
            $e('plan.usage.live_assist', AssistName::key('Call Assistant'), 'plan', 'info', ['requires' => ['live_assist' => true],
                'keywords' => ['call assistant minutes', 'live assist minutes', 'assist time', 'practice time', 'coach', 'interview'], 'ru' => ['call assistant', 'live assist', 'practice'], 'ur' => ['کال اسسٹنٹ', 'لائیو اسسٹ', 'مشق']]),
            // CA-A10: Screen help's looks left this month, while its flag is on for the person.
            $e('plan.usage.screen_help', 'Screen help', 'plan', 'info', ['requires' => ['ca_screen_help' => true],
                'keywords' => ['screen help', 'looks left', 'screen looks', 'pictures of a window'], 'ru' => ['screen'], 'ur' => ['اسکرین مدد']]),
            $e('plan.usage.storage', 'Storage', 'plan', 'info', ['keywords' => ['storage limit', 'gb'], 'ru' => ['jagah']]),
            $e('plan.usage.devices', 'Devices', 'plan', 'info', ['keywords' => ['device limit']]),
            $e('plan.usage.members', 'Team members', 'plan', 'info', ['keywords' => ['seats', 'people'], 'ru' => ['log'], 'requires' => ['seats' => true]]),
            // Since V23-15: the super admin tries Call Assistant as a plan (its models, counts and minutes).
            $e('plan.view_as', 'View as', 'plan', 'choice', ['section' => 'Call Assistant', 'requires' => ['super_admin' => true],
                'keywords' => ['view as plan', 'test plan', 'call assistant plan', 'tiers'], 'ru' => ['plan dekho'], 'ur' => ['بطور دیکھیں']]),
            $e('plan.compare', 'See every feature', 'plan', 'action', ['aliases' => ['Compare plans'], 'keywords' => ['features', 'difference', 'all features', "what's included"], 'ru' => ['farq'], 'ur' => ['موازنہ']]),
            $e('plan.promo', 'Promo code', 'plan', 'action', ['requires' => ['can_upgrade' => true],
                'keywords' => ['discount', 'coupon', 'voucher', 'offer'], 'ru' => ['discount', 'riayat', 'code'], 'ur' => ['رعایت', 'کوڈ']]),
            // Since PR-H06: the student price, with a university email confirmed by a link.
            $e('plan.student', 'Student offer', 'plan', 'action', ['requires' => ['student_offer' => true],
                'keywords' => ['student', 'university', 'college', 'edu', 'student price'], 'ru' => ['student', 'talib ilm', 'university'], 'ur' => ['طالب علم', 'یونیورسٹی']]),
            $e('plan.request', 'Upgrade request', 'plan', 'action', ['requires' => ['buyer' => true],
                'keywords' => ['request', 'pending', 'status', 'approval', 'waiting'], 'ru' => ['darkhwast', 'intezar'], 'ur' => ['درخواست']]),
            $e('plan.payment_details', 'Payment details', 'plan', 'action', ['requires' => ['buyer' => true],
                'keywords' => ['bank', 'iban', 'account number', 'raast', 'jazzcash', 'easypaisa', 'nayapay', 'sadapay', 'transfer', 'pay'],
                'ru' => ['bank', 'adaigi', 'paisay bhejo'], 'ur' => ['بینک', 'ادائیگی']]),
            $e('plan.receipt', 'Payment receipt', 'plan', 'action', ['requires' => ['buyer' => true],
                'keywords' => ['screenshot', 'proof', 'receipt', 'transaction id', 'tid', 'slip'], 'ru' => ['raseed', 'rasid', 'saboot', 'screenshot'], 'ur' => ['رسید', 'ثبوت']]),
            $e('plan.history', 'Payments', 'plan', 'list', ['requires' => ['buyer' => true], 'keywords' => ['history', 'past payments', 'invoice']]),

            $e('security', 'Sign-in & security', 'security', 'page', ['section' => 'Account', 'keywords' => ['security', 'sign in', 'login', 'password', '2fa'],
                'ru' => ['hifazat', 'login'], 'ur' => ['سیکیورٹی']]),
            $e('security.password', 'Password', 'security', 'action', ['keywords' => ['change password', 'reset password'], 'ru' => ['password badlo'], 'ur' => ['پاس ورڈ']]),
            $e('security.two_step', 'Two-step sign-in', 'security', 'action', ['keywords' => ['2fa', 'two factor', 'authenticator', 'otp', 'mfa', '2 step', 'two step', 'verification code']]),
            $e('security.recovery', 'Recovery codes', 'security', 'action', ['requires' => ['two_step' => true], 'keywords' => ['backup codes']]),
            $e('security.passkeys', 'Passkeys', 'security', 'list', ['requires' => ['full_console' => true], 'keywords' => ['passkey', 'fingerprint login', 'face', 'touch id']]),
            $e('security.google', 'Google sign-in', 'security', 'action', ['requires' => ['google' => true], 'keywords' => ['google', 'gmail', 'link google'], 'ru' => ['google']]),
            $e('security.browsers', 'Signed-in browsers', 'security', 'list', ['requires' => ['browsers' => true], 'keywords' => ['sessions', 'browsers', 'chrome']]),
            $e('security.activity', 'Sign-in activity', 'security', 'link', ['requires' => ['full_console' => true], 'keywords' => ['audit log', 'recent activity', 'history']]),
            $e('security.signout_all', 'Sign out everywhere', 'security', 'action', ['keywords' => ['log out all devices', 'logout everywhere'], 'ru' => ['sab se logout']]),

            $e('devices', 'Devices', 'devices', 'page', ['section' => 'Account', 'keywords' => ['phone', 'laptop', 'computer', 'paired', 'signed in'], 'ru' => ['mobile', 'laptop'], 'ur' => ['ڈیوائس']]),
            $e('devices.pair', 'Sign in a device', 'devices', 'action', ['keywords' => ['qr', 'pair', 'add device']]),
            $e('devices.item.reauth', 'Sign in again', 'devices', 'action', ['anchor' => 'devices', 'keywords' => ['expired device', 'reconnect', 'qr']]),
            $e('devices.item.forget', 'Remove from list', 'devices', 'action', ['anchor' => 'devices', 'keywords' => ['forget device', 'old device', 'signed out']]),
            // The feature's own name (D-129); the apps people connect from are search words only, never shown.
            $e('devices.connected', 'Ask an AI assistant', 'devices', 'info', ['aliases' => ['Connected apps'], 'keywords' => ['connected apps', 'ai', 'disconnect', 'chatgpt', 'claude']]),

            $e('workspace', 'Workspace', 'workspace', 'page', ['section' => 'Account', 'requires' => ['workspace_admin' => true],
                'keywords' => ['team', 'members', 'invite', 'roles'], 'ru' => ['team', 'log'], 'ur' => ['ٹیم']]),

            $e('privacy', 'Privacy & data', 'privacy', 'page', ['section' => 'Account', 'keywords' => ['privacy', 'data', 'gdpr'], 'ru' => ['raazdari'], 'ur' => ['رازداری']]),
            $e('privacy.consent', 'Recording consent', 'privacy', 'action', ['keywords' => ['consent', 'law', 'legal', 'permission to record'], 'ru' => ['ijazat', 'qanoon'], 'ur' => ['اجازت']]),
            $e('privacy.export', 'Export my data', 'privacy', 'action', ['keywords' => ['download my data', 'backup', 'zip'], 'ru' => ['data download'], 'ur' => ['ڈیٹا']]),
            $e('privacy.support_access', 'Support access', 'privacy', 'choice', ['options' => ['Off', '1 hour', '1 day', '7 days'], 'keywords' => ['let support look', 'help access']]),
            $e('privacy.cancel_deletion', 'Cancel deletion', 'privacy', 'action', ['requires' => ['deleting' => true], 'keywords' => ['keep my account', 'undo delete', 'stop deletion']]),
            $e('privacy.delete_account', 'Delete my account', 'privacy', 'action', ['requires' => ['deleting' => false],
                'keywords' => ['close account', 'remove account', 'delete account'], 'ru' => ['account khatam', 'account delete', 'hatao'], 'ur' => ['اکاؤنٹ ختم']]),

            // Support
            $e('help', 'Help', 'help', 'page', ['section' => 'Support', 'keywords' => ['support', 'help', 'problem', 'not working'], 'ru' => ['madad', 'masla'], 'ur' => ['مدد']]),
            $e('help.apps', 'Get the apps', 'help', 'link', ['keywords' => ['download', 'install', 'phone app', 'computer app', 'record']]),

            // The root's own row
            $e('signout', 'Sign out', null, 'action', ['keywords' => ['log out', 'logout', 'sign off', 'exit', 'unpair'], 'ru' => ['logout', 'bahar niklo'], 'ur' => ['لاگ آؤٹ']]),
        ];

        foreach (self::HELP as $id => [$question, $answer, $target, $requires]) {
            $list[] = $e($id, $question, 'help', 'help', ['description' => $answer, 'answer' => $answer, 'target' => $target, 'requires' => $requires]);
        }

        return $list;
    }

    /** @var array<string, array{0: string, 1: string, 2: string, 3: array<string, bool>}> help entries: question, answer, target, requires */
    public const HELP = [
        'help.article.pay' => ['How do I pay for Pro or Business?', 'Choose Upgrade, pick a plan and send the amount to the account shown (bank transfer or JazzCash). Then add a screenshot of the receipt.', 'plan.upgrade', ['buyer' => true]],
        'help.article.approval_time' => ['How long does approval take?', 'We check receipts every day. Most are done within a few hours.', 'plan.request', ['buyer' => true]],
        'help.article.receipt' => ['How do I send my payment screenshot?', 'Open Settings › Plan & usage, open your request and choose Add receipt.', 'plan.receipt', ['buyer' => true]],
        'help.article.free_key' => ['When do transcripts use my own Groq key?', 'On Free once this month\'s minutes are used up, and always on a plan without included transcription. Create a free key at console.groq.com and paste it in Settings › Transcription key. It takes about 2 minutes.', 'key', ['free_or_key' => true]],
        'help.article.minutes_reset' => ['When do my minutes reset?', "Your minutes reset on the 1st of each month. Unused minutes don't carry over.", 'plan.usage.minutes', []],
        'help.article.dark_mode' => ['How do I turn on dark mode?', 'Go to Settings › Appearance › Theme and choose Dark.', 'appearance.theme', []],
        'help.article.delete' => ['How do I delete my account?', 'Go to Settings › Privacy & data › Delete my account. We erase your recordings and data.', 'privacy.delete_account', []],
    ];

    /** @return array<string, array<string, mixed>> every entry by id */
    public static function byId(): array
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (self::entries() as $entry) {
                $map[(string) $entry['id']] = $entry;
            }
        }

        return $map;
    }

    /** The root section a page sits under ("App"), or null. */
    public static function sectionOf(?string $page): ?string
    {
        foreach (self::SECTIONS as $section => $pages) {
            if (in_array($page, $pages, true)) {
                return $section;
            }
        }

        return null;
    }

    /** The title of a page ("Appearance"), from its root row. */
    public static function pageTitle(string $page): string
    {
        $id = self::PAGES[$page] ?? null;

        return $id !== null && isset(self::byId()[$id]) ? self::titleOf(self::byId()[$id]) : $page;
    }

    /** UX-18: the entries the new console names otherwise (the account menu's words); classic keeps their titles. */
    public const V2_TITLES = ['plan' => 'Plan & billing'];

    /**
     * An entry's title as this console shows it: the new console's own name where it has one.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function titleOf(array $entry): string
    {
        $id = (string) ($entry['id'] ?? '');

        return isset(self::V2_TITLES[$id]) && ConsoleV2::any() ? self::V2_TITLES[$id] : (string) $entry['title'];
    }
}
