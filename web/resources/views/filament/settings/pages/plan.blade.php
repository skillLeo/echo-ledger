{{--
    Settings › Plan & usage: the current plan (one filled button: Upgrade), the request while one is open or just
    decided (its button is then the only filled one), this month's use, what the plan includes, the plans above it as
    plain cards, and Payments with the promo code.
--}}
@php
    use App\Support\Formats;

    /** @var \App\Models\Plan $plan */
    // Level 2 on its own page, a level under its title on a settings group's page.
    $level = \App\Filament\Support\SettingsHeadings::level();
@endphp

{{-- The current plan --}}
<section class="el-set-section">
    <div class="el-set-box el-plan-card-current" id="setting-plan.current" tabindex="-1" data-setting="plan.current">
        <h{{ $level }} class="el-plan-name">{{ __(':plan plan', ['plan' => $plan->name]) }}{!! $trialEnd ? ' <span class="el-tag is-success" data-plan-trial>'.e(__('Free trial')).'</span>' : '' !!}</h{{ $level }}>
        @if ($managed)
            <p class="el-plan-line">{{ $managed }}</p>
        @else
            <p class="el-plan-line">{{ $priceLine }}</p>
            @if ($untilLine)<p class="el-plan-line">{{ $untilLine }}</p>@endif
        @endif
        @if ($trial)<p class="el-plan-line">{{ $trial }}</p>@endif
        @if ($nextLine)
            <p class="el-plan-line" style="color:var(--text)" data-plan-next>{{ $nextLine }}</p>
            @if ($cancelChange)
                <div class="el-btn-row"><button type="button" class="el-btn el-btn-text is-danger" wire:click="mountAction('cancelPlanChange')" data-plan-cancel-change>{{ __('Cancel this change') }}</button></div>
            @endif
        @endif
        @if ($buyer && ! $open)
            @if ($next)
                <div class="el-btn-row">
                    <a href="{{ $upgradeUrl }}" class="el-btn el-btn-primary {{ $free ? 'el-btn-block' : '' }}" id="setting-plan.upgrade" data-setting="plan.upgrade">{{ $free ? __('Upgrade') : __('Upgrade to :plan', ['plan' => $next->name]) }}</a>
                </div>
                @if ($free)
                    <div class="el-btn-row" style="margin-top:4px;justify-content:center"><a href="#el-plans" class="el-btn el-btn-text">{{ __('Compare plans') }}</a></div>
                @elseif ($changeUrl)
                    <div class="el-btn-row" style="margin-top:4px"><a href="{{ $changeUrl }}" class="el-btn el-btn-text" id="setting-plan.change" data-setting="plan.change">{{ __('Change plan') }}</a></div>
                @endif
            @else
                <p class="el-plan-line" style="margin-top:12px">{!! htmlspecialchars(__("You're on our top plan."), ENT_NOQUOTES) !!}</p>
                @if ($changeUrl)
                    <div class="el-btn-row"><a href="{{ $changeUrl }}" class="el-btn el-btn-text" id="setting-plan.change" data-setting="plan.change">{{ __('Change plan') }}</a></div>
                @endif
            @endif
        @endif
    </div>
    @if ($footer)<p class="el-set-foot">{{ $footer }}</p>@endif
</section>

{{-- The request, while it is open or just decided --}}
@if ($request)
    <section class="el-set-section" id="setting-plan.request" tabindex="-1" data-setting="plan.request" data-stage="{{ $request['stage'] }}">
        <div class="el-set-box" style="padding:16px">
            <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px">
                <a href="{{ $requestUrl }}" class="el-plan-card-name" style="font-size:14px">{{ $request['title'] }}</a>
                <span @class(['el-tag', 'is-warning' => $request['tone'] === 'warning', 'is-success' => $request['tone'] === 'success'])>{{ $request['tag'] }}</span>
            </div>
            @foreach ($request['body'] as $line)
                <p class="el-plan-line el-pre" style="color:var(--text)">{{ $line }}</p>
            @endforeach
            @if ($request['primary'] || $request['secondary'])
                <div class="el-btn-row">
                    @if ($request['primary'])
                        <a href="{{ $request['primary']['url'] }}" class="el-btn el-btn-primary"
                            @if ($request['primary']['label'] === 'Payment details') id="setting-plan.payment_details" data-setting="plan.payment_details" @endif
                            @if ($request['primary']['label'] === 'Add receipt') id="setting-plan.receipt" data-setting="plan.receipt" @endif>{{ __($request['primary']['label']) }}</a>
                    @endif
                    @if ($request['secondary'])
                        @if (isset($request['secondary']['url']))
                            <a href="{{ $request['secondary']['url'] }}" class="el-btn el-btn-text"
                                @if ($request['secondary']['label'] === 'Payment details') id="setting-plan.payment_details" data-setting="plan.payment_details" @endif>{{ __($request['secondary']['label']) }}</a>
                        @elseif (($request['secondary']['action'] ?? null) === 'cancelRequest')
                            <button type="button" class="el-btn el-btn-text is-danger" wire:click="mountAction('cancelRequest')">{{ __($request['secondary']['label']) }}</button>
                        @else
                            <button type="button" class="el-btn el-btn-text" wire:click="dismissRequest">{{ __($request['secondary']['label']) }}</button>
                        @endif
                    @endif
                </div>
            @endif
        </div>
    </section>
@endif

{{-- This month --}}
<x-el.section :title="__('This month')" :footer="$resetsFooter">
    @foreach ($meters as $meter)
        @include('filament.settings.meter', ['meter' => $meter])
    @endforeach
</x-el.section>

{{-- Since V23-15, the super admin only: Call Assistant as a plan, to test it. --}}
@if ($viewAs)
    <x-el.section :title="__('Call Assistant')" :footer="__('Try the Assistant with a plan\'s models, counts and minutes. Your use is still counted.')">
        <div class="el-set-row is-stacked" id="setting-plan.view_as" tabindex="-1" data-setting="plan.view_as" x-data="{ saved: false }">
            <label class="el-set-text" for="el-view-as"><span class="el-set-title">{{ __('View as') }}</span></label>
            <span class="el-set-control" style="align-items:center;gap:8px">
                <span class="el-set-saved" x-show="saved" x-cloak aria-hidden="true">@svg('heroicon-m-check')</span>
                <select id="el-view-as" class="el-select" data-view-as x-on:change="saved = false; $wire.viewAssistAs($event.target.value).then((ok) => { saved = ok; setTimeout(() => saved = false, 2000) })">
                    <option value="" @selected($viewAs['current'] === null)>{{ __('Super admin, no limits') }}</option>
                    @foreach ($viewAs['choices'] as $key => $name)
                        <option value="{{ $key }}" @selected($viewAs['current'] === $key)>{{ $name }}</option>
                    @endforeach
                </select>
            </span>
        </div>
    </x-el.section>
@endif

{{-- Included in your plan --}}
<x-el.section :title="__('Included in your plan')" :footer="$free ? __('Every plan can record, organise, search, share links and export.') : null">
    @foreach ($included as $fact)
        <x-el.row :title="$fact['title']" :value="$fact['value']" />
    @endforeach
    @if ($usageUrl)
        <x-el.row :title="__('Usage details')" :href="$usageUrl" chevron />
    @endif
    <details class="el-set-group" id="setting-plan.compare" tabindex="-1" data-setting="plan.compare">
        <summary class="el-set-row">
            <span class="el-set-text"><span class="el-set-title">{{ __('See every feature') }}</span></span>
            @svg(...\App\Filament\Support\RtlIcons::of('heroicon-o-chevron-right', ['class' => 'el-set-chevron', 'aria-hidden' => 'true']))
        </summary>
        <div class="el-matrix-wrap">
            <table class="el-matrix">
                <caption class="sr-only">{{ __('Every feature of every plan') }}</caption>
                <thead>
                    <tr>
                        <th scope="col"><span class="sr-only">{{ __('Feature') }}</span></th>
                        @foreach ($matrixPlans as $column)
                            <th scope="col">{{ $column['name'] }}@if ($column['yours']) <span>{{ __('settings_context.plan_yours') }}</span>@endif</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($features as $feature)
                        <tr id="setting-plan.feature.{{ $feature['key'] }}" data-setting="plan.feature.{{ $feature['key'] }}" tabindex="-1">
                            <td>{{ $feature['name'] }}</td>
                            @foreach ($matrixPlans as $column)
                                <td>
                                    @if (in_array($feature['key'], $column['features'], true))
                                        @svg('heroicon-o-check', ['aria-label' => __('Included'), 'role' => 'img'])
                                    @else
                                        <span class="el-matrix-no" aria-hidden="true">—</span><span class="sr-only">{{ __('Not included') }}</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    {{-- Since V23-15: Call Assistant's counts and tiers, each person their own, while ca_tiers is on for them. --}}
                    @if ($assistRows !== [])
                    <tr class="el-matrix-group"><td colspan="{{ count($matrixPlans) + 1 }}">{{ __('Call Assistant') }}</td></tr>
                    @endif
                    @foreach ($assistRows as $assistRow)
                        <tr data-assist-row>
                            <td>{{ $assistRow['label'] }}</td>
                            @foreach ($assistRow['values'] as $value)
                                <td>
                                    @if ($value === true)
                                        @svg('heroicon-o-check', ['aria-label' => __('Included'), 'role' => 'img'])
                                    @elseif ($value === false)
                                        <span class="el-matrix-no" aria-hidden="true">—</span><span class="sr-only">{{ __('Not included') }}</span>
                                    @else
                                        {{ $value }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    <tr class="el-matrix-group"><td colspan="{{ count($matrixPlans) + 1 }}">{{ __('Limits') }}</td></tr>
                    @foreach ([['monthly_minutes', 'Transcription minutes a month'], ['storage_bytes', 'Storage'], ['retention_days', 'Recordings kept'], ['devices', 'Devices'], ['max_file_minutes', 'Longest recording'], ['uploads_per_day', 'Uploads a day'], ['seats', 'Team members']] as [$key, $label])
                        <tr>
                            <td>{{ $key === 'retention_days' ? __('settings_context.recordings_kept') : __($label) }}</td>
                            @foreach ($matrixPlans as $column)
                                @php($v = $column['plan']->limit($key))
                                <td>{{ match (true) {
                                    $v === null => __('No limit'),
                                    $key === 'monthly_minutes' => $v > 0 ? number_format((int) $v) : __('Your key'),
                                    $key === 'storage_bytes' => Formats::size((int) $v),
                                    $key === 'retention_days' => Formats::days((int) $v),
                                    $key === 'max_file_minutes' => Formats::fileLength((int) $v),
                                    $key === 'seats' => (int) $v <= 1 ? __('Just you') : number_format((int) $v),
                                    default => number_format((int) $v),
                                } }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </details>
</x-el.section>

{{-- The plans above yours --}}
@if ($cards !== [])
    <section class="el-set-section" id="el-plans">
        <h{{ $level }} class="el-set-head">{{ __('Plans') }}</h{{ $level }}>
        <div class="el-plan-cards">
            @foreach ($cards as $card)
                <article class="el-plan-card" data-plan-card="{{ $card['key'] }}">
                    <div class="el-plan-card-head">
                        <h{{ $level + 1 }} class="el-plan-card-name">{{ $card['name'] }}</h{{ $level + 1 }}>
                        <span class="el-plan-card-price">{{ $card['price'] }}{!! ($card['was'] ?? null) ? ' <s class="is-muted">'.e($card['was']).'</s>' : '' !!}</span>
                    </div>
                    <ul class="el-plan-lines">
                        @if ($card['everything'])<li class="is-muted">{{ __('Everything in :plan, plus:', ['plan' => $card['everything']]) }}</li>@endif
                        @foreach ($card['lines'] as $line)
                            <li>{{ $line }}</li>
                        @endforeach
                    </ul>
                    @if ($buyer && ! $open)
                        <a href="{{ $card['url'] }}" class="el-btn el-btn-outline el-btn-block" style="margin-top:16px">{{ __('Choose :plan', ['plan' => $card['name']]) }}</a>
                    @endif
                </article>
            @endforeach
        </div>
    </section>
@endif

{{-- Since PR-H06: the student offer --}}
@if ($student)
    <x-el.section :title="__('Student offer')" :footer="$student['status'] === 'active' ? __('The student price shows wherever you choose a plan.') : null">
        @if ($student['status'] === 'active')
            <x-el.row setting="plan.student" :title="$student['title']" :value="$student['value']" :sub="$student['sub']" data-student-status="active" />
            <x-el.row :title="__('Remove the student offer')" click="mountAction('removeStudentOffer')" danger />
            @if ($student['waiting'])
                <x-el.row :title="__('Check your university email')" :sub="$student['waiting']" :value="__('Send again')" click="mountAction('studentOffer')" data-student-waiting />
            @endif
        @elseif ($student['status'] === 'pending')
            <x-el.row setting="plan.student" :title="$student['title']" :sub="$student['sub']" :value="__('Send again')" click="mountAction('studentOffer')" data-student-status="pending" />
        @else
            <x-el.row setting="plan.student" :title="$student['title']" :sub="$student['sub']" :value="$student['value']" click="mountAction('studentOffer')" data-student-status="{{ $student['status'] }}" />
        @endif
    </x-el.section>
@endif

{{-- Payments --}}
@if ($buyer && ($history !== [] || ! $open))
    <x-el.section :title="__('Payments')" setting="plan.history" :footer="__('Payments are by bank transfer or JazzCash. We switch your plan on after we see the money in our account.')">
        @if ($history !== [])
        <div class="el-set-group">
            @foreach ($history as $row)
                <a href="{{ $row['url'] }}" class="el-set-row">
                    <span class="el-set-text"><span class="el-set-title">{{ $row['title'] }}</span><span class="el-set-sub">{{ $row['line'] }}</span></span>
                    <span class="el-set-value">{{ $row['value'] }}</span>
                </a>
            @endforeach
        </div>
        @endif
        @if (! $open && $next)
            <x-el.row setting="plan.promo" :title="__('Promo code')" :value="__('Add')" click="mountAction('promoCode')" />
        @endif
    </x-el.section>
@endif
