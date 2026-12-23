<?php

declare(strict_types=1);

namespace App\Filament\Auth\Settings;

use App\Enums\SourceApp;
use App\Exceptions\ApiError;
use App\Filament\Support\SettingsContext;
use App\Models\CallRule;
use App\Services\CallRules;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * Settings › Calls & meetings (the apps' page, desktop CallsV2.tsx): the account's After each call, When to ask and
 * Short calls, and its call rules for an app or a contact, kept on the server for every device of the account (contract
 * 2.0.0-w, CallRules) while the person's `call_rules` flag is on. The console records no call itself: the apps follow
 * these. A change is one version of the rules, so the apps read them again. The words are the apps' own; where theirs
 * say "on this computer", the console's say which app.
 */
trait ManagesCallsPage
{
    /** For a contact: the name being typed, and its choice. */
    public string $callRuleName = '';

    public string $callRuleNameAction = 'always_transcribe';

    /** For an app: which one, and its choice. */
    public string $callRuleApp = 'zoom';

    public string $callRuleAppAction = 'ask';

    /** "Show these offers again" was taken (it says Done). */
    public bool $callOffersDone = false;

    /** After each call: the four choices with their help lines, in the apps' order (callChoice.ts). */
    public const CALL_CHOICES = [
        'ask' => ['Ask me', 'A small card after each call.'],
        'always_transcribe' => ['Transcribe every call', 'No question.'],
        'always_audio' => ['Save audio only', 'No question. Transcribe later from the Library if you want.'],
        'off' => ["Don't record calls", 'Calls are not recorded. You can still record one from the pill or Record.'],
    ];

    /** When to ask, under Ask me. */
    public const CALL_ASK_WHEN = ['after' => 'After the call (recommended)', 'start' => 'At the start of the call'];

    /** A rule's four choices, in the contract's words (the same as After each call's). */
    public const CALL_ACTIONS = ['ask' => 'Ask me', 'always_transcribe' => 'Transcribe every call', 'always_audio' => 'Save audio only', 'dont_record' => "Don't record"];

    /** The apps a rule can be made for here, the desktop's call apps (callRules.ts RULE_SOURCES). */
    public const CALL_RULE_APPS = ['zoom', 'google_meet', 'microsoft_teams', 'slack', 'whatsapp'];

    /** What Reset to defaults puts back: Ask me, after the call, short calls not kept (the apps' ACCOUNT_DEFAULTS). */
    public const CALL_DEFAULTS = ['after_call' => 'ask', 'ask_when' => 'after_call', 'short_calls' => 'dont_keep'];

    /** @return array<string, mixed> what the page shows */
    public function callsData(): array
    {
        $calls = app(CallRules::class);
        $user = $this->account();
        $settings = $calls->settings($user);
        $rules = $calls->rules($user);

        return [
            'after' => $settings['after_call'] === 'dont_record' ? 'off' : ($settings['after_call'] ?? 'ask'),
            'askWhen' => $settings['ask_when'] === 'at_start' ? 'start' : 'after',
            'dontKeepShort' => $settings['short_calls'] !== 'keep',
            'seconds' => $settings['short_call_seconds'],
            'rules' => $rules->map(fn (CallRule $rule): array => [
                'id' => (string) $rule->id, 'kind' => (string) $rule->kind, 'subject' => self::callRuleSubject($rule), 'action' => (string) $rule->action,
                'line' => self::callRuleLine($rule), 'app' => $rule->kind === 'source' ? $rule->source_app : null,
            ])->values()->all(),
            'notes' => self::callStartNotes($rules, $settings['after_call']),
            'apps' => array_combine(self::CALL_RULE_APPS, array_map(fn (string $app): string => self::callAppName($app), self::CALL_RULE_APPS)),
        ];
    }

    /** After each call: one of CALL_CHOICES; Don't record calls is the account's `dont_record`. */
    public function setCallChoice(string $value): bool
    {
        if (! isset(self::CALL_CHOICES[$value])) {
            return false;
        }

        return $this->changeCalls(fn (CallRules $calls) => $calls->updateSettings($this->account(), ['after_call' => $value === 'off' ? 'dont_record' : $value]));
    }

    /** When to ask: after the call or at its start. */
    public function setCallAskWhen(string $value): bool
    {
        if (! isset(self::CALL_ASK_WHEN[$value])) {
            return false;
        }

        return $this->changeCalls(fn (CallRules $calls) => $calls->updateSettings($this->account(), ['ask_when' => $value === 'start' ? 'at_start' : 'after_call']));
    }

    /** Don't keep short calls, on or off. */
    public function setShortCalls(bool $dontKeep): bool
    {
        return $this->changeCalls(fn (CallRules $calls) => $calls->updateSettings($this->account(), ['short_calls' => $dontKeep ? 'dont_keep' : 'keep']));
    }

    /**
     * A rule's choice. A contact's Don't record asks first (decision 25), and is saved by that question's answer: false
     * here, so the list keeps the rule's choice until then.
     */
    public function setCallRuleAction(string $id, string $action): bool
    {
        if (! isset(self::CALL_ACTIONS[$action])) {
            return false;
        }
        $rule = CallRule::query()->where('user_id', $this->account()->id)->whereKey($id)->first();
        if ($rule === null || $rule->kind === 'group') {
            return false;
        }
        if ($rule->kind === 'contact' && $action === 'dont_record' && $rule->action !== 'dont_record') {
            $this->mountAction('dontRecordContact', ['id' => (string) $rule->id, 'name' => self::callRuleSubject($rule)]);

            return false;
        }

        return $this->changeCalls(fn (CallRules $calls) => $calls->update($this->account(), $id, ['action' => $action]));
    }

    public function removeCallRule(string $id): bool
    {
        return $this->changeCalls(fn (CallRules $calls) => $calls->delete($this->account(), $id));
    }

    /** For an app: one rule per app; a second one for the same app takes its place. */
    public function addAppCallRule(): bool
    {
        if (! in_array($this->callRuleApp, self::CALL_RULE_APPS, true) || ! isset(self::CALL_ACTIONS[$this->callRuleAppAction])) {
            return false;
        }

        return $this->changeCalls(fn (CallRules $calls) => $calls->save($this->account(), ['kind' => 'source', 'source_app' => $this->callRuleApp, 'action' => $this->callRuleAppAction]));
    }

    /** For a contact, by the name the call's window shows (the apps' cleanName); Don't record asks first. */
    public function addContactCallRule(): bool
    {
        $name = self::cleanCallName($this->callRuleName);
        if ($name === '' || ! isset(self::CALL_ACTIONS[$this->callRuleNameAction])) {
            return false;
        }
        if ($this->callRuleNameAction === 'dont_record') {
            $this->mountAction('dontRecordContact', ['name' => $name]);

            return false;
        }

        return $this->saveContactCallRule($name, $this->callRuleNameAction);
    }

    /** "Show these offers again": every "Always … for <name>?" turned down, on any device, may be offered again. */
    public function showCallOffersAgain(): bool
    {
        $this->callOffersDone = $this->changeCalls(fn (CallRules $calls) => $calls->forgetDeclined($this->account()));

        return $this->callOffersDone;
    }

    /** The question before a contact's rule becomes Don't record, in the apps' words, saying what happens honestly. */
    public function dontRecordContactAction(): Action
    {
        return Action::make('dontRecordContact')->requiresConfirmation()->modalIcon(null)->color('danger')
            ->modalHeading(fn (array $arguments): string => __("Don't record calls with :name?", ['name' => (string) ($arguments['name'] ?? '')]))
            ->modalDescription(fn (array $arguments): string => __('The recording stops and is deleted as soon as :name is known, on every call from now on.', ['name' => (string) ($arguments['name'] ?? '')]))
            ->modalSubmitActionLabel(__("Don't record"))
            ->action(function (array $arguments): void {
                $id = $arguments['id'] ?? null;
                if (is_string($id) && $id !== '') {
                    $this->changeCalls(fn (CallRules $calls) => $calls->update($this->account(), $id, ['action' => 'dont_record']));

                    return;
                }
                $this->saveContactCallRule(self::cleanCallName((string) ($arguments['name'] ?? '')), 'dont_record');
            });
    }

    /** Puts After each call, When to ask and Short calls back to the apps' defaults (Reset on the Calls page). */
    protected function resetCallSettings(): void
    {
        $this->changeCalls(fn (CallRules $calls) => $calls->updateSettings($this->account(), self::CALL_DEFAULTS));
    }

    private function saveContactCallRule(string $name, string $action): bool
    {
        if ($name === '') {
            return false;
        }
        $saved = $this->changeCalls(fn (CallRules $calls) => $calls->save($this->account(), ['kind' => 'contact', 'name' => $name, 'action' => $action]));
        if ($saved) {
            $this->callRuleName = '';
        }

        return $saved;
    }

    /** Runs one change of the account's call rules; a refusal (500 rules, a field) is said in a notice. */
    private function changeCalls(callable $change): bool
    {
        // As the apps' API (EnsureCallRules): nothing is saved while call rules are off for the person.
        if (! (SettingsContext::current()?->flag('call_rules') ?? false)) {
            return false;
        }
        try {
            $change(app(CallRules::class));
        } catch (ApiError $e) {
            Notification::make()->title(__($e->getMessage()))->danger()->send();

            return false;
        }
        $this->account()->refresh();
        SettingsContext::forget();

        return true;
    }

    /** What a rule is for, as its row says it: the contact's name (or number), a group set on the phone, or the app. */
    private static function callRuleSubject(CallRule $rule): string
    {
        return match ($rule->kind) {
            'contact' => trim((string) $rule->name) !== '' ? trim((string) $rule->name) : ($rule->number ?? __('A contact')),
            'group' => match ($rule->group_key) {
                'favourites' => __('Favourites'),
                'saved_contacts' => __('Saved contacts'),
                default => __('Unknown numbers'),
            },
            default => is_string($rule->source_app) ? self::callAppName($rule->source_app) : __('An app'),
        };
    }

    /**
     * The row's second line, only where its choice doesn't say it: a contact's Don't record (decision 25's honest
     * words) and a group's choice, which is set on the phone.
     */
    private static function callRuleLine(CallRule $rule): ?string
    {
        if ($rule->kind === 'group') {
            return __(self::CALL_ACTIONS[$rule->action] ?? 'Ask me').' · '.__('Set on the phone');
        }

        return $rule->kind === 'contact' && $rule->action === 'dont_record'
            ? __('Stops and deletes the recording as soon as :name is known', ['name' => self::callRuleSubject($rule)])
            : null;
    }

    /**
     * The computer app decides an app's or the default's Don't record when the call starts, before its caller is known
     * (docs/API.md 2.0.0-w): with a rule for a contact as well, the page says so, once per such app.
     *
     * @param  iterable<CallRule>  $rules
     * @return list<string>
     */
    private static function callStartNotes(iterable $rules, ?string $afterCall): array
    {
        $rules = collect($rules);
        if (! $rules->contains(fn (CallRule $r): bool => $r->kind === 'contact' && $r->action !== 'dont_record')) {
            return [];
        }
        $notes = $rules->filter(fn (CallRule $r): bool => $r->kind === 'source' && $r->action === 'dont_record' && is_string($r->source_app))
            ->map(fn (CallRule $r): string => __("In the computer app, :app's Don't record applies before the caller is known.", ['app' => self::callAppName((string) $r->source_app)]))
            ->values()->all();
        if ($afterCall === 'dont_record') {
            $notes[] = __("In the computer app, Don't record calls applies before the caller is known.");
        }

        return $notes;
    }

    private static function callAppName(string $app): string
    {
        $source = SourceApp::tryFrom($app);

        return $source !== null ? __($source->getLabel()) : $app;
    }

    /** Trimmed, each run of spaces one, the first 120 characters (as the apps and the server clean a name). */
    private static function cleanCallName(string $name): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 120);
    }
}
