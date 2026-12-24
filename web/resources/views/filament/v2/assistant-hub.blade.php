{{--
    Call Assistant's part of the Assistant page, as the apps' Hub.tsx: its line; how it works on the first visit (closed,
    it stays closed in this browser); three equal choices, the last one chosen marked, each opening its Get ready; More
    types; Coming up (Continue, and Delete asked first) and Past sessions. Practice is in the apps, said on its choice.
    A read-only console gets why instead of the choices and how it works (it can't use them); its lists stay.
--}}
<div class="v2-hub" data-assist-hub x-data="{ how: localStorage.getItem('el-assist-how-seen') !== '1', chosen: localStorage.getItem('el-assist-kind') }">
    <p class="v2-help" dir="auto">{{ $hub['line'] }}</p>

    @if (! $hub['can'])
        <p class="v2-help" dir="auto" data-hub-reason>{{ $hub['reason'] }}</p>
    @else
        <section class="v2-card v2-hub-how" aria-labelledby="hub-how" x-show="how" x-cloak data-hub-how>
            <h3 class="v2-hub-how-title" id="hub-how" dir="auto">{{ $hub['how'] }}</h3>
            <ol class="v2-hub-how-steps">
                @foreach (['Tell it about the call.', 'Get ready.', 'Start the call. It listens and helps.'] as $step)
                    <li dir="auto">{{ __($step) }}</li>
                @endforeach
            </ol>
            <button type="button" class="v2-btn v2-btn-secondary" x-on:click="how = false; localStorage.setItem('el-assist-how-seen', '1')">{{ __('OK') }}</button>
        </section>

        <div class="v2-hub-choices" role="group" aria-labelledby="hub-kinds">
            <h3 class="v2-sr" id="hub-kinds">{{ __('What kind of call?') }}</h3>
            @foreach ($hub['choices'] as $kind)
                @if ($kind['here'] && $hub['can'])
                    <button type="button" class="v2-hub-choice" data-kind="{{ $kind['key'] }}" x-bind:aria-current="chosen === @js($kind['key']) ? 'true' : null"
                        x-on:click="chosen = @js($kind['key']); localStorage.setItem('el-assist-kind', chosen)" wire:click="getReady(@js($kind['key']))">
                        <span class="v2-row-tile"><x-el.v2.icon :name="$kind['icon']" /></span>
                        <span class="v2-hub-choice-name" dir="auto">{{ $kind['name'] }}</span>
                        <span class="v2-hub-choice-line" dir="auto">{{ $kind['line'] }}</span>
                    </button>
                @else
                    <div class="v2-hub-choice is-off" data-kind="{{ $kind['key'] }}" aria-disabled="true">
                        <span class="v2-row-tile"><x-el.v2.icon :name="$kind['icon']" /></span>
                        <span class="v2-hub-choice-name" dir="auto">{{ $kind['name'] }}</span>
                        <span class="v2-hub-choice-line" dir="auto">{{ $kind['line'] }}</span>
                        @unless ($kind['here'])
                            <span class="v2-hub-choice-line" dir="auto">{{ __('In the phone and computer apps') }} <a class="v2-link" href="{{ $hub['apps'] }}">{{ __('Get the apps') }}</a></span>
                        @endunless
                    </div>
                @endif
            @endforeach
        </div>
    @endif
    @if ($hub['can'])
        <p class="v2-hub-more" dir="auto">
            <span class="v2-help">{{ __('More types:') }}</span>
            @foreach ($hub['more'] as $kind)
                <button type="button" class="v2-link" data-kind="{{ $kind['key'] }}" x-on:click="chosen = @js($kind['key']); localStorage.setItem('el-assist-kind', chosen)"
                    wire:click="getReady(@js($kind['key']))">{{ $kind['name'] }}</button>
            @endforeach
        </p>
    @endif

    @foreach ([['Coming up', $hub['coming'], 'clock', true], ['Past sessions', $hub['past'], 'headset', false]] as [$title, $rows, $icon, $coming])
        @if ($rows !== [])
            <section class="v2-hub-list" aria-labelledby="hub-{{ $coming ? 'coming' : 'past' }}" data-hub-{{ $coming ? 'coming' : 'past' }}>
                <h3 class="v2-group-title" id="hub-{{ $coming ? 'coming' : 'past' }}">{{ __($title) }}</h3>
                <ul class="v2-list">
                    @foreach ($rows as $row)
                        <li class="v2-hub-row" wire:key="hub-{{ $row['id'] }}">
                            <a href="{{ $row['url'] }}" class="v2-row">
                                <span class="v2-row-tile"><x-el.v2.icon :name="$icon" /></span>
                                <span class="v2-row-main">
                                    <span class="v2-row-title" dir="auto">{{ $row['title'] }}</span>
                                    @if ($row['meta'] !== '')
                                        <span class="v2-row-meta" dir="auto">{{ $row['meta'] }}</span>
                                    @endif
                                </span>
                                @if ($coming)
                                    <span class="v2-row-value">{{ $row['ready'] ? __('Ready') : __('Continue') }}</span>
                                @else
                                    <x-el.v2.icon name="chevron-end" class="v2-row-end" />
                                @endif
                            </a>
                            @if ($coming && $hub['can'])
                                <button type="button" class="v2-icon-btn" wire:click="mountAction('deletePrep', @js(['id' => $row['id']]))"
                                    aria-label="{{ __('Delete :name', ['name' => $row['title']]) }}" title="{{ __('Delete') }}" data-delete-prep="{{ $row['id'] }}">
                                    <x-el.v2.icon name="trash" />
                                </button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endforeach
</div>
