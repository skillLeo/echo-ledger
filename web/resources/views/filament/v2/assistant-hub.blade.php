{{--
    Call Assistant's part of the Assistant page, as the apps' Hub.tsx: its line; how it works on the first visit (closed,
    it stays closed in this browser); three equal choices, the last one chosen marked, each opening its Get ready; and
    More types. Practice is in the apps, said on its choice.
--}}
<div class="v2-hub" data-assist-hub x-data="{ how: localStorage.getItem('el-assist-how-seen') !== '1', chosen: localStorage.getItem('el-assist-kind') }">
    <p class="v2-help" dir="auto">{{ $hub['line'] }}</p>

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
    @if ($hub['can'])
        <p class="v2-hub-more" dir="auto">
            <span class="v2-help">{{ __('More types:') }}</span>
            @foreach ($hub['more'] as $kind)
                <button type="button" class="v2-link" data-kind="{{ $kind['key'] }}" x-on:click="chosen = @js($kind['key']); localStorage.setItem('el-assist-kind', chosen)"
                    wire:click="getReady(@js($kind['key']))">{{ $kind['name'] }}</button>
            @endforeach
        </p>
    @endif
</div>
