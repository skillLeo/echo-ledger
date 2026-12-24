<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\Notice as Notification;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\Turnstile;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Trials;
use App\Support\Limits;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The free trial for an account made in the apps (docs/API.md "Free trial and student offer"): while the anti-bot check
 * is on, the apps cannot show it, so their sign-ups start on Free and `plan.trial_offer` sends the person here. The check
 * runs on this page, and the trial starts as at sign-up (Trials::startFromPage).
 */
class StartTrial extends Page
{
    /** Presses of the button an hour per person: each asks Cloudflare. */
    private const TRIES_PER_HOUR = 10;

    protected static ?string $title = 'Start your free trial';

    protected static ?string $slug = 'trial';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array{turnstile?: string|null} The check's answer, filled by its widget (filament.auth.turnstile). */
    public array $data = ['turnstile' => null];

    /** The heading fits the page below it: the offer, the trial that runs, or neither. */
    public function getTitle(): string
    {
        return match (true) {
            $this->offered() => __('Start your free trial'),
            $this->daysLeft() > 0 => __('Your free trial'),
            default => __('Free trial'),
        };
    }

    public function content(Schema $schema): Schema
    {
        if (! $this->offered()) {
            // A trial that runs already says so with its days left, as the Library's line does.
            $days = $this->daysLeft();

            return $schema->components([
                Section::make()->schema([
                    Text::make($days > 0
                        ? trans_choice(':count day left in your free Pro trial|:count days left in your free Pro trial', $days, ['count' => $days])
                        : __('This account cannot start a free trial. A trial is for new accounts, once per person.')),
                    Actions::make([Action::make('openDashboard')->label(__('Open the dashboard'))->url(Dashboard::getUrl())]),
                ]),
            ]);
        }
        $turnstile = app(Turnstile::class);

        return $schema->components([
            Section::make()->schema([
                Text::make(fn (): string => __('Everything in :plan for :days days. No payment needed.', ['plan' => Trials::plan()->name ?? '', 'days' => Trials::days()])),
                View::make('filament.auth.turnstile')->viewData(['siteKey' => $turnstile->siteKey()])->visible($turnstile->active()),
                Actions::make([
                    // startFromPage checks the offer again: a page left open may outlive it.
                    Action::make('startTrial')->label(__('Start my free trial'))->icon(Heroicon::OutlinedSparkles)
                        ->action(fn () => $this->start()),
                ])->key('trial-actions'),
            ]),
        ]);
    }

    private function start(): void
    {
        $user = $this->account();
        $key = 'trial-page:'.$user->id;
        if (! Limits::take($key, self::TRIES_PER_HOUR, 3600)) {
            Notification::make()->title(__('Too many tries. Try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)]))->danger()->send();

            return;
        }
        $answer = $this->data['turnstile'] ?? null;
        $this->data['turnstile'] = null;

        $result = app(Trials::class)->startFromPage($user, is_string($answer) ? $answer : null, request()->ip());
        if ($result === Trials::PAGE_STARTED) {
            Notification::make()->title(__('Your free trial has started'))->success()->send();
            $this->redirect(Dashboard::getUrl());

            return;
        }
        $this->dispatch('turnstile-reset');
        Notification::make()->danger()->title($result === Trials::PAGE_CHECK_FAILED
            ? __('The check that you are not a robot did not pass. Try it again.')
            : __('The trial could not start. Try again tomorrow, or choose a plan.'))->send();
    }

    /** Whether the person may still start the trial here (Trials::offerFor). */
    private function offered(): bool
    {
        return app(Trials::class)->offerFor($this->account()) !== null;
    }

    /** The days left in the person's own trial while it runs, else 0. */
    private function daysLeft(): int
    {
        $own = app(Trials::class)->ownWorkspace($this->account());
        $end = $own instanceof Workspace ? app(Entitlements::class)->trialEndsAt($own->id) : null;

        return $end === null ? 0 : Trials::daysLeft($end);
    }

    private function account(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
