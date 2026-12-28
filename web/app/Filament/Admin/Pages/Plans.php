<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Enums\SttProviderKey;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Admin\Support\OverridesForm;
use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\PrepLimits;
use App\Services\AuditLog;
use App\Services\CardPayments\Freemius;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Features;
use App\Services\Entitlements\PaymentDetails;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\SettingsRepository;
use App\Services\Staff\Customers;
use App\Services\Staff\StaffAccess;
use App\Stt\LanguageRouter;
use App\Support\Brand;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The server admin's plans (since v1.5, docs/API.md "Plans and features"): price (0 until billing comes), minutes per
 * month, storage, devices, retention days, seats, AI credits and features, and which workspace is on which plan.
 * An empty limit is no limit. PlanLimits enforces them.
 */
class Plans extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::RectangleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Plans';

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Plans';

    public static function canAccess(): bool
    {
        return StaffAccess::can('plans.view');
    }

    public function getSubheading(): ?string
    {
        return 'What each workspace may use. No billing yet: the prices are only shown. New sign-ups get the Free plan.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
            View::make('filament.admin.plans-matrix')->viewData(fn (): array => $this->matrix()),
        ]);
    }

    /**
     * Features × plans (since v1.6, P2.3): which plan grants which paid feature; the free ones are in every plan.
     *
     * @return array{plans: list<Plan>, features: array<string, string>, free: array<string, string>, canManage: bool}
     */
    private function matrix(): array
    {
        return [
            'plans' => Plan::query()->whereNull('archived_at')->orderBy('sort_order')->orderBy('id')->get()->all(),
            'features' => array_combine(Plan::FEATURES, array_map(fn (string $f): string => Plan::featureLabel($f), Plan::FEATURES)),
            'free' => collect(Features::all())->filter(fn (array $f): bool => $f['cost'] === Features::FREE)->map(fn (array $f): string => $f['name'])->all(),
            'canManage' => StaffAccess::can('plans.manage'),
        ];
    }

    /** "Confirm it's you" for a box of the matrix (ConfirmItsYou): after the proof, the box changes as clicked. */
    public function confirmItsYouAction(): Action
    {
        return Action::make('confirmItsYou')->modalHeading('Confirm it\'s you')->modalDescription(fn (): string => ConfirmItsYou::line())
            ->modalSubmitActionLabel('Continue')->modalWidth('md')
            ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
            ->schema([ConfirmItsYou::field()])
            ->action(function (array $data, Schema $schema, array $arguments): void {
                ConfirmItsYou::confirm($data, $schema);
                $this->toggleFeature((int) ($arguments['plan'] ?? 0), (string) ($arguments['feature'] ?? ''));
            });
    }

    /** One box of the matrix: [$feature] on or off in [$plan]. */
    public function toggleFeature(int $plan, string $feature): void
    {
        abort_unless(StaffAccess::can('plans.manage'), 403);
        abort_unless(in_array($feature, Plan::FEATURES, true), 404);
        if (! ConfirmItsYou::done()) {
            $this->mountAction('confirmItsYou', ['plan' => $plan, 'feature' => $feature]);

            return;
        }
        $record = Plan::query()->whereNull('archived_at')->findOrFail($plan);
        $features = $record->featureMap();
        $features[$feature] = ! $features[$feature];
        // The Call Assistant's features (since V23-15) and model tiers (CA-A10) stay as the plan has them.
        $kept = array_flip([...AssistPlans::FEATURES, ...array_values(AssistPlans::TIER_SWITCHES)]);
        $record->forceFill(['features' => [...array_intersect_key(is_array($record->features) ? $record->features : [], $kept), ...$features]])->save();
        app(Entitlements::class)->forget();
        app(AuditLog::class)->record('plan_changed', (int) auth()->id(), $record, Plan::featureLabel($feature).($features[$feature] ? ' added to ' : ' taken out of ')."the {$record->name} plan");
        Notification::make()->title(e(Plan::featureLabel($feature).($features[$feature] ? ' is in ' : ' is not in ').$record->name.' now'))->success()->send();
    }

    public function table(Table $table): Table
    {
        return $table
            // The customers' for the column; every one for Delete, which a plan with a test account on it must not offer.
            ->query(fn () => Plan::query()->withCount(['workspaces', 'workspaces as customers_count' => fn (Builder $q) => $q->where('is_test', false)]))
            ->filters([
                SelectFilter::make('shown')->label('Show')->options(['current' => 'Current plans', 'archived' => 'Archived', 'all' => 'All'])
                    ->default('current')->selectablePlaceholder(false)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? 'current') {
                        'archived' => $query->whereNotNull('archived_at'),
                        'all' => $query,
                        default => $query->whereNull('archived_at'),
                    }),
            ])
            ->defaultSort('id')
            ->columns([
                TextColumn::make('name')->description(fn (Plan $record): string => $record->key.($record->is_default ? ' · default for sign-ups' : '').($record->on_offer && ! $record->isArchived() ? ' · on offer' : '').($record->isArchived() ? ' · archived' : '')),
                TextColumn::make('badge')->label('Badge')->state(fn (Plan $record): string => $record->badgeText())->badge()
                    ->color(fn (Plan $record): array => Color::hex($record->colorOrDefault())),
                TextColumn::make('price_usd')->label('Price')->state(fn (Plan $record): string => $record->displayPrice()),
                TextColumn::make('monthly_minutes')->label('Minutes')->numeric()->placeholder('No limit'),
                TextColumn::make('storage_bytes')->label('Storage')->formatStateUsing(fn ($state): string => round((int) $state / 1024 ** 3, 1).' GB')->placeholder('Unlimited'),
                TextColumn::make('max_devices')->label('Devices')->placeholder('No limit'),
                TextColumn::make('retention_days')->label('Retention')->suffix(' days')->placeholder('No limit'),
                TextColumn::make('seats')->placeholder('No limit'),
                TextColumn::make('ai_credits_usd')->label('AI credits')->formatStateUsing(fn ($state): string => '$'.number_format((float) $state, 2))->placeholder('No limit'),
                TextColumn::make('features')->badge()->separator(',')
                    ->state(fn (Plan $record): array => array_keys(array_filter($record->featureMap())))
                    ->formatStateUsing(fn (string $state): string => Plan::featureLabel($state))
                    ->placeholder('None'),
                TextColumn::make('customers_count')->label('Workspaces')->numeric(),
            ])
            ->headerActions([
                // Since v1.7: the account customers pay into, shown with each upgrade request's reference and amount.
                Action::make('paymentDetails')->label('Payment details')->icon(Heroicon::OutlinedBuildingLibrary)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('settings.manage'))
                    ->modalDescription('The accounts customers pay into: by bank transfer and, when its number is set, JazzCash. The apps and the console show them with each request\'s reference code and amount. While all of it is empty they show the payment instructions text instead.')
                    ->fillForm(fn (): array => collect(PaymentDetails::FIELDS)->mapWithKeys(fn (string $key): array => [Str::after($key, 'payment.') => app(SettingsRepository::class)->get($key)])->all())
                    ->schema([
                        Grid::make(['default' => 2])->schema([
                            TextInput::make('bank')->label('Bank')->maxLength(80)->placeholder('Meezan Bank'),
                            TextInput::make('branch')->label('Branch')->maxLength(120)->placeholder('Main Branch (0001)'),
                            TextInput::make('account_title')->label('Account title')->maxLength(120)
                                ->helperText('Exactly as the bank shows it to the person paying.'),
                            TextInput::make('account_number')->label('Account number')->maxLength(34),
                        ]),
                        TextInput::make('iban')->label('IBAN')->maxLength(40)->placeholder('PK36SCBL0000001123456702')
                            ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                if (filled($value) && ! PaymentDetails::validIban((string) $value)) {
                                    $fail('Write a Pakistani IBAN: PK and 22 letters and digits (24 in all). Check it against the bank\'s letter.');
                                }
                            }),
                        // Since 2.0.0-bw: a JazzCash account next to the bank, on the Pay screens only once its number is set.
                        Section::make('JazzCash (optional)')->description('Leave it empty and customers see only the bank account.')->compact()->schema([
                            Grid::make(['default' => 2])->schema([
                                TextInput::make('jazzcash_title')->label('Account name')->maxLength(120)
                                    ->requiredWith('jazzcash_number')->validationMessages(['required_with' => 'Write the name JazzCash shows for this number.'])
                                    ->helperText('Exactly as JazzCash shows it to the person paying.'),
                                TextInput::make('jazzcash_number')->label('JazzCash number')->maxLength(20)->placeholder('0300 1234567')
                                    ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                        if (filled($value) && PaymentDetails::normalizeJazzCash((string) $value) === null) {
                                            $fail('Write a JazzCash mobile number: 03 and 9 more digits (11 in all).');
                                        }
                                    }),
                            ]),
                        ]),
                        Textarea::make('note')->label('Note for the customer (optional)')->rows(2)->maxLength(500)
                            ->placeholder("Put {reference} in the transfer's note.")
                            ->helperText('{reference} becomes the request\'s code, e.g. EL-7K2Q9M. Empty: "Put EL-… in the transfer\'s note."'),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $settings = app(SettingsRepository::class);
                        $before = (string) $settings->get('payment.iban');
                        $jazzBefore = (string) $settings->get('payment.jazzcash_number');
                        $values = [];
                        foreach (PaymentDetails::FIELDS as $key) {
                            $value = trim((string) ($data[Str::after($key, 'payment.')] ?? ''));
                            if ($key === 'payment.iban' && $value !== '') {
                                $value = PaymentDetails::normalizeIban($value);
                            }
                            if ($key === 'payment.jazzcash_number' && $value !== '') {
                                $value = (string) PaymentDetails::normalizeJazzCash($value);
                            }
                            $values[$key] = $value !== '' ? $value : null;
                        }
                        $settings->setMany($values);
                        $mask = fn (?string $v): ?string => filled($v) ? '••••'.substr((string) $v, -4) : null;
                        app(AuditLog::class)->record('payment_details_changed', (int) auth()->id(), null, 'Payment details changed',
                            ['account_title' => $values['payment.account_title'], 'iban_before' => $mask($before), 'iban_after' => $mask($values['payment.iban']),
                                'jazzcash_title' => $values['payment.jazzcash_title'], 'jazzcash_before' => $mask($jazzBefore), 'jazzcash_after' => $mask($values['payment.jazzcash_number'])]);
                        Notification::make()->title('Payment details saved')->success()->send();
                    }),
                // Since v1.6: what people read after "Request upgrade" (bank or JazzCash details, what to write).
                Action::make('paymentInstructions')->label('Payment instructions')->icon(Heroicon::OutlinedBanknotes)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('settings.manage'))
                    ->modalDescription('Shown after someone presses "Request upgrade", in the apps and the console, with "We\'ll activate it once confirmed". Since v1.7 only while Payment details are empty.')
                    ->fillForm(fn (): array => ['text' => app(SettingsRepository::class)->get('upgrade.payment_instructions')])
                    ->schema([Textarea::make('text')->label('Payment instructions')->rows(6)->maxLength(2000)
                        ->placeholder('Bank: … · Account name: … · Account number: … · Reference: your email'),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $text = trim((string) ($data['text'] ?? ''));
                        app(SettingsRepository::class)->set('upgrade.payment_instructions', $text !== '' ? $text : null);
                        app(AuditLog::class)->record('settings_changed', (int) auth()->id(), null, 'Payment instructions changed');
                        Notification::make()->title('Payment instructions saved')->success()->send();
                    }),
                // Card payments (Freemius): the test mode and each paid plan's Freemius plan ID. The keys are on API Credentials.
                Action::make('cardPayments')->label('Card payments')->icon(Heroicon::OutlinedCreditCard)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('settings.manage'))->modalSubmitActionLabel('Save')
                    ->modalDescription('Pay by card through Freemius, shown only to the people the card_payments interface flag is on for, once the product ID and keys are saved on API Credentials. A plan with no Freemius plan ID is paid by bank transfer only.')
                    ->fillForm(fn (): array => ['sandbox' => app(Freemius::class)->sandbox(), 'plan_ids' => app(Freemius::class)->planIds()])
                    ->schema(fn (): array => [
                        Toggle::make('sandbox')->label('Test mode (Freemius sandbox)')
                            ->helperText('On: checkout links open Freemius\'s sandbox, for test payments. Turn it off before customers pay.'),
                        Section::make('Freemius plan IDs')->description('The number of each plan in Freemius (Plans in the Freemius Developer Dashboard). Digits only. Empty: no card button for that plan.')
                            ->columns(2)->schema(self::cardPlanFields()),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $ids = [];
                        foreach (self::paidPlans() as $plan) {
                            $id = Freemius::id($data['plan_ids'][$plan->key] ?? null);
                            if ($id === null) {
                                continue;
                            }
                            if (in_array($id, $ids, true)) {
                                $field = $schema->getComponent('plan_ids.'.$plan->key);
                                throw ValidationException::withMessages([($field instanceof TextInput ? $field->getStatePath() : 'plan_ids') => 'Another plan has this Freemius plan ID. Each plan needs its own.']);
                            }
                            $ids[$plan->key] = $id;
                        }
                        $sandbox = ($data['sandbox'] ?? false) === true;
                        // Turned off (or off with no time noted yet): test checkout links made until now may still be paid
                        // (Freemius::testModeRecent()). The time goes in first.
                        $values = [];
                        if (! $sandbox && (app(Freemius::class)->sandbox() || ! is_string(app(SettingsRepository::class)->get(Freemius::SANDBOX_OFF_SETTING)))) {
                            $values[Freemius::SANDBOX_OFF_SETTING] = now()->toIso8601String();
                        }
                        app(SettingsRepository::class)->setMany([...$values, Freemius::SANDBOX_SETTING => $sandbox, Freemius::PLAN_IDS_SETTING => $ids]);
                        app(AuditLog::class)->record('settings_changed', (int) auth()->id(), null, 'Card payment settings changed',
                            ['sandbox' => $sandbox, 'plan_ids' => $ids]);
                        Notification::make()->title('Card payment settings saved')->success()->send();
                    }),
                // The suspend switch (since v1.6): signs the person in nowhere; their devices are refused on every call.
                Action::make('suspend')->label('Suspend or restore a person')->icon(Heroicon::OutlinedNoSymbol)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('customers.manage'))
                    ->modalDescription('A suspended person cannot sign in anywhere, and their phones and computers are refused on every call (they stay signed in, so lifting it brings them back).')
                    ->schema(fn (): array => [
                        Select::make('user_id')->label('Person')->required()->searchable()->live()
                            ->getSearchResultsUsing(fn (string $search): array => User::query()->where('email', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%')
                                ->where('is_super_admin', false)->orderBy('email')->limit(20)->pluck('email', 'id')->all())
                            ->getOptionLabelUsing(fn ($value): ?string => User::query()->whereKey($value)->value('email'))
                            ->afterStateUpdated(function ($state, $set): void {
                                $user = User::query()->find($state);
                                $set('suspended', $user?->isSuspended() ?? false);
                                $set('reason', $user?->suspended_reason);
                            }),
                        Toggle::make('suspended')->label('Suspended'),
                        TextInput::make('reason')->label('Why (for you)')->maxLength(500),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $user = User::query()->find((int) $data['user_id']);
                        if (! $user instanceof User || $user->is_super_admin) {
                            return;
                        }
                        $on = (bool) ($data['suspended'] ?? false);
                        /** @var User $staff */
                        $staff = auth()->user();
                        if (($stays = app(Customers::class)->suspend($user, $on, $data['reason'] ?? null, $staff)) !== null) {
                            Notification::make()->title('This account stays closed')->body($stays)->danger()->persistent()->send();

                            return;
                        }
                        Notification::make()->title(e(($on ? 'Suspended: ' : 'Restored: ').$user->email))->url(ViewCustomer::getUrl(['record' => $user], panel: 'admin'))->success()->send();
                    }),
                // A person's own features and limits (since v1.6): on top of their workspace's plan, for them only.
                Action::make('overrides')->label('Overrides for a person')->icon(Heroicon::OutlinedAdjustmentsHorizontal)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('customers.manage'))
                    ->modalDescription('For one person, on top of the plan of the workspace they work in. "The plan\'s" keeps what the plan says. Retention counts for the workspaces the person owns.')
                    ->schema(fn (): array => [
                        Select::make('user_id')->label('Person')->required()->searchable()->live()
                            ->getSearchResultsUsing(fn (string $search): array => User::query()->where('email', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%')
                                ->orderBy('email')->limit(20)->pluck('email', 'id')->all())
                            ->getOptionLabelUsing(fn ($value): ?string => User::query()->whereKey($value)->value('email'))
                            ->afterStateUpdated(fn ($state, $set) => collect(OverridesForm::toForm(User::query()->find($state)))->each(fn ($v, $k) => $set($k, $v))),
                        ...OverridesForm::fields(),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $user = User::query()->find((int) $data['user_id']);
                        if (! $user instanceof User) {
                            return;
                        }
                        $user->forceFill(['entitlement_overrides' => OverridesForm::fromForm($data)])->save();
                        app(Entitlements::class)->forget();
                        app(AuditLog::class)->record('entitlements_changed', (int) auth()->id(), $user, 'Features and limits changed for '.Str::limit($user->email, 120, ''));
                        Notification::make()->title(e("Saved for {$user->email}"))->url(ViewCustomer::getUrl(['record' => $user], panel: 'admin'))->success()->send();
                    }),
                // Since V23-15: the 7-day Pro trial's own Call Assistant counts, in place of Pro's while it runs.
                Action::make('trialCounts')->label('Trial')->icon(Heroicon::OutlinedClock)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('plans.manage'))
                    ->modalHeading('Trial counts')->modalSubmitActionLabel('Save')
                    ->modalDescription('Call Assistant during the free Pro trial (7 days): these counts replace Pro\'s while the trial runs. Its live minutes and budgets are Pro\'s.')
                    ->fillForm(fn (): array => AssistPlans::trialCounts(app(SettingsRepository::class)))
                    ->schema([Grid::make(['default' => 3])->schema([
                        TextInput::make('prep_builds')->label('Get ready')->integer()->required()->minValue(0)->maxValue(1000)->helperText('Default 5.'),
                        TextInput::make('deeper_units')->label('Go deeper')->integer()->required()->minValue(0)->maxValue(1000)->helperText('Default 5.'),
                        TextInput::make('screen_looks')->label('Screen help looks')->integer()->required()->minValue(0)->maxValue(1000)->helperText('Default 10.'),
                    ]), ConfirmItsYou::field()])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $settings = app(SettingsRepository::class);
                        $before = AssistPlans::trialCounts($settings);
                        $after = collect($before)->map(fn (int $old, string $key): int => max(0, (int) ($data[$key] ?? $old)))->all();
                        $settings->setMany(collect($after)->mapWithKeys(fn (int $v, string $k): array => ['assist.trial.'.$k => $v])->all());
                        $changes = collect($after)->filter(fn (int $v, string $k): bool => $v !== $before[$k])->map(fn (int $v, string $k): array => ['from' => $before[$k], 'to' => $v])->all();
                        if ($changes !== []) {
                            app(AuditLog::class)->record('trial_counts_changed', (int) auth()->id(), null, 'Trial\'s Call Assistant counts changed', ['changes' => $changes]);
                        }
                        Notification::make()->title('Trial saved')->success()->send();
                    }),
                // CA-A10: where the month's Light line falls, for live calls and for Get ready (90% by default).
                Action::make('lightLine')->label('Light line')->icon(Heroicon::OutlinedAdjustmentsHorizontal)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('plans.manage'))
                    ->modalHeading('Light line')->modalSubmitActionLabel('Save')
                    ->modalDescription('Once this share of a person\'s monthly budget is spent, the deep jobs run on the Light model to save the rest: Go deeper and screen help\'s Go deeper in calls, and Get ready. Every plan with Standard or Best; never Practice or the super admin.')
                    ->fillForm(fn (): array => ['live' => (int) round(AssistPlans::lightFrom(AssistPlans::LIGHT_LIVE) * 100), 'prep' => (int) round(AssistPlans::lightFrom(AssistPlans::LIGHT_PREP) * 100)])
                    ->schema([Grid::make(['default' => 2])->schema([
                        TextInput::make('live')->label('Live calls (% of the live budget)')->integer()->required()->minValue(50)->maxValue(100)->suffix('%')->helperText('Default 90.'),
                        TextInput::make('prep')->label('Get ready (% of the preparing budget)')->integer()->required()->minValue(50)->maxValue(100)->suffix('%')->helperText('Default 90.'),
                    ]), ConfirmItsYou::field()])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $before = ['live' => AssistPlans::lightFrom(AssistPlans::LIGHT_LIVE), 'prep' => AssistPlans::lightFrom(AssistPlans::LIGHT_PREP)];
                        $after = ['live' => max(50, min(100, (int) $data['live'])) / 100, 'prep' => max(50, min(100, (int) $data['prep'])) / 100];
                        app(SettingsRepository::class)->setMany([AssistPlans::LIGHT_LIVE => $after['live'], AssistPlans::LIGHT_PREP => $after['prep']]);
                        $changes = collect($after)->filter(fn (float $v, string $k): bool => abs($v - $before[$k]) > 0.0001)->map(fn (float $v, string $k): array => ['from' => $before[$k], 'to' => $v])->all();
                        if ($changes !== []) {
                            app(AuditLog::class)->record('light_line_changed', (int) auth()->id(), null, 'Call Assistant\'s Light line changed', ['changes' => $changes]);
                        }
                        Notification::make()->title('Light line saved')->success()->send();
                    }),
                Action::make('create')->label('New plan')->icon(Heroicon::OutlinedPlus)
                    ->authorize(fn (): bool => StaffAccess::can('plans.manage'))
                    ->schema(fn (): array => [
                        TextInput::make('key')->required()->maxLength(32)->regex('/^[a-z0-9][a-z0-9_-]*$/')
                            ->helperText('A short name for the apps; it cannot change later.')
                            ->rule(fn (): Unique => Rule::unique('plans', 'key')),
                        ...$this->planFields(),
                        ConfirmItsYou::field(),
                    ])
                    // A new plan grants no paid feature until someone switches it on (each costs money to run).
                    ->fillForm(fn (): array => ['price_usd' => 0, 'trial_minutes' => 0, 'sort_order' => 50, 'color' => '#64748b', 'engines' => Features::OWN_ENGINES,
                        'addons_allowed' => true, 'full_device_days' => Plan::FULL_DEVICE_DAYS_DEFAULT,
                        ...array_fill_keys(array_map(fn (string $f): string => "feature_{$f}", Plan::FEATURES), false),
                        // A new plan's Call Assistant features are Free's (screen help with its looks) until switched;
                        // its model tiers the one default Get ready and Go deeper use for it (Light and Standard).
                        ...self::assistFeatures(AssistPlans::config(Plan::FREE)['features']),
                        ...self::assistTiers(PrepLimits::newPlanTiers())])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $plan = Plan::query()->create(['key' => $data['key'], ...self::fromForm($data)]);
                        self::keepOneDefault($plan);
                        app(AuditLog::class)->record('plan_created', (int) auth()->id(), $plan, "Plan {$plan->name} made");
                        Notification::make()->title("Plan {$plan->name} made")->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('edit')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('plans.manage'))
                    ->schema(fn (): array => [...$this->planFields(), ConfirmItsYou::field()])
                    ->fillForm(fn (Plan $record): array => self::toForm($record))
                    ->action(function (Plan $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        // An archived plan is neither offered nor the default until it is brought back.
                        $values = [...self::fromForm($data), ...($record->isArchived() ? ['is_default' => false, 'on_offer' => false] : [])];
                        $before = $record->only(array_keys($values));
                        $record->update($values);
                        self::keepOneDefault($record);
                        // The fields that changed, each with its old and new value.
                        $after = $record->fresh()?->only(array_keys($values)) ?? [];
                        $changes = [];
                        foreach ($after as $field => $new) {
                            if (json_encode($before[$field] ?? null) !== json_encode($new)) {
                                $changes[$field] = ['from' => $before[$field] ?? null, 'to' => $new];
                            }
                        }
                        app(AuditLog::class)->record('plan_changed', (int) auth()->id(), $record, Str::limit("Plan {$record->name} changed".($changes !== [] ? ': '.implode(', ', array_keys($changes)) : ''), 250, '…'), ['changes' => $changes]);
                        Notification::make()->title("Plan {$record->name} saved")->success()->send();
                    }),
                Action::make('duplicate')->label('Duplicate')->icon(Heroicon::OutlinedDocumentDuplicate)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('plans.manage'))
                    ->modalDescription('A copy with every limit, feature and engine, not on offer and not the default, to change before you offer it.')
                    ->schema([
                        TextInput::make('key')->required()->maxLength(32)->regex('/^[a-z0-9][a-z0-9_-]*$/')
                            ->helperText('A short name for the apps; it cannot change later.')
                            ->rule(fn (): Unique => Rule::unique('plans', 'key')),
                        TextInput::make('name')->required()->maxLength(80),
                        ConfirmItsYou::field(),
                    ])
                    ->fillForm(fn (Plan $record): array => ['key' => self::freeKey($record->key.'-copy'), 'name' => $record->name.' (copy)'])
                    ->action(function (Plan $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $copy = $record->replicate(['workspaces_count', 'customers_count', 'retention_from']);
                        $copy->forceFill(['key' => (string) $data['key'], 'name' => trim((string) $data['name']), 'is_default' => false, 'on_offer' => false, 'archived_at' => null])->save();
                        app(AuditLog::class)->record('plan_created', (int) auth()->id(), $copy, "Plan {$copy->name} made as a copy of {$record->name}");
                        Notification::make()->title(e("Plan {$copy->name} made"))->success()->send();
                    }),
                Action::make('archive')->label(fn (Plan $record): string => $record->isArchived() ? 'Bring back' : 'Archive')
                    ->icon(Heroicon::OutlinedArchiveBox)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('plans.manage'))
                    ->visible(fn (Plan $record): bool => $record->isArchived() || (! $record->is_default && $record->key !== Plan::FREE))
                    ->requiresConfirmation()
                    ->modalDescription(fn (Plan $record): string => $record->isArchived()
                        ? 'It can be offered and given to people again (turn On offer back on to list it in the apps).'
                        : 'No longer offered or given to anyone new. Workspaces on it keep it, with everything it has, until you move them.')
                    ->schema([ConfirmItsYou::field()])
                    ->action(function (Plan $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $archive = ! $record->isArchived();
                        if ($archive && $record->is_default) {
                            Notification::make()->title('Make another plan the default first')->danger()->send();

                            return;
                        }
                        $record->forceFill(['archived_at' => $archive ? now() : null, 'on_offer' => $archive ? false : $record->on_offer])->save();
                        app(Entitlements::class)->forget();
                        app(AuditLog::class)->record('plan_changed', (int) auth()->id(), $record, "Plan {$record->name} ".($archive ? 'archived' : 'brought back'));
                        Notification::make()->title(e("Plan {$record->name} ".($archive ? 'archived' : 'brought back')))->success()->send();
                    }),
                Action::make('assign')->label('Assign')->icon(Heroicon::OutlinedArrowRightCircle)->color('gray')
                    ->authorize(fn (): bool => StaffAccess::can('customers.manage'))
                    ->visible(fn (Plan $record): bool => ! $record->isArchived())
                    ->modalDescription('The workspace is on this plan from now on: its limits and features apply at once. With an end date it goes back to the default plan then. '
                        .'A plan change waiting to start there moves to the new end on the same plan, or is cancelled on another plan or with no end date (the customer is told).')
                    ->schema([
                        Select::make('workspace_id')->label('Workspace')->required()->searchable()->options(fn (): array => self::workspaceOptions()),
                        DateTimePicker::make('until')->label('Until (optional)')->minDate(now())->seconds(false),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (Plan $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $workspace = Workspace::query()->find((int) $data['workspace_id']);
                        if ($workspace instanceof Workspace) {
                            $until = filled($data['until'] ?? null) ? Carbon::parse((string) $data['until']) : null;
                            /** @var User $staff */
                            $staff = auth()->user();
                            // Since 2.0.0-ap, in one transaction under the workspace's lock: a plan change waiting to
                            // start there moves to the new end, or is cancelled.
                            $waiting = app(UpgradeRequests::class)->assignByStaff($workspace->id, $record, $until, $staff);
                            app(Entitlements::class)->forget();
                            app(AuditLog::class)->record('plan_assigned', (int) auth()->id(), $workspace, "{$workspace->name} is now on the {$record->name} plan".($until !== null ? ' until '.$until->toDateString() : ''));
                            Notification::make()->title(e("{$workspace->name} is now on {$record->name}"))
                                ->body(match ($waiting) {
                                    'moved' => 'The plan change waiting there moved to the new end.', 'cancelled' => 'The plan change waiting there was cancelled; the customer is told.', default => null
                                })
                                ->success()->send();
                        }
                    }),
                Action::make('delete')->label('Delete')->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->authorize(fn (): bool => StaffAccess::can('plans.manage'))
                    ->visible(fn (Plan $record): bool => ! in_array($record->key, [Plan::PERSONAL, Plan::FREE], true) && ! $record->is_default && (int) $record->getAttribute('workspaces_count') === 0)
                    ->requiresConfirmation()
                    ->schema([ConfirmItsYou::field()])
                    ->action(function (Plan $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        // Checked again: a workspace may have moved to it since the list was drawn (the key restricts too).
                        if ($record->workspaces()->exists()) {
                            Notification::make()->title('A workspace is on this plan')->danger()->send();

                            return;
                        }
                        $name = $record->name;
                        $record->delete();
                        app(AuditLog::class)->record('plan_deleted', (int) auth()->id(), null, "Plan {$name} deleted");
                        Notification::make()->title("Plan {$name} deleted")->success()->send();
                    }),
            ])
            ->paginated(false);
    }

    /** @return list<Component> the fields of a plan; an empty limit is no limit */
    private function planFields(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(80),
            Grid::make(['default' => 2])->schema([
                TextInput::make('badge')->label('Badge')->maxLength(16)->helperText('Shown on locked features, e.g. PRO.'),
                ColorPicker::make('color')->label('Badge colour')->regex('/^#[0-9a-fA-F]{6}$/'),
                TextInput::make('price_amount')->label('Price a month')->numeric()->minValue(0)->maxValue(100000000),
                Select::make('currency')->label('Currency')->options(array_combine(array_keys(Plan::CURRENCIES), array_keys(Plan::CURRENCIES)))->placeholder('—'),
                TextInput::make('price_label')->label('Price as shown (optional)')->maxLength(80)->placeholder('Rs 2,000 a month')
                    ->helperText('Leave empty to show the price and currency above.'),
                TextInput::make('price_usd')->label('Price in US$ (for reports)')->numeric()->minValue(0)->maxValue(100000)->required(),
                // Since v1.7: what a month costs by bank transfer, the amount due on an upgrade request.
                TextInput::make('price_pkr')->label('Price by bank transfer (Rs a month)')->integer()->minValue(0)->maxValue(10_000_000)
                    ->helperText('What a customer pays for a month, before a promo code. Empty: not sold by bank transfer.'),
                TextInput::make('sort_order')->label('Order on the comparison')->integer()->minValue(0)->maxValue(1000)->required(),
                TextInput::make('trial_minutes')->label('Trial minutes')->integer()->minValue(0)->maxValue(100000)->required()
                    ->helperText('Transcription on '.Brand::name().' a person may try once without that feature.'),
            ]),
            Textarea::make('description')->maxLength(500)->rows(2)->helperText('Write {brand} where the product\'s name goes: the apps and the website show the name.'),
            Grid::make(['default' => 2])->schema([
                Toggle::make('on_offer')->label('On offer')->helperText('Listed in the apps\' plan comparison.'),
                Toggle::make('is_default')->label('Default for sign-ups')->helperText('New accounts get it, and a plan that ends falls back to it.'),
            ]),
            Grid::make(['default' => 2])->schema([
                TextInput::make('monthly_minutes')->label('Minutes a month')->integer()->minValue(0)->maxValue(100000000),
                TextInput::make('max_devices')->label('Devices per person')->integer()->minValue(0)->maxValue(100000),
                TextInput::make('retention_days')->label('Retention (days)')->integer()->minValue(1)->maxValue(3650)
                    ->helperText('Applies to recordings made after it is set; older ones are never deleted by it.'),
                TextInput::make('seats')->integer()->minValue(1)->maxValue(100000),
                TextInput::make('ai_credits_usd')->label('AI credits (US$ a month)')->numeric()->minValue(0)->maxValue(100000),
                TextInput::make('max_file_minutes')->label('Longest recording (minutes)')->integer()->minValue(1)->maxValue(100000),
                TextInput::make('uploads_per_day')->label('Recordings a day')->integer()->minValue(1)->maxValue(100000),
            ]),
            // Since STO-B (docs/PLAN_STORAGE.md §6): the person's storage on this plan, add-ons and the device's safety net.
            Section::make('Storage')->description('Each person\'s storage on this plan: audio, screen moments, files and Trash. 1 GB = 1,024 MB. When it is full, new recordings are not saved to the account; nothing is ever deleted for it.')
                ->columns(['default' => 2])->schema([
                    TextInput::make('storage_gb')->label('Storage limit (GB)')->numeric()->minValue(0)->maxValue(1000000)->step(0.5)
                        ->placeholder('Unlimited')->helperText('Empty: Unlimited.'),
                    Toggle::make('addons_allowed')->label('Allow storage add-ons')->default(true)->helperText('People on this plan may buy extra storage.'),
                    TextInput::make('full_device_days')->label('When full, keep new calls on the device (days)')->integer()->required()
                        ->minValue(0)->maxValue(Plan::FULL_DEVICE_DAYS_MAX)->default(Plan::FULL_DEVICE_DAYS_DEFAULT)
                        ->helperText('0 = off: calls are not recorded while full. 1 to 14: kept on the phone or computer and uploaded once there is space.'),
                ]),
            // Since v2.0: Call Assistant's monthly allowances; empty is the server's default for the plan (config/assist.php).
            Section::make('Call Assistant')->description('A month\'s allowance per person. Call Assistant: its time and AI budget in calls and meetings. Practice: its own, counted apart. Screen help: the pictures of a window sent to the Assistant. Get ready and Go deeper: how many, and what preparing may cost. Leave a box empty for the default.')
                ->columns(['default' => 2])->schema([
                    TextInput::make('assist_minutes')->label('Call Assistant minutes a month')->integer()->minValue(0)->maxValue(100000),
                    TextInput::make('assist_usd')->label('Call Assistant AI budget (US$ a month)')->numeric()->minValue(0)->maxValue(10000)->step(0.01),
                    TextInput::make('practice_minutes')->label('Practice minutes a month')->integer()->minValue(0)->maxValue(100000),
                    TextInput::make('practice_usd')->label('Practice AI budget (US$ a month)')->numeric()->minValue(0)->maxValue(10000)->step(0.01),
                    // Since CA-A10: each look is one picture sent to the model; the super admin has no limit.
                    TextInput::make('screen_looks')->label('Screen help looks a month')->integer()->minValue(0)->maxValue(100000)
                        ->helperText('Defaults: Free 5, Pro 60, Business 200. Questions without the screen are not counted. None without Screen help below.'),
                    // Since V23-15: Get ready builds and Go deeper units a month (a Best one counts 2.5), and preparing's money.
                    TextInput::make('prep_builds')->label('Get ready a month')->integer()->minValue(0)->maxValue(100000)
                        ->helperText('Defaults: Free 3, Pro 30, Business 100. A Best Get ready counts 2.5.'),
                    TextInput::make('deeper_units')->label('Go deeper a month')->integer()->minValue(0)->maxValue(100000)
                        ->helperText('Defaults: Free 0, Pro 30, Business 100. A Best answer counts 2.5. Screen help\'s Go deeper shares it.'),
                    TextInput::make('prep_usd')->label('Preparing budget (US$ a month)')->numeric()->minValue(0)->maxValue(10000)->step(0.01)
                        ->helperText('Reading files and voice notes, building and correcting preps. Defaults: $0.15, $1.50, $2.00.'),
                    // CA-A10: the models above Light Go deeper and Get ready may use (Light always).
                    Toggle::make('assist_tier_standard')->label('Standard model')->inline(false)
                        ->helperText('Go deeper and Get ready may use Standard. Default: Pro, Business and plans made here.'),
                    Toggle::make('assist_tier_best')->label('Best model')->inline(false)
                        ->helperText('Go deeper and Get ready may use Best (counts 2.5). Default: Business.'),
                    // Since V23-15: the Call Assistant's own features (Features::CALL_ASSISTANT), each person's on the plan.
                    ...array_map(fn (string $feature): Toggle => Toggle::make("assist_feature_{$feature}")->label(Features::CALL_ASSISTANT[$feature]['name'])
                        ->helperText(Features::CALL_ASSISTANT[$feature]['description'])->inline(false), AssistPlans::FEATURES),
                ]),
            // While Madad's doors are shut nobody has these pages, and the field is not there (fromForm leaves the number alone).
            Section::make('Pages after a call')->description('The page Madad prepares after a call, which the other person confirms. One for each call: new versions, answers and reminders do not count, and a page on which nothing stands is given back. With none left, people can still copy their notes, and pages that are out go on.')
                ->visible(fn (): bool => config('madad.open') === true)->schema([
                    TextInput::make('pages_a_month')->label('Pages a month')->integer()->minValue(0)->maxValue(100000)
                        ->placeholder('No limit')->helperText('For everybody in the workspace together. Empty: no limit. 0: none.'),
                ]),
            // Since STO-A (docs/PLAN_STORAGE.md §6): what people on the plan may choose in Settings › Storage › Keep recordings for.
            Section::make('Keep recordings')->description('How long people on this plan may keep recordings. Each person chooses in Settings › Storage; older recordings go to Trash (their audio only, unless they chose everything).')
                ->columns(['default' => 3])->schema([
                    TextInput::make('max_retention_days')->label('Longest choice (days)')->integer()->minValue(1)->maxValue(3650)
                        ->helperText('Empty: the retention above, never more than the server\'s retention (Settings › Storage).'),
                    Toggle::make('never_delete_allowed')->label('Never delete allowed')->inline(false),
                    TextInput::make('default_retention_days')->label('Default (days)')->integer()->minValue(0)->maxValue(3650)
                        ->helperText('For people who never chose. 0 = Never delete. Empty: the server\'s retention (Settings › Storage).'),
                ]),
            CheckboxList::make('engines')->label('Engines')->columns(2)
                ->options(fn (): array => self::engineLabels())
                ->helperText('Leave every box ticked for every engine. Premium engines also need the Premium engines feature, and people read of them only while one is on. Live captions and dictation need AssemblyAI, Soniox or Azure Speech. ElevenLabs is for recordings only.'),
            ...array_map(fn (string $feature): Toggle => Toggle::make("feature_{$feature}")->label(Plan::featureLabel($feature))
                ->helperText(Features::description($feature)), Plan::FEATURES),
        ];
    }

    /** What the engines are called on the Plans page. */
    private const ENGINE_LABELS = [
        'own_groq' => 'The person\'s own Groq key', 'on_device' => 'On the computer (desktop)', 'assemblyai' => 'AssemblyAI', 'groq' => 'Groq (the server\'s key)',
        'soniox' => 'Soniox', 'azure_mai' => 'Azure Speech', 'elevenlabs' => 'ElevenLabs (premium)', 'gemini' => 'Gemini (premium)',
    ];

    /** @return array<string, string> ENGINE_LABELS, saying which premium engines are off: a plan does not name those to anybody */
    private static function engineLabels(): array
    {
        $off = array_diff(Features::PREMIUM_ENGINES, array_map(fn (SttProviderKey $e): string => $e->value, app(LanguageRouter::class)->premiumOn()));

        return [...self::ENGINE_LABELS, ...array_map(fn (string $label): string => $label.' · off now', array_intersect_key(self::ENGINE_LABELS, array_flip($off)))];
    }

    /**
     * The plans card payments can be mapped for: the current ones with a price.
     *
     * @return list<Plan>
     */
    private static function paidPlans(): array
    {
        return Plan::query()->whereNull('archived_at')->orderBy('sort_order')->orderBy('id')->get()
            ->reject(fn (Plan $plan): bool => $plan->costsNothing())->values()->all();
    }

    /** @return list<TextInput> one Freemius plan ID box per paid plan, digits only */
    private static function cardPlanFields(): array
    {
        $fields = [];
        foreach (self::paidPlans() as $plan) {
            $fields[] = TextInput::make('plan_ids.'.$plan->key)->label($plan->name)->inputMode('numeric')->maxLength(20)
                ->regex(Freemius::ID_PATTERN)->validationMessages(['regex' => 'Digits only, as Freemius shows the plan ID.']);
        }

        return $fields;
    }

    /** @return array<int, string> workspaces as "Name · owner's email", for the Assign list */
    private static function workspaceOptions(): array
    {
        $owners = DB::table('workspace_user')->join('users', 'users.id', '=', 'workspace_user.user_id')->where('workspace_user.role', 'owner')
            ->pluck('users.email', 'workspace_user.workspace_id');

        return Workspace::query()->orderBy('name')->limit(1000)->get(['id', 'name'])
            ->mapWithKeys(fn (Workspace $w): array => [$w->id => $w->name.(isset($owners[$w->id]) ? ' · '.$owners[$w->id] : '')])->all();
    }

    /** [$key], or [$key]-2, -3… while a plan has it. */
    private static function freeKey(string $key): string
    {
        $key = substr($key, 0, 28);
        $candidate = $key;
        for ($n = 2; Plan::query()->where('key', $candidate)->exists(); $n++) {
            $candidate = $key.'-'.$n;
        }

        return $candidate;
    }

    /** One plan is the default for sign-ups: marking another one moves it. */
    private static function keepOneDefault(Plan $plan): void
    {
        if ($plan->is_default) {
            Plan::query()->whereKeyNot($plan->id)->where('is_default', true)->update(['is_default' => false]);
        }
        app(Entitlements::class)->forget();
    }

    /** @return array<string, mixed> */
    private static function toForm(Plan $plan): array
    {
        return [
            'name' => $plan->name,
            'badge' => $plan->badge,
            'color' => $plan->colorOrDefault(),
            'price_label' => $plan->price_label,
            'price_amount' => $plan->price_amount,
            'currency' => $plan->currency,
            'sort_order' => $plan->sort_order,
            'trial_minutes' => $plan->trial_minutes,
            'description' => $plan->description,
            'on_offer' => $plan->on_offer,
            'is_default' => $plan->is_default,
            'max_file_minutes' => $plan->max_file_minutes,
            'uploads_per_day' => $plan->uploads_per_day,
            'engines' => $plan->engineList(),
            'price_usd' => $plan->price_usd,
            'price_pkr' => $plan->price_pkr,
            'monthly_minutes' => $plan->monthly_minutes,
            'storage_gb' => $plan->storage_bytes === null ? null : round($plan->storage_bytes / 1024 ** 3, 2),
            'addons_allowed' => $plan->addons_allowed,
            'full_device_days' => $plan->full_device_days,
            'max_devices' => $plan->max_devices,
            'retention_days' => $plan->retention_days,
            'max_retention_days' => $plan->max_retention_days,
            'never_delete_allowed' => (bool) $plan->never_delete_allowed,
            'default_retention_days' => $plan->default_retention_days,
            'seats' => $plan->seats,
            'ai_credits_usd' => $plan->ai_credits_usd,
            'assist_minutes' => $plan->assist_minutes,
            'assist_usd' => $plan->assist_usd,
            'practice_minutes' => $plan->practice_minutes,
            'practice_usd' => $plan->practice_usd,
            'screen_looks' => $plan->screen_looks,
            'prep_builds' => $plan->prep_builds,
            'deeper_units' => $plan->deeper_units,
            'prep_usd' => $plan->prep_usd,
            'pages_a_month' => $plan->pages_a_month,
            ...collect($plan->featureMap())->mapWithKeys(fn (bool $on, string $f): array => ["feature_{$f}" => $on])->all(),
            // Since V23-15: as the plan has them, the server's default where it never set one.
            ...self::assistFeatures(AssistPlans::config($plan->key, $plan)['features']),
            ...self::assistTiers(AssistPlans::config($plan->key, $plan)['tiers']),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function fromForm(array $data): array
    {
        $number = fn (string $key): ?int => filled($data[$key] ?? null) ? (int) $data[$key] : null;

        $engines = array_values(array_intersect(Features::ENGINES, (array) ($data['engines'] ?? [])));

        return [
            'name' => trim((string) $data['name']),
            'badge' => filled($data['badge'] ?? null) ? mb_strtoupper(trim((string) $data['badge'])) : null,
            'color' => is_string($data['color'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $data['color']) === 1 ? strtolower($data['color']) : null,
            'price_label' => filled($data['price_label'] ?? null) ? trim((string) $data['price_label']) : null,
            'price_amount' => filled($data['price_amount'] ?? null) ? round((float) $data['price_amount'], 2) : null,
            'currency' => is_string($data['currency'] ?? null) && isset(Plan::CURRENCIES[$data['currency']]) ? $data['currency'] : null,
            'sort_order' => max(0, (int) ($data['sort_order'] ?? 0)),
            'trial_minutes' => max(0, (int) ($data['trial_minutes'] ?? 0)),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'on_offer' => (bool) ($data['on_offer'] ?? false),
            'is_default' => (bool) ($data['is_default'] ?? false),
            'max_file_minutes' => $number('max_file_minutes'),
            'uploads_per_day' => $number('uploads_per_day'),
            'engines' => count($engines) === count(Features::ENGINES) ? null : $engines,
            'price_usd' => (float) ($data['price_usd'] ?? 0),
            'price_pkr' => $number('price_pkr'),
            'monthly_minutes' => $number('monthly_minutes'),
            'storage_bytes' => filled($data['storage_gb'] ?? null) ? (int) round((float) $data['storage_gb'] * 1024 ** 3) : null,
            'addons_allowed' => (bool) ($data['addons_allowed'] ?? true),
            'full_device_days' => max(0, min(Plan::FULL_DEVICE_DAYS_MAX, (int) ($data['full_device_days'] ?? Plan::FULL_DEVICE_DAYS_DEFAULT))),
            'max_devices' => $number('max_devices'),
            'retention_days' => $number('retention_days'),
            ...self::retentionChoice($number('max_retention_days'), (bool) ($data['never_delete_allowed'] ?? false), $number('default_retention_days')),
            'seats' => $number('seats'),
            'ai_credits_usd' => filled($data['ai_credits_usd'] ?? null) ? (float) $data['ai_credits_usd'] : null,
            'assist_minutes' => $number('assist_minutes'),
            'assist_usd' => filled($data['assist_usd'] ?? null) ? round((float) $data['assist_usd'], 2) : null,
            'practice_minutes' => $number('practice_minutes'),
            'practice_usd' => filled($data['practice_usd'] ?? null) ? round((float) $data['practice_usd'], 2) : null,
            'screen_looks' => $number('screen_looks'),
            'prep_builds' => $number('prep_builds'),
            'deeper_units' => $number('deeper_units'),
            'prep_usd' => filled($data['prep_usd'] ?? null) ? round((float) $data['prep_usd'], 2) : null,
            ...(array_key_exists('pages_a_month', $data) ? ['pages_a_month' => $number('pages_a_month')] : []),
            'features' => [
                ...collect(Plan::FEATURES)->mapWithKeys(fn (string $f): array => [$f => (bool) ($data["feature_{$f}"] ?? false)])->all(),
                ...collect(AssistPlans::FEATURES)->mapWithKeys(fn (string $f): array => [$f => (bool) ($data["assist_feature_{$f}"] ?? false)])->all(),
                ...collect(AssistPlans::TIER_SWITCHES)->mapWithKeys(fn (string $switch, string $tier): array => [$switch => (bool) ($data["assist_tier_{$tier}"] ?? false)])->all(),
            ],
        ];
    }

    /**
     * The Call Assistant's feature switches of the form, on for [$on].
     *
     * @param  list<string>  $on
     * @return array<string, bool>
     */
    private static function assistFeatures(array $on): array
    {
        return collect(AssistPlans::FEATURES)->mapWithKeys(fn (string $f): array => ["assist_feature_{$f}" => in_array($f, $on, true)])->all();
    }

    /**
     * The model tier switches of the form, on for [$tiers].
     *
     * @param  list<string>  $tiers
     * @return array<string, bool>
     */
    private static function assistTiers(array $tiers): array
    {
        return collect(AssistPlans::TIER_SWITCHES)->mapWithKeys(fn (string $switch, string $tier): array => ["assist_tier_{$tier}" => in_array($tier, $tiers, true)])->all();
    }

    /**
     * STO-A: the plan's Keep recordings fields, kept consistent: the default is never longer than the longest choice,
     * and Never delete as the default needs it allowed.
     *
     * @return array{max_retention_days: int|null, never_delete_allowed: bool, default_retention_days: int|null}
     */
    private static function retentionChoice(?int $max, bool $never, ?int $default): array
    {
        if ($default === 0 && ! $never) {
            $default = $max;
        }
        if ($default !== null && $default > 0 && $max !== null) {
            $default = min($default, $max);
        }

        return ['max_retention_days' => $max, 'never_delete_allowed' => $never, 'default_retention_days' => $default];
    }
}
