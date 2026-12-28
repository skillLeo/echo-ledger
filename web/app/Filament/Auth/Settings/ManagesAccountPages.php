<?php

declare(strict_types=1);

namespace App\Filament\Auth\Settings;

use App\Exceptions\ApiError;
use App\Filament\Pages\AccountBeingDeleted;
use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\ConsoleDates;
use App\Filament\Support\ConsoleV2;
use App\Filament\Support\InitialsAvatarProvider;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\PlanLock;
use App\Filament\Support\Refusal;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\Shell;
use App\Filament\Support\UpgradeFlow;
use App\Models\AccountExport;
use App\Models\ConnectedApp;
use App\Models\Device;
use App\Models\User;
use App\Services\Accounts\AccountExports;
use App\Services\Accounts\AccountProof;
use App\Services\Accounts\AccountSessions;
use App\Services\Accounts\Avatars;
use App\Services\Accounts\EmailChange;
use App\Services\AuditLog;
use App\Services\Connector\ConnectedApps;
use App\Services\Madad\SpeakTo;
use App\Services\PairingService;
use App\Services\SettingsRepository;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\Workspaces;
use App\Support\Brand;
use App\Support\Formats;
use App\Support\Limits;
use App\Support\RecordingConsent;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Settings › Profile, Devices and Privacy & data.
 */
trait ManagesAccountPages
{
    /** Profile: the name and the email, edited in place; "Save changes" once something changed. */
    public function form(Schema $schema): Schema
    {
        $name = $this->getNameFormComponent();
        $email = $this->getEmailFormComponent();
        // Since the security review of 2.0.0-l: not an address reserved for another account's restore window, and not
        // while this account's own window (or its lock after a restore) is open.
        if ($email instanceof TextInput) {
            $email->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && Str::lower(trim($value)) !== Str::lower($this->account()->email) && EmailChange::isReserved($value, $this->account()->id)) {
                    $fail(__('That address is not available. Use another one.'));
                }
            });
        }
        foreach (['profile.name' => [$name, __('Name')], 'profile.email' => [$email, __('Email')]] as $id => [$field, $label]) {
            if ($field instanceof TextInput) {
                $field->label($label)->markAsRequired(false)->autofocus(false)
                    ->extraFieldWrapperAttributes(['id' => 'setting-'.$id, 'tabindex' => '-1', 'data-setting' => $id]);
            }
        }

        // The zone this person's times are shown in: their browser's, taken once, or one chosen here. Empty (before one
        // is kept) reads the site's; once kept, a zone is only changed for another.
        $zone = Select::make('timezone')->label(__('Time zone'))->options(fn (): array => self::timezoneOptions())
            ->placeholder(fn (): string => __('Same as the site (:zone)', ['zone' => app(SettingsRepository::class)->displayTimezone()]))
            ->selectablePlaceholder(fn (): bool => $this->account()->timezone === null)
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== null && (! is_string($value) || ! SettingsRepository::isTimezone($value))) {
                    $fail(__('Choose a time zone from the list.'));
                }
            })
            ->extraFieldWrapperAttributes(['id' => 'setting-profile.timezone', 'tabindex' => '-1', 'data-setting' => 'profile.timezone']);

        return $schema->inlineLabel()->components([$name, $email, $zone, $this->getCurrentPasswordFormComponent(),
            ConfirmItsYou::field()->visible(fn (Get $get): bool => $this->emailChangeNeedsCode($get('email')))->dehydrated(false)]);
    }

    /** @return array<string, string> Every IANA zone PHP knows, named with its offset now: "Asia/Karachi (UTC+05:00)". */
    private static function timezoneOptions(): array
    {
        $now = new DateTimeImmutable;
        $options = [];
        foreach (DateTimeZone::listIdentifiers() as $zone) {
            $options[$zone] = str_replace('_', ' ', $zone).' (UTC'.$now->setTimezone(new DateTimeZone($zone))->format('P').')';
        }

        return $options;
    }

    /**
     * The zone is kept apart from what a form may mass-assign (name, email and password only): set on the person, then
     * saved with the rest.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ($record instanceof User && array_key_exists('timezone', $data)) {
            $zone = $data['timezone'];
            $record->forceFill(['timezone' => is_string($zone) && SettingsRepository::isTimezone($zone) ? $zone : null]);
        }
        unset($data['timezone']);

        return parent::handleRecordUpdate($record, $data);
    }

    /**
     * SW-24: with two-step on, a new email also needs a code from the authenticator app (as the apps ask, AccountProof),
     * unless this browser gave a proof in the last 10 minutes: the password alone does not move the account.
     */
    private function emailChangeNeedsCode(mixed $email): bool
    {
        $user = $this->account();

        return is_string($email) && Str::lower(trim($email)) !== Str::lower($user->email)
            && (AccountProof::accepts($user)[0] ?? null) === 'otp' && ! ConfirmItsYou::done();
    }

    /**
     * After the form's rules passed: the authenticator code a new email needs (emailChangeNeedsCode), checked on the
     * server, so a request without it changes nothing.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(#[SensitiveParameter] array $data): array
    {
        if ($this->emailChangeNeedsCode($data['email'] ?? null)) {
            ConfirmItsYou::confirm(['proof' => $this->data['proof'] ?? ''], $this->form);
        }

        return parent::mutateFormDataBeforeSave($data);
    }

    /** @return list<Component> */
    private function profileComponents(): array
    {
        return [
            $this->getFormContentComponent()->extraAttributes(['class' => 'el-set-form', 'x-data' => '{ changed: false }', 'x-on:input' => 'changed = true']),
            View::make('filament.settings.pages.profile')->viewData(fn (): array => $this->profileData()),
        ];
    }

    /** @return array<int|string, Action> */
    protected function getFormActions(): array
    {
        return [$this->getSaveFormAction()->label(__('Save changes'))->extraAttributes(['x-show' => 'changed', 'x-cloak' => true])];
    }

    /** @return array<string, mixed> */
    public function profileData(): array
    {
        $context = $this->context();
        $workspace = $context->workspace();
        $user = $this->account();
        $name = filled($user->name) ? $user->name : Str::before((string) $user->email, '@');

        return [
            'team' => $context->flag('team_member') && $workspace !== null,
            'workspace' => $workspace !== null ? ($context->role() !== null ? __(':workspace, :role', ['workspace' => $workspace->name, 'role' => __($context->role()->label())]) : $workspace->name) : null,
            // BE-06 (contract 2.0.0-r §6): the photo, the initials' colour and the language, as the apps' profile has them.
            'photo' => Avatars::of($user)['avatar_url'],
            // DES-08: the new console draws it with the one avatar component (x-el.avatar) from the person.
            'person' => $user,
            'initials' => InitialsAvatarProvider::initials($name),
            'color' => $user->avatarColor(),
            'colors' => self::AVATAR_COLOR_NAMES,
            'v2' => ConsoleV2::any(),
            'appLanguages' => ConsoleV2::shell() ? ConsoleV2::LANGUAGES : null,
            'appLanguage' => Shell::preferences($user)['app_language'],
            'spokenAs' => $context->flag('madad') ? SpeakTo::ours($user) ?? '' : null,
        ];
    }

    /** The 8 initials' colours in the order the server keeps them (avatar_color 0 to 7; their names since 2.0.0-u). */
    public const AVATAR_COLOR_NAMES = ['Teal', 'Blue', 'Cyan', 'Olive', 'Pink', 'Orange', 'Green', 'Slate'];

    /** Profile › Man or woman: how Arabic and Urdu speak of the person, in every app; an empty word is "not said". */
    public function setSpokenAs(string $form): bool
    {
        if (! $this->context()->flag('madad') || ! in_array($form, ['', ...SpeakTo::FORMS], true)) {
            return false;
        }
        SpeakTo::sayOurs($this->account(), $form === '' ? null : $form);
        SettingsContext::forget();
        $this->skipRender();

        return true;
    }

    /** Profile › Colour: the initials' circle when there is no photo, the apps' too (PATCH /api/account's avatar_color). */
    public function setAvatarColor(int $color): bool
    {
        if ($color < 0 || $color >= User::AVATAR_COLORS) {
            return false;
        }
        $this->account()->forceFill(['avatar_color' => $color])->save();
        SettingsContext::forget();
        // Not the whole group's page drawn again for a colour: the person's own avatars (the profile's, the rail's, the
        // account menu's and its card's) take it in place.
        $this->skipRender();
        $this->js('document.querySelectorAll(".v2-avatar.is-profile, .v2-avatar.is-rail, .v2-avatar.is-large, .v2-avatar.is-xl").forEach((el) => {'
            .' el.dataset.avatarColor = "'.$color.'"; el.style.backgroundColor = "var(--el-role-avatar-'.$color.')" });'
            .' document.querySelector("[data-setting=\\"profile.color\\"]")?.setAttribute("data-avatar-color", "'.$color.'")');

        return true;
    }

    /** Profile › Change photo…: the apps' own checks (POST /api/account/avatar), a square picture kept at 128 and 512 px. */
    public function changePhotoAction(): Action
    {
        return Action::make('changePhoto')->label(fn (): string => Avatars::of($this->account())['avatar_url'] !== null ? __('Change photo…') : __('Add photo…'))
            ->modalHeading(__('Photo'))->modalDescription(__('JPEG, PNG or WebP, up to 5 MB. It is cut to a square and shown beside your name on every device.'))
            ->modalSubmitActionLabel(__('Save'))->modalWidth('md')->color('gray')
            // The three kinds the server keeps, so the file picker offers only those (a phone hands over a JPEG, not HEIC).
            ->schema([FileUpload::make('photo')->label(__('Picture'))->image()->acceptedFileTypes(Avatars::TYPES)->storeFiles(false)->required()->maxSize(Avatars::MAX_BYTES / 1024)])
            ->action(function (array $data): void {
                $file = $data['photo'] ?? null;
                if (! $file instanceof UploadedFile || ! $this->photoChangeAllowed()) {
                    return;
                }
                try {
                    app(Avatars::class)->store($this->account(), $file);
                } catch (ApiError $e) {
                    Refusal::notice($e)->send();

                    return;
                }
                SettingsContext::forget();
                Notification::make()->title(__('Photo changed'))->success()->send();
                // The page again, so the rail's avatar and the account menu show the new photo too.
                $this->redirect(static::settingsUrl('profile'));
            });
    }

    /** The apps' photo changes an hour per person (the `account-avatar` limit of POST and DELETE /api/account/avatar). */
    public const PHOTO_CHANGES_AN_HOUR = 10;

    /**
     * One more photo change, within the apps' limit, which the console shares: the throttle's own key for the person
     * (ThrottleRequests' named limiter: md5 of the limiter's name and its key, `account-avatar:u<id>`, AppServiceProvider).
     * Over it, it says so and nothing changes.
     */
    private function photoChangeAllowed(): bool
    {
        $key = md5('account-avatar'.'account-avatar:u'.$this->account()->id);
        if (! Limits::take($key, self::PHOTO_CHANGES_AN_HOUR, 3600)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            Notification::make()->title(__('You have changed your photo :count times this hour. Try again in :minutes min.', ['count' => self::PHOTO_CHANGES_AN_HOUR, 'minutes' => $minutes]))
                ->warning()->send();

            return false;
        }

        return true;
    }

    /** Profile › Remove photo: the initials come back (DELETE /api/account/avatar). */
    public function removePhotoAction(): Action
    {
        return Action::make('removePhoto')->label(__('Remove photo'))->color('danger')->link()
            ->visible(fn (): bool => Avatars::of($this->account())['avatar_url'] !== null)
            ->requiresConfirmation()->modalIcon(null)->modalHeading(__('Remove your photo?'))
            ->modalDescription(__('Your initials show in its place, on every device.'))->modalSubmitActionLabel(__('Remove'))
            ->action(function (): void {
                if (! $this->photoChangeAllowed()) {
                    return;
                }
                app(Avatars::class)->remove($this->account());
                SettingsContext::forget();
                Notification::make()->title(__('Photo removed'))->success()->send();
                $this->redirect(static::settingsUrl('profile'));
            });
    }

    /** @return array<string, mixed> Devices: every phone, computer and browser, the QR to sign one in, the connected apps */
    public function devicesData(): array
    {
        $timezone = app(SettingsRepository::class)->consoleTimezone();
        $workspace = app(Workspaces::class)->current($this->account());

        return [
            'devices' => app(AccountSessions::class)->devices($this->account())->map(fn (Device $d): array => [
                'id' => $d->id,
                'name' => $d->readableName(),
                'computer' => in_array($d->platform->value, ['windows', 'macos', 'linux', 'desktop'], true),
                'status' => $d->status(),
                // In the console's language, the time too (English reads exactly as before).
                'value' => match ($d->status()) {
                    Device::ACTIVE => $d->last_seen_at !== null ? __('Active :when', ['when' => Formats::ago($d->last_seen_at)]) : __('Signed in'),
                    default => __(Device::STATUS_LABELS[$d->status()]),
                },
            ])->all(),
            'connectorLocked' => ! PlanLock::allows('connector'),
            'connectorTag' => PlanLock::tagFor('connector'),
            'connectorUrl' => UpgradeFlow::chooseUrl(feature: 'connector'),
            // The workspace's owner turned AI apps off for the others in it (Workspace › AI apps): say why they stopped.
            'aiAppsOff' => $workspace !== null && ! app(Workspaces::class)->allowsAiApps($this->account(), $workspace),
            'apps' => app(ConnectedApps::class)->forUser($this->account())->map(fn (ConnectedApp $app): array => [
                'id' => $app->id,
                'name' => ConnectedApps::name($app->client_id),
                'value' => $app->last_used_at !== null ? __('Used :when', ['when' => Formats::ago($app->last_used_at)]) : 'Connected '.Formats::shortDate($app->created_at->copy()->setTimezone($timezone)),
            ])->all(),
        ];
    }

    /**
     * Devices › Sign in a device: a one-time QR and code (10 minutes). The app it signs in keeps a lasting token, so the
     * window asks "Confirm it's you" first (ConfirmItsYou) and makes the code only after it.
     */
    public function signInDeviceAction(): Action
    {
        return Action::make('signInDevice')->label(__('Sign in a device'))
            ->modalHeading(__('Sign in a phone or computer'))
            ->modalDescription(fn (): string => ConfirmItsYou::done() ? __('Scan the QR code in the :app app, or type the code. It works once and expires in 10 minutes.', ['app' => Brand::name()]) : ConfirmItsYou::line())
            ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
            ->fillForm(fn (): array => ConfirmItsYou::done() ? $this->newPairing() : [])
            // The new frame's copy of the window's body has its words in the console's language (W-207, W-208).
            ->schema(self::pairingSchema())
            ->modalSubmitAction(fn (Action $action) => ConfirmItsYou::done() ? false : $action->label(__('Continue')))
            ->modalCancelActionLabel(fn (): string => ConfirmItsYou::done() ? __('Done') : __('Cancel'))->modalWidth('md')
            // After the proof the same window shows the code: filled in, and kept open.
            ->action(function (array $data, Schema $schema, Action $action): void {
                ConfirmItsYou::confirm($data, $schema);
                $schema->fill($this->newPairing());
                $action->halt();
            });
    }

    /** @return array{pairing: array<string, string>} A new code for any new device, with its QR. */
    private function newPairing(?string $deviceId = null): array
    {
        $pairing = app(PairingService::class);
        try {
            $code = $deviceId === null ? $pairing->createCode($this->account()) : $pairing->createBoundCode($this->account(), $deviceId);
        } catch (ApiError|ValidationException $e) {
            return ['pairing' => ['error' => Refusal::words($e)]];
        }
        $this->watchPairing($code);

        return ['pairing' => $pairing->window($code)];
    }

    /** @return list<Component> The pairing window's body: the proof until it is given, then the QR and code. */
    private static function pairingSchema(): array
    {
        return [
            ConfirmItsYou::field(),
            ViewField::make('pairing')->view(ConsoleV2::shell() ? 'filament.v2.pair-device' : 'filament.pair-device')->hiddenLabel()
                ->visible(fn (): bool => ConfirmItsYou::done()),
        ];
    }

    /** A device's sheet: rename it, sign it out, sign it in again or remove it from the list. */
    public function deviceAction(): Action
    {
        return Action::make('device')
            ->modalHeading(fn (array $arguments): string => $this->ownDevice($arguments)->readableName())
            ->modalWidth('md')
            ->fillForm(fn (array $arguments): array => ['name' => $this->ownDevice($arguments)->readableName()])
            ->schema([TextInput::make('name')->label(__('Name'))->required()->maxLength(60)])
            ->modalSubmitActionLabel(__('Save'))
            ->action(function (array $data, array $arguments): void {
                $device = $this->ownDevice($arguments);
                $device->forceFill(['name' => trim((string) $data['name']), 'name_chosen' => true])->save();
                Notification::make()->title(__('Device renamed'))->success()->send();
            })
            ->extraModalFooterActions(fn (array $arguments): array => array_values(array_filter([
                $this->ownDevice($arguments)->signed_out_at === null ? Action::make('signOutDevice')->label(__('Sign out'))->color('danger')
                    ->requiresConfirmation()->modalHeading(__('Sign out :name?', ['name' => $this->ownDevice($arguments)->readableName()]))
                    ->modalDescription(__('It will need to sign in again.'))->modalSubmitActionLabel(__('Sign out'))->modalIcon(null)
                    ->action(function () use ($arguments): void {
                        $done = app(AccountSessions::class)->revokeDevice($this->account(), (string) $arguments['device']);
                        Notification::make()->title($done ? __('Device signed out') : __('That device was already signed out'))->success()->send();
                    })->cancelParentActions() : null,
                $this->ownDevice($arguments)->status() !== Device::ACTIVE ? Action::make('reauthDevice')->label(__('Sign in again'))->color('gray')
                    ->action(fn () => $this->replaceMountedAction('signInAgain', ['device' => $arguments['device']])) : null,
                $this->ownDevice($arguments)->signed_out_at !== null ? Action::make('forgetDevice')->label(__('Remove from list'))->color('danger')
                    ->requiresConfirmation()->modalHeading(__('Remove :name from the list?', ['name' => $this->ownDevice($arguments)->readableName()]))
                    ->modalDescription(null)->modalSubmitActionLabel(__('Remove'))->modalIcon(null)
                    ->action(function () use ($arguments): void {
                        $done = app(AccountSessions::class)->removeDevice($this->account(), (string) $arguments['device']);
                        Notification::make()->title($done ? __('Removed from the list') : __('That device was already removed'))->success()->send();
                    })->cancelParentActions() : null,
            ])));
    }

    /** Devices › Sign in again: a one-time code bound to one of the person's own signed-out devices, after the proof. */
    public function signInAgainAction(): Action
    {
        return Action::make('signInAgain')
            ->modalHeading(fn (array $arguments): string => __('Sign in :name again', ['name' => $this->ownDevice($arguments)->readableName()]))
            ->modalDescription(fn (): string => ConfirmItsYou::done() ? __('Open the :app app on that device and scan the QR code, or type the code. It works once, on that device only, and expires in 10 minutes. Its recordings and name stay.', ['app' => Brand::name()]) : ConfirmItsYou::line())
            ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
            ->fillForm(function (array $arguments): array {
                // Someone else's device is a 404 before anything else.
                $device = $this->ownDevice($arguments)->id;

                return ConfirmItsYou::done() ? $this->newPairing($device) : [];
            })
            // The new frame's copy of the window's body has its words in the console's language (W-207, W-208).
            ->schema(self::pairingSchema())
            ->modalSubmitAction(fn (Action $action) => ConfirmItsYou::done() ? false : $action->label(__('Continue')))
            ->modalCancelActionLabel(fn (): string => ConfirmItsYou::done() ? __('Done') : __('Cancel'))->modalWidth('md')
            ->action(function (array $data, array $arguments, Schema $schema, Action $action): void {
                ConfirmItsYou::confirm($data, $schema);
                $schema->fill($this->newPairing($this->ownDevice($arguments)->id));
                $action->halt();
            });
    }

    /** @param  array<string, mixed>  $arguments */
    private function ownDevice(array $arguments): Device
    {
        return Device::query()->withoutGlobalScopes()->where('user_id', $this->account()->id)->whereKey((string) ($arguments['device'] ?? ''))->firstOrFail();
    }

    public function revokeDevice(string $id): void
    {
        $done = app(AccountSessions::class)->revokeDevice($this->account(), $id);
        Notification::make()->title($done ? __('Device signed out') : __('That device was already signed out'))->success()->send();
    }

    public function removeDevice(string $id): void
    {
        $done = app(AccountSessions::class)->removeDevice($this->account(), $id);
        Notification::make()->title($done ? __('Removed from the list') : __('That device was already removed'))->success()->send();
    }

    /** Devices › Connected apps › Disconnect, confirmed. */
    public function disconnectAppAction(): Action
    {
        return Action::make('disconnectApp')->label('Disconnect')->color('danger')
            ->requiresConfirmation()->modalIcon(null)
            ->modalHeading(fn (array $arguments): string => 'Disconnect '.ConnectedApps::name((string) (app(ConnectedApps::class)->forUser($this->account())->firstWhere('id', (int) ($arguments['app'] ?? 0))->client_id ?? '')).'?')
            ->modalDescription('It can no longer read your recordings.')
            ->modalSubmitActionLabel('Disconnect')
            ->action(fn (array $arguments) => $this->disconnectApp((int) ($arguments['app'] ?? 0)));
    }

    public function disconnectApp(int $id): void
    {
        $done = app(ConnectedApps::class)->disconnect($this->account(), $id);
        Notification::make()->title($done ? 'App disconnected' : 'That app was already disconnected')->success()->send();
    }

    /** A day as Privacy & data says it: "11 Dec 2026" in English, "11 دسمبر 2026" in Urdu (Urdu month names). */
    private static function privacyDay(DateTimeInterface|string|null $at, bool $year = false): string
    {
        $local = Formats::local($at);
        if ($local === null || ! ConsoleDates::urdu()) {
            return Formats::shortDate($at, $year);
        }

        return ConsoleDates::format($local, 'j M Y', ! $year && $local->year === Formats::local(now())?->year ? 'j F' : 'j F Y');
    }

    /** A time as Privacy & data says it: "3:05 pm" in English, "3:05 شام" in Urdu (Carbon's Urdu, never "pm"). */
    private static function privacyTime(DateTimeInterface|string|null $at): string
    {
        $local = Formats::local($at);
        if ($local === null || ! ConsoleDates::urdu()) {
            return Formats::time($at);
        }

        return ConsoleDates::time($local, Shell::timeFormat());
    }

    /** @return array<string, mixed> Privacy & data */
    public function privacyData(): array
    {
        $user = $this->account();
        $export = app(AccountExports::class)->latest($user);
        $until = $user->support_access_until;

        return [
            // In the person's language, as the page around them (FIX-09: these stayed English on an Urdu page).
            'consent' => $user->consent_seen_at !== null ? __('Acknowledged on :date', ['date' => self::privacyDay($user->consent_seen_at, year: true)]) : __('Not yet'),
            'export' => match (true) {
                $export === null => null,
                $export->status === 'making' => __('Making your export…'),
                $export->downloadable() => __('Ready until :date, :time', ['date' => self::privacyDay($export->expires_at), 'time' => self::privacyTime($export->expires_at)]),
                $export->status === 'failed' => __("Couldn't make the export"),
                default => null,
            },
            // The link itself only after a recent "Confirm it's you"; until then the row opens Export my data, which asks.
            'exportUrl' => $export?->downloadable() === true && ConfirmItsYou::done() ? $export->downloadUrl() : null,
            'support' => $until !== null && $until->isFuture() ? __('On until :date, :time', ['date' => self::privacyDay($until), 'time' => self::privacyTime($until)]) : __('Off'),
            'supportOn' => $until !== null && $until->isFuture(),
            'deleting' => $user->deletes_at !== null ? __('Deletes on :date', ['date' => self::privacyDay($user->deletes_at, year: true)]) : null,
            'deleteUrl' => route('account.delete'),
            'keepUrl' => AccountBeingDeleted::getUrl(panel: 'app'),
        ];
    }

    /** Privacy & data › Recording consent: the notice, and "I understand" once. */
    public function consentAction(): Action
    {
        return Action::make('consent')->label(__('Recording consent'))
            ->modalHeading(__('Recording consent'))->modalWidth('md')
            ->schema(array_map(fn (string $line): Text => Text::make($line), RecordingConsent::translated()))
            ->modalSubmitAction(fn (Action $action) => $this->account()->consent_seen_at === null ? $action->label(__('I understand')) : false)
            ->modalCancelActionLabel(fn (): string => $this->account()->consent_seen_at === null ? __('Cancel') : __('Close'))
            ->action(function (): void {
                $user = $this->account();
                if ($user->consent_seen_at === null) {
                    $user->forceFill(['consent_seen_at' => now()])->save();
                }
            });
    }

    /**
     * Privacy & data › Export my data: one ZIP, made in the background, the link by email. Everything the account holds
     * leaves with it, so the window asks "Confirm it's you" first (ConfirmItsYou), and once an export is ready the same
     * window downloads it for a browser that has not confirmed yet.
     */
    public function exportDataAction(): Action
    {
        $ready = fn (): ?AccountExport => ($export = app(AccountExports::class)->latest($this->account()))?->downloadable() === true ? $export : null;

        return Action::make('exportData')->label('Export my data')
            ->modalHeading(fn (): string => $ready() !== null ? __('Download your export?') : __('Export my data?'))
            // The email only says it is ready; the download is here, after "Confirm it's you" (SW-03).
            ->modalDescription(fn (): string => trim(($ready() !== null ? '' : __('One ZIP with your recordings, their transcripts, the screens and your projects\' files and notes. We email you when it is ready, and you download it here for 24 hours.')
                // Only the server's operator has these, so nobody else reads about them.
                .(ConsoleAccess::operator() ? ' '.__('The finished runs of “Compare engines” are in it too.') : ''))
                .(ConfirmItsYou::done() ? '' : ' '.ConfirmItsYou::line())))
            ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
            ->schema([ConfirmItsYou::field()])
            ->modalSubmitActionLabel(fn (): string => $ready() !== null ? __('Download') : __('Make the export'))
            ->action(function (array $data, Schema $schema) use ($ready): void {
                ConfirmItsYou::confirm($data, $schema);
                $export = $ready();
                if ($export !== null) {
                    $this->redirect((string) $export->downloadUrl());

                    return;
                }
                app(AccountExports::class)->start($this->account());
                Notification::make()->title(__('Making your export'))->body(__('We email you when it is ready.'))->success()->send();
            });
    }

    /** Privacy & data › Support access: let support look for a while, or stop now. */
    public function supportAccessAction(): Action
    {
        return Action::make('supportAccess')->label('Support access')
            ->modalHeading('Support access')->modalWidth('md')
            ->modalDescription('Support never sees your recordings. To help with one, you can let support look for a while. Every look is in your activity log.')
            ->schema(fn (): array => $this->account()->support_access_until?->isFuture() === true ? [] : [
                Select::make('hours')->label('For')->required()->selectablePlaceholder(false)->default('24')
                    ->options(['1' => '1 hour', '24' => '1 day', '168' => '7 days']),
            ])
            ->modalSubmitActionLabel(fn (): string => $this->account()->support_access_until?->isFuture() === true ? 'Stop now' : 'Let support look')
            ->action(function (array $data): void {
                $user = $this->account();
                if ($user->support_access_until?->isFuture() === true) {
                    $user->forceFill(['support_access_until' => null])->save();
                    app(AuditLog::class)->record('support_access_ended', $user->id, $user, 'Support access turned off');
                    Notification::make()->title('Support access is off')->success()->send();

                    return;
                }
                $hours = in_array((int) ($data['hours'] ?? 0), [1, 24, 168], true) ? (int) $data['hours'] : 24;
                $user->forceFill(['support_access_until' => now()->addHours($hours)])->save();
                app(AuditLog::class)->record('support_access_granted', $user->id, $user, "Support access on for {$hours} h");
                Notification::make()->title('Support can look until '.Formats::shortDate($user->support_access_until).', '.Formats::time($user->support_access_until))->success()->send();
            });
    }
}
