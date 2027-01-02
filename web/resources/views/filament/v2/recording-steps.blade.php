{{--
    The recording page while it is on its way (docs/USER_GUIDE.md "Where a recording is"), in the computer app's language:
    Upload · Transcribe · Improve in one line, each with the list's sign (a circle not begun, the ring of the running one as
    far as the server knows, a tick), the running one saying all there is to say of it, and beside them when it will be ready
    (filament.v2.on-the-way-script); under them which tab has to stay open and Notify me when ready. A page that sends a
    file can't show this one (leaving it stops the upload): while it goes up, it is another tab that must stay open. An upload that stopped says so in their place, and how it goes
    on. The steps keep their place once the last one is done, so nothing under them moves.
--}}
@php
    // By the translator, which keeps the number and its % together in a line from right to left.
    $sentence = ($upload['percent'] ?? 0) > 0 ? __('Upload interrupted at :percent%. Choose the same file again and it goes on from there.', ['percent' => $upload['percent']]) : \App\Filament\Support\ImportingWords::all()['chooseAgain'];
@endphp
@unless (\Livewire\Livewire::isLivewireRequest())
    @include('filament.v2.on-the-way-script')
@endunless
<div class="v2-steps" @if ($poll !== null) wire:poll.{{ $interval }}="{{ $poll }}" @endif data-recording-steps
    @if ($way !== null) data-on-the-way="{{ json_encode($way + ['took' => $took]) }}" data-on-the-way-id="{{ $id }}" @endif
    @if ($upload !== null) data-way-upload="{{ $id }}" data-quiet="{{ $upload['quiet'] }}" @if ($upload['stopped']) data-stopped @endif @endif>
    @if ($upload !== null)
        <p class="v2-steps-stopped">
            <x-el.v2.icon name="warning" /><span>{{ $sentence }}</span>
            <a class="v2-way-act is-main" href="{{ \App\Filament\Pages\Upload::getUrl() }}" data-way-again>{{ __('Choose file') }}</a>
        </p>
    @endif
    <div class="v2-steps-row">
    <ol class="v2-steps-list" aria-label="{{ __('Progress') }}">
        @foreach ($steps as $step)
            <li class="v2-step" data-step="{{ $step['key'] }}" data-state="{{ $step['state'] }}" @if ($step['state'] === 'active') aria-current="step" @endif>
                @if ($step['state'] === 'done')
                    <x-el.v2.icon name="check" />
                @elseif ($step['state'] === 'failed')
                    <x-el.v2.icon name="warning" />
                @else
                    @include('filament.v2.ring', ['percent' => $step['percent'], 'label' => $step['label'], 'line' => true])
                @endif
                <span>{{ $step['label'] }}</span>
                @if ($step['state'] === 'done')<span class="v2-sr">{{ __('done') }}</span>@endif
            </li>
        @endforeach
        @if ($again)
            <li><button type="button" class="v2-way-act is-main" wire:click="retryViews" wire:loading.attr="disabled" data-retry-views>{{ __('Try again') }}</button></li>
        @endif
    </ol>
    @if ($way !== null && $waits === null)
        <span class="v2-steps-when" data-ready-in></span>
    @endif
    </div>
    @if ($way !== null || $waits !== null)
        <div class="v2-steps-next">
            @if ($waits !== null)
                <span>{{ $waits }}</span>
            @elseif ($upload !== null)
                <span data-steps-tab>{{ __('It is still uploading in another tab. Keep that tab open.') }}</span>
            @elseif ($way !== null && $way['step'] !== 'upload')
                <span data-steps-tab>{{ __('You can close this tab. The rest goes on by itself.') }}</span>
            @endif
            @if ($notify !== null)
                @if ($notify['asked'])
                    <span class="v2-steps-asked" role="status" data-notify-asked>{{ __('You will get an email when it is ready.') }}</span>
                @else
                    <button type="button" class="v2-way-act v2-steps-notify" wire:click="notifyWhenReady" wire:loading.attr="disabled" data-notify-ready><x-el.v2.icon name="bell" />{{ __('Notify me when ready') }}</button>
                @endif
            @endif
        </div>
    @endif
</div>
