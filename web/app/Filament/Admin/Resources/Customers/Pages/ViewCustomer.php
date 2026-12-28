<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Customers\Pages;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Support\OverridesForm;
use App\Filament\Admin\Widgets\CustomerUsageChart;
use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\NoticeTargets;
use App\Models\AdminNote;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Scopes\WorkspaceScope;
use App\Models\StorageBonus;
use App\Models\Transcript;
use App\Models\User;
use App\Models\UserAddon;
use App\Models\Workspace;
use App\Services\AuditLog;
use App\Services\Deletions\RestoredAccounts;
use App\Services\Entitlements\Entitlements;
use App\Services\Staff\Customers;
use App\Services\Staff\StaffAccess;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageAddons;
use App\Services\Storage\StorageAdmin;
use App\Services\Storage\StorageMeter;
use App\Services\Workspaces\TestWorkspaces;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * One customer on the admin panel (since v1.6, P2.2): this month's usage with a chart, devices (Revoke), workspaces, the
 * plan with the person's own features and limits and the plan's end, staff notes, what the audit log says about them,
 * and the support actions. Recordings and transcripts are never shown, unless the person turned on Support access in
 * their profile: then, until its end, staff may open them and every look is in the audit log.
 *
 * @property User $record
 */
class ViewCustomer extends ViewRecord
{
    protected static string $resource = CustomerResource::class;

    public function getTitle(): string
    {
        return $this->customer()->name;
    }

    public function getSubheading(): string
    {
        $user = $this->customer();

        return $user->email.' · '.Customers::status($user).' · signed up '.$user->created_at?->format('M j, Y')
            .(TestWorkspaces::isPerson($user->id) ? ' · Test account, in no customer number' : '');
    }

    protected function getHeaderWidgets(): array
    {
        return [CustomerUsageChart::make(['userId' => $this->customer()->id])];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.admin.customer')->viewData(fn (): array => $this->viewData()),
        ]);
    }

    protected function getHeaderActions(): array
    {
        $manage = fn (): bool => StaffAccess::can('customers.manage');
        $support = fn (): bool => StaffAccess::can('customers.support');
        $notStaff = fn (): bool => ! $this->customer()->is_super_admin && ! StaffAccess::isStaff($this->customer());

        return [
            Action::make('changePlan')->label('Change plan')->icon(Heroicon::OutlinedArrowsRightLeft)
                ->authorize($manage)
                // Since 2.0.0-ap: what happens to a plan change waiting to start in the workspace.
                ->modalDescription(fn (): string => 'Their own workspace goes on the plan at once. With an end date it goes back to the default plan then.'
                    .(($warning = app(Customers::class)->waitingWarning($this->customer())) !== null ? ' '.$warning : ''))
                ->fillForm(fn (): array => ['plan_id' => app(Customers::class)->plan($this->customer())->id, 'until' => $this->homeWorkspace()?->plan_expires_at])
                ->schema([
                    Select::make('plan_id')->label('Plan')->required()->selectablePlaceholder(false)
                        ->options(fn (): array => Plan::query()->orderBy('sort_order')->orderBy('id')->pluck('name', 'id')->all()),
                    DateTimePicker::make('until')->label('Until (optional)')->seconds(false),
                    ConfirmItsYou::field(),
                ])
                ->action(function (array $data, Schema $schema): void {
                    ConfirmItsYou::confirm($data, $schema);
                    $plan = Plan::query()->findOrFail((int) $data['plan_id']);
                    $until = filled($data['until'] ?? null) ? Carbon::parse((string) $data['until']) : null;
                    $done = app(Customers::class)->changePlan($this->customer(), $plan, $until, $this->staff());
                    Notification::make()->title($done ? "On {$plan->name} now" : 'This person has no workspace of their own')->{$done ? 'success' : 'danger'}()->send();
                }),
            Action::make('overrides')->label('Features and limits')->icon(Heroicon::OutlinedAdjustmentsHorizontal)->color('gray')
                ->authorize($manage)
                ->modalDescription('For this person only, on top of their workspace\'s plan. "The plan\'s" keeps what the plan says.')
                ->fillForm(fn (): array => OverridesForm::toForm($this->customer()))
                ->schema(fn (): array => [...OverridesForm::fields(), ConfirmItsYou::field()])
                ->action(function (array $data, Schema $schema): void {
                    ConfirmItsYou::confirm($data, $schema);
                    unset($data['proof']);
                    $user = $this->customer();
                    $user->forceFill(['entitlement_overrides' => OverridesForm::fromForm($data)])->save();
                    app(Entitlements::class)->forget();
                    app(AuditLog::class)->record('entitlements_changed', $this->staff()->id, $user, 'Features and limits changed for '.Str::limit($user->email, 120, ''));
                    Notification::make()->title('Saved')->success()->send();
                }),
            // Since STO-B (docs/PLAN_STORAGE.md §6): the person's storage; sizes and counts only, never content.
            ActionGroup::make([
                Action::make('storageBonus')->label('Give bonus storage')->icon(Heroicon::OutlinedGift)
                    ->authorize($manage)
                    ->modalDescription('On top of their plan, until the date you pick (or for good). The reason is kept with it and in the activity log.')
                    ->schema([
                        TextInput::make('gb')->label('Storage (GB)')->numeric()->required()->minValue(0.1)->maxValue(100000)->step(0.5),
                        DateTimePicker::make('until')->label('Until (optional)')->minDate(now())->seconds(false),
                        TextInput::make('reason')->label('Reason')->required()->maxLength(500),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $until = filled($data['until'] ?? null) ? Carbon::parse((string) $data['until']) : null;
                        app(StorageAdmin::class)->giveBonus($this->customer(), (float) $data['gb'], $until, (string) $data['reason'], $this->staff());
                        Notification::make()->title('Bonus storage given')->success()->send();
                    }),
                Action::make('storageLimit')->label('Change storage limit')->icon(Heroicon::OutlinedCircleStack)
                    ->authorize($manage)
                    ->modalDescription('For this person only, instead of their plan\'s storage. Lowering it below what they use deletes nothing: their account is full until they free up space.')
                    ->fillForm(fn (): array => ['gb' => $this->storageLimitText()])
                    ->schema([
                        TextInput::make('gb')->label('Storage limit (GB)')->placeholder('The plan\'s')->maxLength(12)
                            ->helperText('A number of GB, "none" for Unlimited, or empty for the plan\'s.')
                            ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                $value = trim((string) $value);
                                if ($value !== '' && strtolower($value) !== 'none' && (! is_numeric($value) || (float) $value < 0 || (float) $value > 1000000)) {
                                    $fail('Write a number of GB, "none" for Unlimited, or leave it empty.');
                                }
                            }),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        app(StorageAdmin::class)->setLimit($this->customer(), isset($data['gb']) ? (string) $data['gb'] : null, $this->staff());
                        Notification::make()->title('Storage limit saved')->success()->send();
                    }),
                Action::make('storageReminder')->label('Send a storage reminder')->icon(Heroicon::OutlinedBellAlert)
                    ->authorize($manage)
                    ->requiresConfirmation()
                    ->modalDescription('A notification on their devices and an email about how full their storage is, now.')
                    ->action(function (): void {
                        $sent = app(StorageAdmin::class)->sendReminder($this->customer(), $this->staff());
                        Notification::make()->title($sent ? 'Reminder sent' : 'Their storage is not near full: nothing to remind')->{$sent ? 'success' : 'warning'}()->send();
                    }),
                // Since STO-D: a storage add-on ended now, as a refund or otherwise; nothing they stored is deleted.
                Action::make('storageAddonEnd')->label('End a storage add-on')->icon(Heroicon::OutlinedReceiptRefund)
                    ->authorize(fn (): bool => StaffAccess::can('upgrades.manage'))
                    ->visible(fn (): bool => UserAddon::query()->where('user_id', $this->customer()->id)->running()->exists())
                    ->modalDescription('It stops counting at once. Nothing they stored is deleted: if they are over their storage, new recordings wait until they free up space.')
                    ->schema([
                        Select::make('addon')->label('Add-on')->required()->selectablePlaceholder(false)
                            ->options(fn (): array => UserAddon::query()->where('user_id', $this->customer()->id)->running()->orderBy('ends_at')->get()
                                ->mapWithKeys(fn (UserAddon $a): array => [$a->id => StorageAddons::label($a->bytes).($a->ends_at !== null ? ' until '.$a->ends_at->format('M j, Y') : '')])->all()),
                        Select::make('reason')->label('Why')->required()->selectablePlaceholder(false)->default('refunded')
                            ->options(['refunded' => 'Refunded', 'ended' => 'Ended for another reason']),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $addon = UserAddon::query()->where('user_id', $this->customer()->id)->findOrFail((int) $data['addon']);
                        app(StorageAddons::class)->end($addon, $this->staff(), (string) $data['reason']);
                        Notification::make()->title('Storage add-on ended')->success()->send();
                    }),
            ])->label('Storage')->icon(Heroicon::OutlinedCircleStack)->button()->color('gray'),
            Action::make('addNote')->label('Add note')->icon(Heroicon::OutlinedChatBubbleBottomCenterText)->color('gray')
                ->authorize($manage)
                ->modalDescription('For staff only; the person never sees it.')
                ->schema([Textarea::make('body')->label('Note')->required()->maxLength(5000)->rows(4)])
                ->action(function (array $data): void {
                    app(Customers::class)->addNote($this->customer(), $this->staff(), (string) $data['body']);
                    Notification::make()->title('Note added')->success()->send();
                }),
            ActionGroup::make([
                Action::make('resendVerification')->label('Send the confirmation email again')->icon(Heroicon::OutlinedEnvelope)
                    ->authorize($support)
                    ->visible(fn (): bool => $this->customer()->email_verified_at === null)
                    ->requiresConfirmation()
                    ->action(function (): void {
                        app(Customers::class)->resendVerification($this->customer(), $this->staff());
                        Notification::make()->title('Sent')->success()->send();
                    }),
                Action::make('resetTwoFactor')->label('Reset two-step sign-in')->icon(Heroicon::OutlinedKey)
                    ->authorize($support)
                    ->visible(fn (): bool => $this->customer()->hasTwoFactor() && $notStaff())
                    ->requiresConfirmation()
                    ->modalDescription('For someone who lost their authenticator and recovery codes: they sign in with their password alone and can set it up again. Make sure it is really them first.')
                    ->schema([ConfirmItsYou::field()])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        app(Customers::class)->resetTwoFactor($this->customer(), $this->staff());
                        Notification::make()->title('Two-step sign-in is off for them now')->success()->send();
                    }),
                Action::make('signOutEverywhere')->label('Sign out every device')->icon(Heroicon::OutlinedArrowRightStartOnRectangle)
                    ->authorize($support)
                    ->requiresConfirmation()
                    ->modalDescription('Every phone, computer, browser and connected app of theirs is signed out. They can sign in again.')
                    ->schema([ConfirmItsYou::field()])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $count = app(Customers::class)->signOutEverywhere($this->customer(), $this->staff());
                        Notification::make()->title($count === 1 ? '1 device signed out' : "{$count} devices signed out")->success()->send();
                    }),
                Action::make('suspend')->label(fn (): string => $this->customer()->isSuspended() ? 'Restore' : 'Suspend')
                    ->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                    ->authorize($manage)
                    ->visible($notStaff)
                    ->modalDescription(fn (): string => match (true) {
                        app(RestoredAccounts::class)->isClosed($this->customer()) => RestoredAccounts::notice($this->customer()),
                        $this->customer()->isSuspended() => 'They can sign in again and their devices work again.',
                        default => 'They cannot sign in anywhere, and their phones and computers are refused on every call until you restore them.',
                    })
                    ->schema(fn (): array => [...($this->customer()->isSuspended() ? [] : [TextInput::make('reason')->label('Why (for you)')->maxLength(500)]), ConfirmItsYou::field()])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        $on = ! $this->customer()->isSuspended();
                        $stays = app(Customers::class)->suspend($this->customer(), $on, $data['reason'] ?? null, $this->staff());
                        $stays === null ? Notification::make()->title($on ? 'Suspended' : 'Restored')->success()->send()
                            : Notification::make()->title('This account stays closed')->body($stays)->danger()->persistent()->send();
                    }),
                Action::make('delete')->label('Delete account')->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->authorize(fn (): bool => StaffAccess::can('customers.delete'))
                    ->visible(fn (): bool => $notStaff() && ! $this->customer()->isBeingDeleted())
                    ->requiresConfirmation()
                    ->modalHeading('Delete this account?')
                    ->modalDescription('As if they asked for it: they are signed out everywhere, get an email with the date, and everything only they own is erased after 7 days. Signing in before then and choosing "Keep my account" cancels it.')
                    ->schema([ConfirmItsYou::field()])
                    ->action(function (array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        try {
                            $when = app(Customers::class)->delete($this->customer(), $this->staff());
                            Notification::make()->title('Erased on '.$when->format('M j, Y'))->success()->send();
                        } catch (ApiError $e) {
                            Notification::make()->title($e->getMessage())->url(NoticeTargets::forError($e))->danger()->send();
                        }
                    }),
            ])->label('Support')->icon(Heroicon::OutlinedLifebuoy)->button()->color('gray'),
        ];
    }

    /** Revoke one of their devices (from the devices list): it stops working at once and its row stays. */
    public function revokeDeviceAction(): Action
    {
        return Action::make('revokeDevice')
            ->authorize(fn (): bool => StaffAccess::can('customers.support'))
            ->requiresConfirmation()->color('danger')
            ->modalHeading('Revoke this device?')
            ->modalDescription('It stops working at once and asks to sign in again. Its past recordings stay.')
            ->modalSubmitActionLabel('Revoke')
            ->schema([ConfirmItsYou::field()])
            ->action(function (array $arguments, array $data, Schema $schema): void {
                ConfirmItsYou::confirm($data, $schema);
                $device = Device::query()->withoutGlobalScopes()->where('user_id', $this->customer()->id)->whereKey((string) ($arguments['device'] ?? ''))->firstOrFail();
                if ($device->signed_out_at === null) {
                    $device->signOut('admin', $this->staff()->id);
                }
                Notification::make()->title('Revoked: '.$device->readableName())->success()->send();
            });
    }

    /**
     * Opens one recording's transcript while the person lets support look (Profile → Support access). Every look is in
     * the audit log, theirs to see too.
     */
    public function openRecordingAction(): Action
    {
        return Action::make('openRecording')
            ->authorize(fn (): bool => StaffAccess::can('customers.support') && Customers::supportAccess($this->customer()))
            ->modalHeading(fn (array $arguments): string => $this->supportSession($arguments)->outsideTitle())
            ->mountUsing(function (array $arguments): void {
                $session = $this->supportSession($arguments);
                app(AuditLog::class)->record('support_content_viewed', $this->staff()->id, $session, 'Support opened "'.Str::limit($session->outsideTitle(), 80, '…').'" of '.Str::limit($this->customer()->email, 100, ''), ['customer_id' => $this->customer()->id]);
            })
            ->modalContent(function (array $arguments): HtmlString {
                $session = $this->supportSession($arguments);
                $text = (string) (Transcript::query()->where('capture_session_id', $session->id)->where('kind', TranscriptKind::Final)
                    ->where('status', TranscriptStatus::Completed)->latest('created_at')->value('text') ?? '');

                return new HtmlString('<div style="white-space:pre-wrap;max-height:60vh;overflow:auto" dir="auto">'.e($text !== '' ? $text : 'No transcript yet.').'</div>');
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /** @param  array<string, mixed>  $arguments */
    private function supportSession(array $arguments): CaptureSession
    {
        abort_unless(StaffAccess::can('customers.support') && Customers::supportAccess($this->customer()), 403);

        return CaptureSession::acrossPeople()->withoutGlobalScope(WorkspaceScope::class)
            ->where('user_id', $this->customer()->id)->whereKey((string) ($arguments['session'] ?? ''))->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function viewData(): array
    {
        $user = $this->customer();
        $customers = app(Customers::class);
        $memberships = DB::table('workspace_user')->where('user_id', $user->id)->get(['workspace_id', 'role'])->keyBy('workspace_id');
        $support = Customers::supportAccess($user);

        return [
            'stats' => $customers->stats($user),
            'plan' => $customers->plan($user),
            'planUntil' => $this->homeWorkspace()?->plan_expires_at,
            'overrides' => OverridesForm::summary($user),
            'devices' => Device::query()->withoutGlobalScopes()->where('user_id', $user->id)->orderByDesc('last_seen_at')->limit(50)->get(),
            'workspaces' => Workspace::query()->with('plan')->withCount('members')->whereIn('id', $memberships->keys()->all())->orderBy('id')->get()
                ->map(fn (Workspace $w): array => ['name' => $w->name, 'role' => ucfirst((string) $memberships[$w->id]->role), 'plan' => $w->plan->name, 'members' => (int) $w->getAttribute('members_count')]),
            'notes' => AdminNote::query()->with('author:id,name')->where('user_id', $user->id)->latest()->limit(50)->get(),
            'audit' => AuditEvent::query()->where(fn ($q) => $q->where('user_id', $user->id)->orWhere(fn ($r) => $r->where('subject_type', 'user')->where('subject_id', (string) $user->id)))
                ->latest('id')->limit(30)->get(),
            'support' => $support,
            'supportUntil' => $user->support_access_until,
            'recordings' => $support && StaffAccess::can('customers.support')
                ? CaptureSession::acrossPeople()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', $user->id)->latest('started_at')->limit(30)->get()
                : collect(),
            'canSupport' => StaffAccess::can('customers.support'),
            'storage' => $this->storageData(),
        ];
    }

    /** @return array<string, mixed> Storage: used of total, by part, the level, the bonuses (sizes and counts only) */
    private function storageData(): array
    {
        $user = $this->customer();
        $account = app(StorageAccount::class);
        $parts = app(StorageMeter::class)->count($user->id);
        $total = $account->totalBytes($user->id);

        return [
            'used' => $parts['total'],
            'total' => $total,
            'percent' => StorageAccount::percent($parts['total'], $total),
            'parts' => $parts,
            'level' => $account->level($parts['total'], $total),
            'plan' => $account->planBytes($user->id),
            'bonus' => $account->bonusBytes($user->id),
            'addons' => $account->addonBytes($user->id),
            'recordings' => (int) DB::table('capture_sessions')->where('user_id', $user->id)->whereNull('deleted_at')->count(),
            'bonuses' => StorageBonus::query()->with('grantedBy:id,name')->where('user_id', $user->id)->latest('id')->limit(20)->get(),
            // Since STO-D: the storage add-ons they bought, newest first.
            'addonList' => UserAddon::query()->with('pack:id,name')->where('user_id', $user->id)->latest('id')->limit(20)->get(),
            'own' => array_key_exists('storage_bytes', app(Entitlements::class)->overrides($user->id)['limits']),
        ];
    }

    /** The person's own storage limit as the form writes it: GB, "none", or empty for the plan's. */
    private function storageLimitText(): ?string
    {
        $limits = app(Entitlements::class)->overrides($this->customer()->id)['limits'];
        if (! array_key_exists('storage_bytes', $limits)) {
            return null;
        }

        return $limits['storage_bytes'] === null ? 'none' : (string) round((int) $limits['storage_bytes'] / StorageAdmin::GB, 2);
    }

    private function customer(): User
    {
        /** @var User $user */
        $user = $this->getRecord();

        return $user;
    }

    private function homeWorkspace(): ?Workspace
    {
        $id = app(Customers::class)->homeWorkspaceId($this->customer());

        return $id === null ? null : Workspace::query()->find($id);
    }

    private function staff(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
