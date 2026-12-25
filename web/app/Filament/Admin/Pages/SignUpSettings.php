<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Models\Plan;
use App\Rules\EmailDomain;
use App\Services\Accounts\EmailCodes;
use App\Services\Accounts\EmailGate;
use App\Services\Accounts\SignUp;
use App\Services\Accounts\Turnstile;
use App\Services\AuditLog;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\StudentOffer;
use App\Services\Entitlements\Trials;
use App\Services\SettingsRepository;
use App\Services\Staff\StaffAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Admin panel → Sign-up (since v1.6, P2.7): who may make an account (on, off, invite only), the allowed email domains,
 * new accounts a day from one network, the anti-bot check, the plan new accounts get, since PR-H06 the free trial, and
 * the payment instructions people read after "Request upgrade". Since v1.6 the one page for these values (Settings no longer repeats them).
 *
 * @property-read Schema $form
 */
class SignUpSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::UserPlus;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Sign-up';

    protected static ?string $slug = 'sign-up';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return StaffAccess::can('settings.manage');
    }

    public function mount(SettingsRepository $settings, SignUp $signUp): void
    {
        $this->form->fill([
            'mode' => $signUp->mode(),
            'allowed_domains' => EmailGate::cleanDomains((array) ($settings->get('signup.allowed_domains') ?? [])),
            'per_ip_day' => app(EmailCodes::class)->signUpsPerIpDay(),
            'default_plan' => Plan::defaultPlan()->id,
            'payment_instructions' => $settings->get('upgrade.payment_instructions'),
            // Shown off while it cannot run (no keys), whatever the switch says.
            'turnstile' => app(Turnstile::class)->active(),
            'trial' => app(Trials::class)->on(),
            'trials_per_ip_day' => app(Trials::class)->perIpDay(),
            'student_domains' => app(StudentOffer::class)->extraDomains(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Who can sign up')->schema([
                Select::make('mode')->label('Sign-up')->options(SignUp::SETTING_LABELS)->selectablePlaceholder(false)->required()->helperText(SignUp::SETTING_HELP),
                // One that is no domain is an error: left out, it could leave the list empty, and then any address may sign up.
                TagsInput::make('allowed_domains')->label('Allowed email domains')->placeholder('company.com')->nestedRecursiveRule(new EmailDomain)
                    ->helperText('Empty: any address (throwaway ones never). Otherwise only addresses at these domains may sign up.'),
                TextInput::make('per_ip_day')->label('New accounts a day from one network')->integer()->minValue(1)->maxValue(1000)->required()
                    ->helperText('Email and Google sign-ups alike. A network is an IPv4 address, or an IPv6 address\'s /64.'),
                // Since v1.6: the anti-bot check on and off; on works once its keys are saved. Request links' message pages
                // (since 2.0.0-cc) use the same check, so while it is off the page says so.
                Toggle::make('turnstile')->label('Anti-bot check (Cloudflare Turnstile)')
                    ->disabled(fn (): bool => ! app(Turnstile::class)->configured())
                    ->helperText(fn (): string => match (true) {
                        ! app(Turnstile::class)->configured() => 'Off until its keys are saved under API Credentials → Turnstile; then the anti-bot check can be switched on here. Until then the web sign-up page and request links\' message pages ask for no anti-bot check.',
                        app(Turnstile::class)->active() => 'On: new accounts on the web sign-up page, and people sending through a request link\'s message page, pass the anti-bot check first.',
                        default => 'Off: the web sign-up page and request links\' message pages ask for no anti-bot check, so a script can sign up and send to request links at will.',
                    }),
            ]),
            Section::make('New accounts')->schema([
                Select::make('default_plan')->label('Plan new accounts get')->required()->selectablePlaceholder(false)
                    ->options(fn (): array => Plan::query()->whereNull('archived_at')->orderBy('sort_order')->orderBy('id')->pluck('name', 'id')->all())
                    ->helperText('Also the plan a workspace goes back to when its plan ends.'),
                // Since PR-H06: the free trial, once per person (their email address and Google account).
                Toggle::make('trial')->label(fn (): string => 'Free '.(Trials::plan()->name ?? 'Pro').' trial for '.Trials::days().' days')
                    ->helperText('New accounts get it at sign-up, with no payment. Once per person: an email address or Google account that had one gets no second trial. While the anti-bot check is on, only a sign-up that passed it, or came through Google, gets the trial; one made with no answer (a script, or an app that sends none) starts on the plan above. When it ends, the account is on the plan above again and keeps its recordings.'),
                // Since the pre-launch audit: trials a day from one network, whatever the check.
                TextInput::make('trials_per_ip_day')->label('Free trials a day from one network')->integer()->minValue(1)->maxValue(1000)->required()
                    ->helperText('After that many trials started from one network in a day, new accounts from it start on the plan above.'),
                // Since PR-H06: the student offer's university addresses beyond .edu, .edu.XX and .ac.XX.
                TagsInput::make('student_domains')->label('More university email domains')->placeholder('university.example')
                    ->helperText(fn (): string => 'The student offer ('.StudentOffer::percent().'% off '.(StudentOffer::plan()->name ?? 'Pro').') takes addresses in the known academic zones (.edu, .edu.pk, .ac.uk, .ac.jp and others). Add a university whose addresses end otherwise; its subdomains count too.'),
                Textarea::make('payment_instructions')->label('Payment instructions')->rows(5)->maxLength(2000)
                    ->placeholder('Bank: … · Account name: … · Account number: … · Reference: your email')
                    ->helperText('Shown after someone presses "Request upgrade", with "We\'ll activate it once confirmed".'),
            ]),
            // "Confirm it's you" before the save (ConfirmItsYou): shown until this browser gave the proof in 10 minutes.
            ConfirmItsYou::field(),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save')->submit('save')])]),
        ]);
    }

    public function save(SettingsRepository $settings): void
    {
        abort_unless(StaffAccess::can('settings.manage'), 403);
        $data = $this->form->getState();
        ConfirmItsYou::confirm($data, $this->form);
        unset($data['proof']);
        $mode = isset(SignUp::MODES[$data['mode'] ?? '']) ? (string) $data['mode'] : SignUp::NOBODY;
        $text = trim((string) ($data['payment_instructions'] ?? ''));
        $settings->setMany([
            'signup.mode' => $mode,
            'signup.allowed_domains' => EmailGate::cleanDomains((array) ($data['allowed_domains'] ?? [])),
            'signup.per_ip_day' => max(1, min(1000, (int) ($data['per_ip_day'] ?? EmailCodes::DEFAULT_SIGN_UPS_PER_IP_DAY))),
            'upgrade.payment_instructions' => $text !== '' ? $text : null,
        ]);
        $settings->set(Trials::SETTING, (bool) ($data['trial'] ?? false));
        $settings->set(Trials::PER_IP_SETTING, max(1, min(1000, (int) ($data['trials_per_ip_day'] ?? Trials::DEFAULT_PER_IP_DAY))));
        $settings->set(StudentOffer::DOMAINS_SETTING, EmailGate::cleanDomains((array) ($data['student_domains'] ?? [])));
        // The switch is kept only once the keys are there (the field is disabled, and so not sent, without them).
        if (app(Turnstile::class)->configured() && array_key_exists('turnstile', $data)) {
            $settings->set(Turnstile::SETTING, (bool) $data['turnstile']);
        }
        $plan = Plan::query()->whereNull('archived_at')->find((int) ($data['default_plan'] ?? 0));
        if ($plan instanceof Plan && ! $plan->is_default) {
            Plan::query()->where('is_default', true)->update(['is_default' => false]);
            $plan->forceFill(['is_default' => true])->save();
            app(Entitlements::class)->forget();
        }
        app(AuditLog::class)->record('settings_changed', (int) auth()->id(), null, 'Sign-up settings changed');
        Notification::make()->title('Saved')->success()->send();
    }
}
