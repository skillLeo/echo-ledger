{{--
    A project's look in the redesigned Projects (projects_v2), as the apps' (desktop ColourChoice and IconPicker in
    ProjectSettings.tsx and NewProjectDialog.tsx): its mark, large, its colour as one choice of six swatches, and, given
    `iconModel`, its icon: a search over the icons' names and English and Urdu words, then No icon (its initials), then
    the 30 a project may take (App\Support\IconDrawings, 2.0.0-cd). Each choice is one tab stop; the arrow keys move it
    (left and right follow the reading direction, up and down a row of icons), Home and End go to the first and the
    last, and a click picks one. The mark and the swatches follow the choices at once.

    The colour is the Livewire property `model` names: a token from ProjectLooks::COLOR_TOKENS, or empty for the one the
    name gives (`name`'s default); a colour no swatch has (orange, grey…, from another app) stays until one is picked.
    The icon is the property `iconModel` names: one of the 30, or empty for the initials; one this console doesn't draw
    stays until one is picked and draws the initials, as in the apps. New project and Change icon
    (App\Filament\Support\ProjectLookField) and the project's Settings use it.
--}}
@props(['name', 'model', 'avatar' => null, 'value' => null, 'label' => null, 'iconModel' => null, 'iconValue' => null])
@php
    $looks = \App\Filament\Support\ProjectLooks::class;
    $drawings = \App\Support\IconDrawings::class;
    $fallback = $looks::defaultColor($name);
    $initials = $looks::initials($name, $avatar);
    $shown = is_string($value) && in_array($value, $looks::COLOR_TOKENS, true) ? $value : $fallback;
    // Every colour the mark may be drawn in, to switch its class as the choice moves.
    $drawnColours = array_values(array_unique(array_map([$looks, 'drawn'], $looks::COLOR_TOKENS)));
    $withIcon = is_string($iconModel) && $iconModel !== '';
    $choices = $withIcon ? $drawings::projectChoices(app()->getLocale()) : [];
    // Each icon's svg once, for the mark and the swatches to draw the one picked.
    $glyphs = collect($choices)->mapWithKeys(fn (array $c): array => [$c['name'] => $drawings::svg($c['name'])])->all();
    $iconShown = $withIcon && isset($glyphs[$iconValue]) ? $iconValue : null;
    // A mark as the server draws it before Alpine starts: the picked icon, or the initials.
    $mark = fn (): string => $iconShown !== null ? $glyphs[$iconShown] : '<span class="v2-project-icon-letters" dir="auto">'.e($initials).'</span>';
    $iconsLabel = 'project-icons-'.md5((string) $iconModel);
@endphp
{{-- One picker for as long as the form is open: the name may change while someone types in Search icons (BW-119). Alpine
     draws what follows a choice, so the server's answer leaves those parts alone (wire:ignore); the initials and the
     default colour of a name come in with the hidden part only, drawn again when they change (its own wire:key). Never
     in x-data: Alpine starts the whole picker again when that attribute changes. --}}
<div {{ $attributes->class(['v2-project-look', 'v2-project-look--icons' => $withIcon]) }} wire:key="project-look-{{ md5((string) $model) }}" data-project-look
    x-data="{
        value: $wire.$entangle(@js($model)),
        icon: {{ $withIcon ? '$wire.$entangle('.\Illuminate\Support\Js::from($iconModel).')' : 'null' }},
        glyphs: @js($glyphs),
        words: @js(collect($choices)->mapWithKeys(fn (array $c): array => [$c['name'] => $c['words']])->all()),
        query: '',
        fallback: '',
        initials: '',
        tokens: @js($looks::COLOR_TOKENS),
        drawnAs: @js($looks::DRAWN_AS),
        pickable: @js(array_keys($looks::PICKABLE)),
        shown() { return this.tokens.includes(this.value) ? this.value : this.fallback },
        drawn() { return this.drawnAs[this.shown()] ?? this.shown() },
        at() { return this.pickable.indexOf(this.drawn()) },
        glyph() { return this.glyphs[this.icon] ?? null },
        // The project's initials as the mark draws them; a name is text, never markup.
        letters() {
            const letters = document.createElement('span');
            letters.className = 'v2-project-icon-letters';
            letters.dir = 'auto';
            letters.textContent = this.initials;
            return letters.outerHTML;
        },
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
        searching() { return this.query.trim() !== '' },
        matches(name) {
            const asked = this.query.toLocaleLowerCase().replace(/-/g, ' ').trim().split(/\s+/).filter(Boolean);
            return asked.every((word) => (this.words[name] ?? '').includes(word));
        },
        anyMatch() { return Object.keys(this.words).some((name) => this.matches(name)) },
        // The choices shown, in order: No icon first (not while searching), then the icons a search finds.
        shownChoices() { return this.searching() ? Object.keys(this.words).filter((name) => this.matches(name)) : [null, ...Object.keys(this.words)] },
        tabStop(name) {
            const shown = this.shownChoices();
            const picked = this.glyph() === null ? null : this.icon;
            return shown.includes(picked) ? picked === name : shown[0] === name;
        },
        moveIcon(e) {
            const all = [...this.$refs.icons.querySelectorAll('[data-icon-choice]')].filter((b) => b.offsetParent !== null);
            const at = all.indexOf(e.currentTarget);
            const rtl = getComputedStyle(e.currentTarget).direction === 'rtl';
            const first = all[0]?.dataset.iconChoice ? 0 : 1;
            const icons = all.slice(first);
            const columns = Math.max(1, icons.filter((b) => b.offsetTop === icons[0]?.offsetTop).length);
            const to = {
                ArrowRight: rtl ? at - 1 : at + 1, ArrowLeft: rtl ? at + 1 : at - 1,
                ArrowDown: at < first ? first : at + columns, ArrowUp: at - columns < first ? 0 : at - columns,
                Home: 0, End: all.length - 1,
            }[e.key];
            if (to === undefined) return;
            e.preventDefault();
            all[Math.min(all.length - 1, Math.max(0, to))]?.focus();
        },
    }">
    <span hidden wire:key="project-look-name-{{ $fallback }}-{{ md5($initials) }}" x-init="fallback = @js($fallback); initials = @js($initials)"></span>
    <span wire:ignore @class(['v2-project-icon', 'v2-project-icon--lg', 'v2-project-icon--'.$looks::drawn($shown)]) aria-hidden="true" data-project-look-mark
        x-bind:class="{ @foreach ($drawnColours as $colour)'v2-project-icon--{{ $colour }}': drawn() === @js($colour), @endforeach }"><span class="v2-project-icon-face" x-html="glyph() ?? letters()">{!! $mark() !!}</span></span>
    <div class="v2-project-colours" wire:ignore role="radiogroup" aria-label="{{ $label ?? __('Colour') }}" x-on:keydown="move($event)">
        @foreach ($looks::PICKABLE as $colour => $colourName)
            <button type="button" role="radio" class="v2-project-colour" aria-label="{{ __($colourName) }}" title="{{ __($colourName) }}"
                aria-checked="{{ $looks::drawn($shown) === $colour ? 'true' : 'false' }}" tabindex="{{ $looks::drawn($shown) === $colour || ($loop->first && ! isset($looks::PICKABLE[$looks::drawn($shown)])) ? '0' : '-1' }}"
                x-bind:aria-checked="drawn() === @js($colour) ? 'true' : 'false'" x-bind:tabindex="drawn() === @js($colour) || (at() < 0 && {{ $loop->first ? 'true' : 'false' }}) ? 0 : -1"
                x-on:click="pick(@js($colour))" data-project-colour="{{ $colour }}">
                <span class="v2-project-icon v2-project-icon--md v2-project-icon--{{ $colour }}" aria-hidden="true" data-project-color="{{ $colour }}"><span class="v2-project-icon-face" x-html="glyph() ?? letters()">{!! $mark() !!}</span></span>
            </button>
        @endforeach
    </div>
    @if ($withIcon)
        <div class="v2-project-icons" wire:ignore data-project-icons>
            <span class="v2-project-icons-label" id="{{ $iconsLabel }}">{{ __('Icon') }}</span>
            <div class="v2-panel-search v2-project-icons-search">
                <x-el.v2.icon name="search" />
                <input type="search" x-model="query" placeholder="{{ __('Search icons') }}" aria-label="{{ __('Search icons') }}" x-on:keydown.enter.prevent data-project-icons-search>
            </div>
            <div class="v2-project-icon-grid" role="radiogroup" aria-labelledby="{{ $iconsLabel }}" x-ref="icons">
                <button type="button" role="radio" class="v2-project-icon-none" x-show="! searching()" data-icon-choice=""
                    aria-checked="{{ $iconShown === null ? 'true' : 'false' }}" x-bind:aria-checked="glyph() === null ? 'true' : 'false'"
                    tabindex="{{ $iconShown === null ? '0' : '-1' }}" x-bind:tabindex="tabStop(null) ? 0 : -1"
                    x-on:click="icon = ''" x-on:keydown="moveIcon($event)" aria-label="{{ __('No icon') }}">
                    <span class="v2-project-icon v2-project-icon--sm v2-project-icon--{{ $looks::drawn($shown) }}" aria-hidden="true"
                        x-bind:class="{ @foreach ($drawnColours as $colour)'v2-project-icon--{{ $colour }}': drawn() === @js($colour), @endforeach }"><span class="v2-project-icon-letters" dir="auto" x-text="initials">{{ $initials }}</span></span>
                    <span>{{ __('No icon') }}</span>
                </button>
                <p class="v2-project-icons-title" x-show="searching()" x-cloak>{{ __('Matches') }}</p>
                <div class="v2-project-icon-choices">
                    @foreach ($choices as $choice)
                        <button type="button" role="radio" class="v2-project-icon-choice" data-icon-choice="{{ $choice['name'] }}"
                            aria-label="{{ $choice['label'] }}" title="{{ $choice['label'] }}" x-show="matches(@js($choice['name']))"
                            aria-checked="{{ $iconShown === $choice['name'] ? 'true' : 'false' }}" x-bind:aria-checked="icon === @js($choice['name']) ? 'true' : 'false'"
                            tabindex="{{ $iconShown === $choice['name'] ? '0' : '-1' }}" x-bind:tabindex="tabStop(@js($choice['name'])) ? 0 : -1"
                            x-on:click="icon = @js($choice['name'])" x-on:keydown="moveIcon($event)">{!! $glyphs[$choice['name']] !!}</button>
                    @endforeach
                </div>
                <p class="v2-project-icons-empty" x-show="searching() && ! anyMatch()" x-cloak>{{ __('No icon matches') }}</p>
            </div>
        </div>
    @endif
</div>
