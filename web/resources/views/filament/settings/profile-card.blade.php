{{--
    The profile card (since v1.7), at the top of Settings: who you are and your plan. The body opens Plan & usage;
    Upgrade is its sibling (filled on Free, outlined on Pro, none on the top plan, none while a request is open or for
    a member of someone else's workspace).
--}}
@php
    /** @var \App\Filament\Support\SettingsContext $context */
    use App\Filament\Auth\EditProfile;
    use App\Filament\Support\InitialsAvatarProvider;
    use App\Filament\Support\UpgradeFlow;
    use App\Services\Workspaces\PlanLimits;
    use App\Support\Formats;

    $user = $context->user;
    $plan = $context->plan();
    $name = filled($user->name) ? $user->name : \Illuminate\Support\Str::before((string) $user->email, '@');
    $workspace = $context->workspace();
    $limits = app(PlanLimits::class);
    $minutes = $limits->limit($context->workspaceId(), 'monthly_minutes', $user->id);
    $expires = $workspace?->plan_expires_at;
    $isTop = $context->higherPlans() === [];
    // In the console's language. The minutes are This month's first row beside the card on a wide screen, so there the
    // card leaves them out (the new design; classic as it was).
    $minutesLine = $minutes !== null && $minutes > 0 && ! $isTop;
    $line = match (true) {
        $minutesLine => __(':used of :limit min this month', ['used' => number_format((int) round($limits->minutesUsed($context->workspaceId()))), 'limit' => number_format((int) $minutes)]),
        $plan->key !== 'free' && $expires !== null => __('Paid until :date', ['date' => UpgradeFlow::day($expires, year: true)]),
        default => null,
    };
    $member = $context->flag('member');
    $owner = $member && $workspace !== null ? \App\Models\User::query()->find(\App\Services\Entitlements\Entitlements::ownerOf($workspace->id)) : null;
    $teamLine = match (true) {
        $owner !== null => __(':workspace is on :plan. Managed by :owner.', ['workspace' => $workspace->name, 'plan' => $plan->name, 'owner' => $owner->name]),
        $context->flag('team_member') && $workspace !== null => $context->role() ? __(':workspace, :role', ['workspace' => $workspace->name, 'role' => __($context->role()->label())]) : $workspace->name,
        default => null,
    };
    $button = match (true) {
        $member || $context->hasOpenRequest() || ! $context->flag('buyer') || $isTop => null,
        $plan->key === 'free' || ($plan->limit('monthly_minutes') ?? 1) === 0 => 'primary',
        default => 'outline',
    };
    $planUrl = EditProfile::settingsUrl('plan');
    // BE-06: the person's photo, else their initials in their colour (avatar_color); since DES-08 the new design draws
    // both with the one avatar component.
    $photo = \App\Services\Accounts\Avatars::of($user)['avatar_url'];
    $v2 = \App\Filament\Support\ConsoleV2::any();
    $label = "{$name}, {$user->email}, {$plan->name} plan".($expires !== null && $plan->key !== 'free' ? ', paid until '.Formats::longDate($expires) : '').'. Opens plan and usage.';
    // FIX-06: in the new console the card's name is the words it shows, in their order, then where it leads (voice
    // control users say what they see). A line's own full stop goes, so the name never reads "…X.. Opens".
    if ($v2) {
        $label = implode(', ', array_filter([$name, $user->email, $plan->name, rtrim((string) $line, '.'), rtrim((string) $teamLine, '.')])).'. '.__('Opens plan and billing.');
    }
@endphp
<div class="el-pcard" data-profile-card>
    <a href="{{ $planUrl }}" class="el-pcard-body" aria-label="{{ $label }}">
        @if ($v2)
            {{-- DES-08: the one avatar component, its initials drawn by CSS so the link's text stays the name and email. --}}
            <x-el.avatar :person="$user" size="xl" :drawn="true" />
        @elseif ($photo !== null)
            <img class="el-pcard-avatar" src="{{ $photo }}" alt="" aria-hidden="true">
        @else
            <img class="el-pcard-avatar" src="{{ InitialsAvatarProvider::dataUri($name) }}" alt="" aria-hidden="true">
        @endif
        <span class="el-pcard-text">
            <span class="el-pcard-name">{{ $name }}</span>
            <span class="el-pcard-email">{{ $user->email }}</span>
            <span class="el-pcard-meta">
                <span class="el-tag" data-plan-chip>{{ $plan->name }}</span>
                @if ($line)<span{!! $v2 && $minutesLine ? ' class="el-set-only-narrow"' : '' !!}>{{ $line }}</span>@endif
            </span>
            @if ($teamLine)<span class="el-pcard-meta" style="margin-top:2px">{{ $teamLine }}</span>@endif
        </span>
    </a>
    @if ($button !== null)
        <a href="{{ UpgradeFlow::chooseUrl($context->higherPlans()[0]->key ?? null) }}" class="el-btn {{ $button === 'primary' ? 'el-btn-primary' : 'el-btn-outline' }}" data-upgrade="{{ $button }}">{{ __('Upgrade') }}</a>
    @endif
</div>
