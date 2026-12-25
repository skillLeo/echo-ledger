{{--
    A project's look in the redesigned Projects (projects_v2), as the apps' (desktop ColourChoice in ProjectSettings.tsx):
    its mark, large, and its colour as one choice of six swatches, each with the project's initials. The arrow keys move
    the choice (the other way round right to left), and a click picks one. The mark follows the choice at once. The
    colour is the Livewire property `model` names: a token from ProjectLooks::COLOR_TOKENS, or empty for the one
    the name gives (`name`'s default); a colour no swatch has (orange, grey…, from another app) stays until one is
    picked. New project (App\Filament\Support\ProjectLookField) and the project's Settings use it.
--}}
@props(['name', 'model', 'avatar' => null, 'value' => null, 'label' => null])
@php
    $looks = \App\Filament\Support\ProjectLooks::class;
    $fallback = $looks::defaultColor($name);
    $initials = $looks::initials($name, $avatar);
    $shown = is_string($value) && in_array($value, $looks::COLOR_TOKENS, true) ? $value : $fallback;
    // Every colour the mark may be drawn in, to switch its class as the choice moves.
    $drawnColours = array_values(array_unique(array_map([$looks, 'drawn'], $looks::COLOR_TOKENS)));
@endphp
{{-- Drawn again from the start when the name gives another default or other initials (its wire:key changes). --}}
<div {{ $attributes->class('v2-project-look') }} wire:key="project-look-{{ $fallback }}-{{ md5($initials) }}" data-project-look
    x-data="{
        value: $wire.$entangle(@js($model)),
        fallback: @js($fallback),
        tokens: @js($looks::COLOR_TOKENS),
        drawnAs: @js($looks::DRAWN_AS),
        pickable: @js(array_keys($looks::PICKABLE)),
        shown() { return this.tokens.includes(this.value) ? this.value : this.fallback },
        drawn() { return this.drawnAs[this.shown()] ?? this.shown() },
        at() { return this.pickable.indexOf(this.drawn()) },
        pick(colour) { this.value = colour },
        move(e) {
            const group = e.currentTarget;
            const rtl = getComputedStyle(group).direction === 'rtl';
            const step = e.key === 'ArrowDown' || e.key === (rtl ? 'ArrowLeft' : 'ArrowRight') ? 1 : (e.key === 'ArrowUp' || e.key === (rtl ? 'ArrowRight' : 'ArrowLeft') ? -1 : 0);
            if (! step) return;
            e.preventDefault();
            const next = (Math.max(0, this.at()) + step + this.pickable.length) % this.pickable.length;
            this.pick(this.pickable[next]);
            this.$nextTick(() => group.querySelectorAll('[role=radio]')[next]?.focus());
        },
    }">
    <span @class(['v2-project-icon', 'v2-project-icon--lg', 'v2-project-icon--'.$looks::drawn($shown)]) aria-hidden="true" data-project-look-mark
        x-bind:class="{ @foreach ($drawnColours as $colour)'v2-project-icon--{{ $colour }}': drawn() === @js($colour), @endforeach }"><span class="v2-project-icon-letters" dir="auto">{{ $initials }}</span></span>
    <div class="v2-project-colours" role="radiogroup" aria-label="{{ $label ?? __('Colour') }}" x-on:keydown="move($event)">
        @foreach ($looks::PICKABLE as $colour => $colourName)
            <button type="button" role="radio" class="v2-project-colour" aria-label="{{ __($colourName) }}" title="{{ __($colourName) }}"
                aria-checked="{{ $looks::drawn($shown) === $colour ? 'true' : 'false' }}" tabindex="{{ $looks::drawn($shown) === $colour || ($loop->first && ! isset($looks::PICKABLE[$looks::drawn($shown)])) ? '0' : '-1' }}"
                x-bind:aria-checked="drawn() === @js($colour) ? 'true' : 'false'" x-bind:tabindex="drawn() === @js($colour) || (at() < 0 && {{ $loop->first ? 'true' : 'false' }}) ? 0 : -1"
                x-on:click="pick(@js($colour))" data-project-colour="{{ $colour }}">
                <x-el.v2.project-icon :looks="['color' => $colour, 'drawn' => $colour, 'initials' => $initials]" size="md" />
            </button>
        @endforeach
    </div>
</div>
