{{--
    "Not checked yet": a program read this value in a call or a paper, and nobody has looked at it (PeopleView's `look`). The
    mark stands at the value itself, in quiet words and with a sign, never by a colour alone. One press has all that can be
    done about it: Right, Fix, Not important, and the minute or the page it comes from.
--}}
@php($opens = $look['opens'])
<div class="pp-look" id="look-{{ $look['id'] }}" data-look="{{ $look['id'] }}" wire:key="look-{{ $look['id'] }}"
    {{-- From the list of people the mark leads here, and what can be done about it is open already. --}}
    x-data x-init="if (location.hash === '#look-{{ $look['id'] }}') setTimeout(() => { history.replaceState(history.state, '', location.pathname + location.search); $el.querySelector('.fi-dropdown-trigger').dispatchEvent(new MouseEvent('mousedown', { button: 0 })); }, 200)">
    <x-filament::dropdown placement="bottom-start" shift>
        <x-slot name="trigger">
            <button type="button" class="pp-mark" aria-haspopup="menu" aria-label="{{ $words->w('fact.notChecked') }}: {{ $look['about'] }}">@svg('heroicon-o-eye', ['aria-hidden' => 'true'])<span>{{ $words->w('fact.notChecked') }}</span></button>
        </x-slot>
        <x-filament::dropdown.list>
            <x-filament::dropdown.list.item icon="heroicon-m-check" wire:click="right('{{ $look['id'] }}')" x-on:click="close">{{ $words->w('L.right') }}</x-filament::dropdown.list.item>
            <x-filament::dropdown.list.item icon="heroicon-m-pencil" wire:click="mountAction('fix', { fact: '{{ $look['id'] }}' })" x-on:click="close">{{ $words->w('fix') }}</x-filament::dropdown.list.item>
            <x-filament::dropdown.list.item icon="heroicon-m-x-mark" wire:click="notImportant('{{ $look['id'] }}')" x-on:click="close">{{ $words->w('L.skip') }}</x-filament::dropdown.list.item>
            @if (isset($opens['recording']))
                <x-filament::dropdown.list.item tag="a" :icon="$opens['hear'] ? 'heroicon-m-play' : 'heroicon-m-document-text'" :href="$recording($opens['recording'], $opens['ms'])">{{ $words->w($opens['hear'] ? 'hear' : 'open') }} · {{ $words->w('minute', ['time' => \App\Services\Madad\Shown\Clock::at($opens['ms'])]) }}</x-filament::dropdown.list.item>
            @elseif (isset($opens['page']))
                <x-filament::dropdown.list.item icon="heroicon-m-document-text" wire:click="mountAction('paper', { file: '{{ $opens['file'] }}', page: {{ $opens['page'] }} })" x-on:click="close">{{ $words->w('open') }} · {{ $words->w('page', ['n' => $opens['page']]) }}</x-filament::dropdown.list.item>
            @elseif (isset($opens['file']))
                <x-filament::dropdown.list.item tag="a" icon="heroicon-m-document-text" :href="$project.'?tab=files'">{{ $words->w('open') }}</x-filament::dropdown.list.item>
            @endif
        </x-filament::dropdown.list>
    </x-filament::dropdown>
</div>
