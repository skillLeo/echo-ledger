<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Exceptions\ApiError;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\Staff\StaffAccess;
use App\Services\Storage\StorageAddons;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Admin panel → Upgrade requests (since v1.6, P1.4; the inbox since P2.4): who asked for which plan, what they are on
 * now, and their message. Staff approve a request (the plan, until a date or not, with an optional word) or decline it
 * with a reply; the person gets an email and an activity item either way. Nothing of anyone's recordings is shown.
 *
 * Since v1.7 (docs/API.md "Payment receipts") each request shows its reference code, stage, amount due, the
 * transaction ID and payer name, and the receipts (a picture opens full size, a PDF downloads); requests in review come
 * first, the oldest receipt at the top. Staff may also ask for a new receipt with a note. Approve, decline and ask run
 * under the request's lock: one decided meanwhile says so instead.
 *
 * Since STO-D requests for storage add-ons come here too ("+5 GB storage"): approving one adds the storage until the
 * end of its month or year (or a date staff choose), without touching the plan (App\Services\Storage\StorageAddons).
 */
class UpgradeRequestsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowTrendingUp;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ArrowTrendingUp;

    protected static string|UnitEnum|null $navigationGroup = 'Plans';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Upgrade requests';

    protected static ?string $slug = 'upgrade-requests';

    public static function canAccess(): bool
    {
        return StaffAccess::can('upgrades.manage');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = UpgradeRequest::query()->where('status', UpgradeRequest::PENDING)->count();

        return $count > 0 ? (string) $count : null;
    }

    /**
     * When the approved plan ends unless staff choose otherwise: after a promo code's months, else (since QA-M01) a
     * month after it starts for a plan with a price; a free plan has no end. From when the plan starts (since 2.0.0-ap a
     * lower plan starts when the paid one ends).
     */
    private static function defaultUntil(UpgradeRequest $request, ?string $planKey = null): ?string
    {
        $months = $request->promo_code !== null ? PromoCode::query()->where('code', $request->promo_code)->value('months') : null;
        $plan = Plan::query()->where('key', $planKey ?? $request->plan)->first();
        if ($months === null && ($plan === null || $plan->costsNothing())) {
            return null;
        }

        return UpgradeRequests::startsAt($request, $plan?->key)->copy()->addMonths($months !== null ? (int) $months : 1)->format('Y-m-d H:i');
    }

    /** Whether [$planKey] has a price, so its approval needs an end date (QA-M01). */
    private static function paid(mixed $planKey): bool
    {
        $plan = is_string($planKey) && $planKey !== '' ? Plan::query()->where('key', $planKey)->first() : null;

        return $plan instanceof Plan && ! $plan->costsNothing();
    }

    /** "No end date" counts only for staff who may change customers' plans (the Admin role and the super admin). */
    private static function noEndDate(mixed $chosen): bool
    {
        return (bool) $chosen && StaffAccess::can('customers.manage');
    }

    public function getSubheading(): ?string
    {
        return 'People who asked for a plan or more storage. Requests with a receipt come first. Approve once you see the payment in the bank; the plan or the storage is on at once.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    /** The stage names staff read, and their badge colours. */
    public const STAGES = [
        UpgradeRequest::STAGE_IN_REVIEW => ['In review', 'info'],
        UpgradeRequest::STAGE_NEEDS_RECEIPT => ['New receipt asked', 'warning'],
        UpgradeRequest::STAGE_AWAITING_PAYMENT => ['Waiting for payment', 'gray'],
        UpgradeRequest::STAGE_APPROVED => ['Approved', 'success'],
        UpgradeRequest::STAGE_DECLINED => ['Declined', 'danger'],
        UpgradeRequest::STAGE_CANCELLED => ['Cancelled', 'gray'],
    ];

    /**
     * Requests in review first (oldest receipt first), then new receipts asked, waiting for payment, decided.
     *
     * @param  Builder<UpgradeRequest>  $query
     * @return Builder<UpgradeRequest>
     */
    private static function byStage(Builder $query): Builder
    {
        $inReview = "status = 'pending' AND cancelled_at IS NULL AND paid_at IS NOT NULL AND (proof_requested_at IS NULL OR proof_requested_at <= paid_at)";

        return $query
            ->orderByRaw("CASE WHEN {$inReview} THEN 0 WHEN status = 'pending' AND cancelled_at IS NULL AND proof_requested_at IS NOT NULL THEN 1 WHEN status = 'pending' AND cancelled_at IS NULL THEN 2 ELSE 3 END")
            ->orderByRaw("CASE WHEN {$inReview} THEN paid_at END ASC")
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * Only the requests at [$stage].
     *
     * @param  Builder<UpgradeRequest>  $query
     * @return Builder<UpgradeRequest>
     */
    private static function atStage(Builder $query, string $stage): Builder
    {
        $open = fn (Builder $q): Builder => $q->where('status', UpgradeRequest::PENDING)->whereNull('cancelled_at');

        return match ($stage) {
            UpgradeRequest::STAGE_IN_REVIEW => $open($query)->whereNotNull('paid_at')
                ->where(fn (Builder $q) => $q->whereNull('proof_requested_at')->orWhereColumn('proof_requested_at', '<=', 'paid_at')),
            UpgradeRequest::STAGE_NEEDS_RECEIPT => $open($query)->whereNotNull('proof_requested_at')
                ->where(fn (Builder $q) => $q->whereNull('paid_at')->orWhereColumn('proof_requested_at', '>', 'paid_at')),
            UpgradeRequest::STAGE_AWAITING_PAYMENT => $open($query)->whereNull('paid_at')->whereNull('proof_requested_at'),
            UpgradeRequest::STAGE_APPROVED => $query->where('status', UpgradeRequest::APPROVED),
            UpgradeRequest::STAGE_CANCELLED => $query->whereNotNull('cancelled_at'),
            UpgradeRequest::STAGE_DECLINED => $query->where('status', UpgradeRequest::DECLINED)->whereNull('cancelled_at'),
            default => $query,
        };
    }

    /** Runs a decision; one already made by someone else (or a cancel) is said in a notice instead. */
    private static function decide(callable $decision): bool
    {
        try {
            $decision();

            return true;
        } catch (ApiError $e) {
            Notification::make()->title(e($e->getMessage()))->danger()->send();

            return false;
        }
    }

    public function table(Table $table): Table
    {
        $plans = fn (): array => Plan::query()->orderBy('sort_order')->orderBy('id')->pluck('name', 'key')->all();
        $current = fn (UpgradeRequest $r): string => app(Entitlements::class)->plan($r->workspace_id)->name;

        return $table
            // The person's language and zone too: the emails a decision sends are written in them (MailDates).
            ->query(fn () => UpgradeRequest::query()->with(['user:id,name,email,timezone,console_preferences', 'proofs']))
            ->defaultSort(fn (Builder $query): Builder => self::byStage($query))
            ->columns([
                TextColumn::make('user.name')->label('Person')->description(fn (UpgradeRequest $r): string => $r->user->email)->searchable(['name', 'email']),
                TextColumn::make('current')->label('On now')->state($current),
                // Since STO-D: a storage add-on reads "+5 GB storage" and its period.
                TextColumn::make('plan')->label('Asks for')->badge()
                    ->formatStateUsing(fn (string $state, UpgradeRequest $r): string => $r->isStorage() ? UpgradeRequests::subjectName($r) : ($plans()[$state] ?? $state))
                    ->color(fn (UpgradeRequest $r): string => $r->isStorage() ? 'info' : 'primary')
                    ->description(fn (UpgradeRequest $r): ?string => match (true) {
                        $r->isStorage() => $r->addon_period === 'year' ? 'A year' : 'A month',
                        // Since 2.0.0-ap: a lower plan, and when it starts once approved ahead.
                        UpgradeRequests::waitsToStart($r) => 'Lower plan, from '.$r->starts_at?->format('M j, Y'),
                        $r->direction === UpgradeRequest::LOWER => 'Lower plan',
                        default => null,
                    }),
                // Since v1.7: the code the customer writes in the transfer's note, and where the request is.
                TextColumn::make('reference_code')->label('Reference')->fontFamily('mono')->copyable()->searchable()->placeholder('—'),
                TextColumn::make('stage')->label('Stage')->badge()->state(fn (UpgradeRequest $r): string => $r->stage())
                    ->formatStateUsing(fn (string $state): string => self::STAGES[$state][0] ?? $state)
                    ->color(fn (string $state): string => self::STAGES[$state][1] ?? 'gray')
                    ->description(fn (UpgradeRequest $r): ?string => $r->stage() === UpgradeRequest::STAGE_NEEDS_RECEIPT ? $r->proof_request_note : null),
                // Since v1.6.2: the promo code and what is to be paid after it.
                // Since PR-H06 "Student" for the student offer's price.
                TextColumn::make('promo_code')->label('Code')->fontFamily('mono')->placeholder('—')
                    ->state(fn (UpgradeRequest $r): ?string => $r->promo_code ?? ($r->offer === 'student' ? 'Student' : null))
                    ->description(fn (UpgradeRequest $r): ?string => $r->percent !== null ? $r->percent.' % off' : null),
                TextColumn::make('amount_due')->label('To pay')->placeholder('—')
                    ->state(fn (UpgradeRequest $r): ?string => $r->amount_due_pkr !== null ? Plan::rupees($r->amount_due_pkr) : $r->amount_due),
                TextColumn::make('payment_reference')->label('Transaction ID')->fontFamily('mono')->copyable()->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('payment_reference', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], strtoupper((string) preg_replace('/\s+/', '', $search))).'%'))
                    ->description(fn (UpgradeRequest $r): ?string => $r->payer_name !== null ? 'From '.$r->payer_name : null),
                ViewColumn::make('receipts')->label('Receipts')->view('filament.admin.upgrade-receipts'),
                TextColumn::make('message')->limit(80)->placeholder('—')->wrap(),
                TextColumn::make('status')->badge()->color(fn (string $state): string => match ($state) {
                    UpgradeRequest::APPROVED => 'success', UpgradeRequest::DECLINED => 'danger', default => 'warning',
                })->formatStateUsing(fn (string $state): string => ucfirst($state)),
                TextColumn::make('created_at')->label('Asked')->since(),
                TextColumn::make('decided_at')->label('Decided')->since()->placeholder('—')
                    ->description(fn (UpgradeRequest $r): ?string => match (true) {
                        // Since 2.0.0-ap: a plan change approved to start later.
                        UpgradeRequests::waitsToStart($r) => 'Starts '.$r->starts_at?->format('M j, Y').($r->approved_until !== null ? ', until '.$r->approved_until->format('M j, Y') : ''),
                        $r->approved_until !== null => 'Until '.$r->approved_until->format('M j, Y'),
                        default => $r->reply,
                    }),
            ])
            ->filters([
                SelectFilter::make('status')->options([UpgradeRequest::PENDING => 'Waiting', UpgradeRequest::APPROVED => 'Approved', UpgradeRequest::DECLINED => 'Declined'])
                    ->default(UpgradeRequest::PENDING),
                SelectFilter::make('kind')->label('For')->options([UpgradeRequest::KIND_PLAN => 'A plan', UpgradeRequest::KIND_STORAGE => 'Storage']),
                SelectFilter::make('stage')->label('Stage')->options(collect(self::STAGES)->map(fn (array $s): string => $s[0])->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? self::atStage($query, (string) $data['value']) : $query),
            ])
            ->recordActions([
                Action::make('customer')->label('Customer')->icon(Heroicon::OutlinedUser)->color('gray')
                    ->visible(fn (): bool => StaffAccess::can('customers.view'))
                    ->url(fn (UpgradeRequest $r): string => ViewCustomer::getUrl(['record' => $r->user_id], panel: 'admin')),
                Action::make('approve')->label('Approve')->icon(Heroicon::OutlinedCheck)->color('success')
                    ->authorize(fn (): bool => StaffAccess::can('upgrades.manage'))
                    ->visible(fn (UpgradeRequest $r): bool => ! $r->isDecided())
                    ->modalDescription(fn (UpgradeRequest $r): string => match (true) {
                        // Since 2.0.0-ap: a lower plan while the paid one runs starts when that ends.
                        ! $r->isStorage() && UpgradeRequests::startsAt($r)->isFuture() => 'A lower plan: it starts on '.UpgradeRequests::startsAt($r)->format('M j, Y H:i')
                            .', when their current plan ends (no gap, no overlap), until the date below. Until then they keep the plan they are on. Nothing is deleted.',
                        ! $r->isStorage() => 'The person\'s workspace goes on the plan at once. With an end date it goes back to the default plan then.',
                        app(StorageAddons::class)->startsAt($r)->isFuture() => 'A renewal: the storage carries on from '.app(StorageAddons::class)->startsAt($r)->format('M j, Y H:i')
                            .', when their current add-on of this size ends (no gap, no overlap), until the date below. Their plan does not change.',
                        default => 'The storage is added to the person\'s account at once, on top of their plan, until the date below. Their plan does not change.',
                    })
                    // With a promo code the plan lasts the code's months unless staff choose otherwise; storage lasts its
                    // month or year from its start (a renewal starts when the current add-on ends).
                    ->fillForm(fn (UpgradeRequest $r): array => $r->isStorage()
                        ? ['until' => app(StorageAddons::class)->defaultUntil($r)->format('Y-m-d H:i')]
                        : ['plan' => $r->plan, 'until' => self::defaultUntil($r), 'no_end_date' => false])
                    ->schema(fn (UpgradeRequest $record): array => [
                        ...($record->isStorage() ? [] : [Select::make('plan')->required()->options(fn (): array => Plan::query()->whereNull('archived_at')->orderBy('sort_order')->orderBy('id')->pluck('name', 'key')->all())->selectablePlaceholder(false)
                            ->live()->afterStateUpdated(fn (Set $set, ?string $state) => $set('until', self::defaultUntil($record, $state)))]),
                        // Since QA-M01 a plan with a price always gets an end date, a month from its start unless changed.
                        DateTimePicker::make('until')
                            ->label(fn (Get $get): string => $record->isStorage() || self::paid($get('plan')) ? 'Until' : 'Until (optional)')
                            ->required(fn (Get $get): bool => $record->isStorage() || (self::paid($get('plan')) && ! self::noEndDate($get('no_end_date'))))
                            ->hidden(fn (Get $get): bool => ! $record->isStorage() && self::paid($get('plan')) && self::noEndDate($get('no_end_date')))
                            ->helperText(fn (Get $get): ?string => ! $record->isStorage() && self::paid($get('plan')) ? 'The plan ends then and they go back to the default plan. They can renew before.' : null)
                            ->minDate($record->isStorage() ? app(StorageAddons::class)->startsAt($record) : UpgradeRequests::startsAt($record))->seconds(false),
                        ...($record->isStorage() ? [] : [Toggle::make('no_end_date')->label('No end date')->live()
                            ->helperText('Only for a plan you give on purpose. It stays on until someone changes it, and the activity log records who chose this.')
                            ->visible(fn (Get $get): bool => StaffAccess::can('customers.manage') && self::paid($get('plan')))]),
                        Textarea::make('message')->label('A word to them (optional)')->maxLength(1000)->rows(2)
                            ->helperText('Sent with the good news by email and shown in their apps.'),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (UpgradeRequest $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        /** @var User $admin */
                        $admin = auth()->user();
                        $noEnd = self::noEndDate($data['no_end_date'] ?? false);
                        $until = ! $noEnd && filled($data['until'] ?? null) ? Carbon::parse((string) $data['until']) : null;
                        $approve = $record->isStorage()
                            ? fn () => app(StorageAddons::class)->approve($record, $admin, $until, $data['message'] ?? null)
                            : fn () => app(UpgradeRequests::class)->approve($record, $admin, (string) $data['plan'], $until, $data['message'] ?? null, $noEnd);
                        if (self::decide($approve)) {
                            Notification::make()->title(e("Approved for {$record->user->email}"))->url(ViewCustomer::getUrl(['record' => $record->user], panel: 'admin'))->success()->send();
                        }
                    }),
                // Since v1.7: the receipt does not show the payment; the request stays open for another round of files.
                Action::make('askReceipt')->label('Ask for a new receipt')->icon(Heroicon::OutlinedDocumentMagnifyingGlass)->color('warning')
                    ->authorize(fn (): bool => StaffAccess::can('upgrades.manage'))
                    ->visible(fn (UpgradeRequest $r): bool => ! $r->isDecided())
                    ->modalDescription('The request stays open. The person gets an email and a notice with your note, and can send up to 3 more files.')
                    ->schema([Textarea::make('note')->label('What is needed')->required()->maxLength(500)->rows(3)
                        ->placeholder('The receipt is cut off, so we can\'t see the amount and the date. Please add the full receipt.'),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (UpgradeRequest $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        /** @var User $admin */
                        $admin = auth()->user();
                        if (self::decide(fn () => app(PaymentProofs::class)->requestNewReceipt($record, $admin, (string) $data['note']))) {
                            Notification::make()->title(e("New receipt asked from {$record->user->email}"))->success()->send();
                        }
                    }),
                Action::make('decline')->label('Decline')->icon(Heroicon::OutlinedXMark)->color('danger')
                    ->authorize(fn (): bool => StaffAccess::can('upgrades.manage'))
                    ->visible(fn (UpgradeRequest $r): bool => ! $r->isDecided())
                    ->schema([Textarea::make('reply')->label('Reason')->required()->maxLength(1000)->rows(3)
                        ->placeholder('We couldn\'t match this receipt to a payment in our account.')
                        ->helperText('Sent to the person by email and shown in their apps.'),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (UpgradeRequest $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        /** @var User $admin */
                        $admin = auth()->user();
                        $decline = $record->isStorage()
                            ? fn () => app(StorageAddons::class)->decline($record, $admin, (string) $data['reply'])
                            : fn () => app(UpgradeRequests::class)->decline($record, $admin, (string) $data['reply']);
                        if (self::decide($decline)) {
                            Notification::make()->title(e("Declined for {$record->user->email}"))->url(ViewCustomer::getUrl(['record' => $record->user], panel: 'admin'))->success()->send();
                        }
                    }),
                // Since 2.0.0-ap: a plan change approved to start later is called off; the workspace keeps its plan.
                Action::make('cancelChange')->label('Cancel the change')->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                    ->authorize(fn (): bool => StaffAccess::can('upgrades.manage'))
                    ->visible(fn (UpgradeRequest $r): bool => UpgradeRequests::waitsToStart($r))
                    ->modalDescription(fn (UpgradeRequest $r): string => 'The workspace stays on its plan instead of moving on '.$r->starts_at?->format('M j, Y H:i')
                        .'. The customer gets an email and a notice with your reason. Refund any payment for it by hand.')
                    ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(1000)->rows(3)
                        ->helperText('Sent to the person by email and shown in their apps.'),
                        ConfirmItsYou::field(),
                    ])
                    ->action(function (UpgradeRequest $record, array $data, Schema $schema): void {
                        ConfirmItsYou::confirm($data, $schema);
                        /** @var User $admin */
                        $admin = auth()->user();
                        if (UpgradeRequests::waitingFor($record->workspace_id)?->id !== $record->id) {
                            Notification::make()->title('This change is no longer waiting')->danger()->send();

                            return;
                        }
                        if (self::decide(fn () => app(UpgradeRequests::class)->cancelWaiting($record->workspace_id, $admin, true, (string) $data['reason']))) {
                            Notification::make()->title(e("Change cancelled for {$record->user->email}"))->url(ViewCustomer::getUrl(['record' => $record->user], panel: 'admin'))->success()->send();
                        }
                    }),
            ])
            ->emptyStateIcon(Heroicon::OutlinedArrowTrendingUp)
            ->emptyStateHeading('No requests waiting')
            ->emptyStateDescription('When someone asks for a plan or more storage in the apps or the console, it shows here.');
    }
}
