{{--
    Setup & health's tabs, Devices · Get the apps (DES-07: one of Settings' groups), and while Settings carries its amber
    dot the setup steps still open, each a link to where it is done, as Home's checklist has them: the dot always leads to
    what clears it, whether Setup & health can do it itself or not. Dismiss does what it does on Home's card.
--}}
@include('filament.v2.page-tabs', ['tabs' => $tabs])
@if ($steps !== [])
    <section class="v2-setup-steps" aria-labelledby="v2-setup-steps-head" data-setup-steps>
        <div class="v2-setup-steps-top">
            <h2 class="v2-setup-steps-head" id="v2-setup-steps-head"><span class="v2-sb-mark" aria-hidden="true"></span>{{ __('Finish setting up') }}</h2>
            <x-filament::button color="gray" size="sm" wire:click="dismissSetupChecklist" data-setup-dismiss>{{ __('Dismiss') }}</x-filament::button>
        </div>
        <ul>
            @foreach ($steps as $step)
                <li data-step="{{ $step['id'] }}"><a href="{{ $step['url'] }}" class="v2-link">{{ $step['title'] }}</a></li>
            @endforeach
        </ul>
    </section>
@endif
