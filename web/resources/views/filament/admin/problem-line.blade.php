{{--
    Since 2.4.1, the red line of the admin panel about a problem that somebody has to repair: one design for all of them. Who
    includes it decides when it is there and for whom. It has no × and goes with the problem.

    text    the sentence: what does not work
    more    what that means, in a second sentence (may be left out)
    button  the words that lead to the place where it is repaired
    url     that place
    icon    a heroicon; a warning sign without one
--}}
<div data-problem-line role="alert" style="margin-top:var(--space-4)">
    <x-filament::callout color="danger" :icon="$icon ?? 'heroicon-o-exclamation-triangle'" :heading="$text" :description="$more ?? null">
        <x-slot name="footer">
            <x-filament::button tag="a" color="danger" size="sm" :href="$url">{{ $button }}</x-filament::button>
        </x-slot>
    </x-filament::callout>
</div>
