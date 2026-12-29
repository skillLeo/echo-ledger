{{--
    One person or project (App\Filament\Pages\Madad\Person; design picture 23). Each thing that is known has its proof beside
    it and, where there is one, the way to it: the recording at its place or the paper at its page. The rules are a part of
    their own, so their words are in nothing that this page sends.
--}}
@php
    $dir = $words->rtl ? 'rtl' : 'ltr';
    $name = $one['name'];
    $icons = ['agreed' => 'heroicon-o-check-circle', 'document' => 'heroicon-o-document-text', 'changed' => 'heroicon-o-arrow-path', 'open' => 'heroicon-o-clock', 'said' => 'heroicon-o-chat-bubble-left',
        'noted' => 'heroicon-o-pencil', 'unsure' => 'heroicon-o-question-mark-circle', 'cancelled' => 'heroicon-o-x-mark'];
    $counts = $one['counts'];
    $tabs = ['facts' => ['knows', count($one['topics'])], ...($agreed === null ? [] : ['agreed' => ['agreed.tab', count($agreed['pages'])]]), 'calls' => ['calls', $counts['calls']], 'documents' => ['documents', $counts['documents']], 'rules' => ['rules', $counts['rules']]];
@endphp
<x-filament-panels::page>
    @include('filament.madad.people-style')
    <div class="el-pp" lang="{{ $words->lang }}" dir="{{ $dir }}" data-person>
        <nav class="pp-crumbs" aria-label="{{ $words->w('title') }}">
            <a href="{{ \App\Filament\Support\PeoplePages::home() }}">{{ $words->w('title') }}</a><span aria-hidden="true">/</span><bdi aria-current="page">{{ $file->name }}</bdi>
        </nav>
        <div class="pp-head">
            <span class="pp-square pp-on" aria-hidden="true">@svg('heroicon-o-folder')</span>
            <div class="pp-titles">
                <div class="pp-name">
                    <h1><bdi>{{ $file->name }}</bdi></h1>
                    <x-filament::dropdown placement="bottom-start">
                        <x-slot name="trigger">
                            <button type="button" class="pp-small pp-round" aria-label="{{ $words->w('who') }} {{ $words->w('label.'.($one['kind'] ?? 'none')) }}">{{ $words->w('label.'.($one['kind'] ?? 'none')) }}@svg('heroicon-m-chevron-down', ['aria-hidden' => 'true'])</button>
                        </x-slot>
                        <x-filament::dropdown.list>
                            @foreach ([...\App\Models\Client::KINDS, null] as $kind)
                                <x-filament::dropdown.list.item wire:click="label({{ $kind === null ? 'null' : '\''.$kind.'\'' }})" x-on:click="close" :icon="$kind === $one['kind'] ? 'heroicon-m-check' : null">{{ $words->w('label.'.($kind ?? 'none')) }}</x-filament::dropdown.list.item>
                            @endforeach
                        </x-filament::dropdown.list>
                    </x-filament::dropdown>
                </div>
                <p>{{ $words->w('aboutOne', ['name' => $name]) }}</p>
                @if ($where['at'] !== null || $where['guess'] !== null || $where['asks'])
                    <div class="pp-where" data-where>
                        @svg('heroicon-o-globe-alt', ['aria-hidden' => 'true'])
                        @if ($where['at'] !== null)
                            <b>{{ $where['at'] }}</b>
                            @if ($where['time'] !== null)<span class="pp-calm">{{ $where['time'] }}</span>@endif
                            <button type="button" class="pp-small pp-plain" wire:click="mountAction('where')">{{ $words->w($where['time'] === null ? 'whichCity' : 'change') }}</button>
                            <button type="button" class="pp-small pp-plain" wire:click="takeAway">{{ $words->w('takeAway') }}</button>
                        @else
                            @if ($where['guess'] !== null)
                                <b>{{ $words->w('whereIs', ['name' => $name]) }} {{ $words->w('isIt', ['place' => $where['guess']]) }}</b>
                                <button type="button" class="pp-small pp-soft" wire:click="sayYes('{{ $where['place'] }}')">{{ $words->w('yes') }}</button>
                                <button type="button" class="pp-small" wire:click="mountAction('where')">{{ $words->w('otherPlace') }}</button>
                                <button type="button" class="pp-small pp-plain" wire:click="takeAway">{{ $words->w('no') }}</button>
                            @else
                                <button type="button" class="pp-small" wire:click="mountAction('where')">{{ $words->w('whereIs', ['name' => $name]) }}</button>
                            @endif
                            <span class="pp-quiet">{{ $words->w('whereWhy') }}</span>
                        @endif
                    </div>
                @endif
                @if ($people !== [])
                    <div class="pp-where" data-forms>
                        @svg('heroicon-o-user', ['aria-hidden' => 'true'])
                        @if (count($people) > 1)<span class="pp-calm">{{ $words->w('formOfThem') }}</span>@endif
                        @foreach ($people as ['name' => $who, 'spoken_to_as' => $form])
                            @php
                                $called = \App\Services\Madad\Shown\PeopleView::short($who);
                                [$ask, $is] = [$words->w('formAsk', ['name' => $called]), $words->w('form.'.($form ?? 'none'))];
                            @endphp
                            <x-filament::dropdown placement="bottom-start" wire:key="form-{{ $loop->index }}">
                                <x-slot name="trigger">
                                    <button type="button" class="pp-small @if ($form !== null) pp-plain @endif" aria-label="{{ $ask }} {{ $is }}">@if ($form === null && count($people) === 1){{ $ask }}@else<span><bdi>{{ $called }}</bdi>: {{ $is }}</span>@endif @svg('heroicon-m-chevron-down', ['aria-hidden' => 'true'])</button>
                                </x-slot>
                                <x-filament::dropdown.list>
                                    @foreach (['him', 'her', null] as $choice)
                                        <x-filament::dropdown.list.item wire:click="speakOf({{ \Illuminate\Support\Js::from($who) }}, {{ \Illuminate\Support\Js::from($choice) }})" x-on:click="close" :icon="$choice === $form ? 'heroicon-m-check' : null">{{ $words->w('form.'.($choice ?? 'none')) }}</x-filament::dropdown.list.item>
                                    @endforeach
                                </x-filament::dropdown.list>
                            </x-filament::dropdown>
                        @endforeach
                        @if (in_array(null, array_column($people, 'spoken_to_as'), true))<span class="pp-quiet">{{ $words->w('formWhy') }}</span>@endif
                    </div>
                @endif
            </div>
            <div class="pp-does">
                <a class="pp-link" href="{{ $project }}">{{ $words->w('everything') }}</a>
                {{ $this->renameProjectAction }}
            </div>
        </div>

        <section class="pp-order" aria-label="{{ $words->w('order') }}">
            <p>{{ $words->w('order') }}</p>
            <ol>
                @foreach ([['thisCall', $words->w('thisCallAbout')], ['calls', $words->n('saved', $counts['calls'])], ['documents', $words->n('files', $counts['documents'])], ['rules', $words->n('rules', $counts['rules'])]] as [$what, $about])
                    <li><span class="pp-number @if ($loop->first) pp-on @endif" aria-hidden="true">{{ $loop->iteration }}</span><span><b>{{ $words->w($what) }}</b><span class="pp-quiet">{{ $about }}</span></span></li>
                @endforeach
            </ol>
        </section>

        <div class="pp-tabs" role="tablist" aria-label="{{ $file->name }}"
            x-data x-init="const on = $el.querySelector('[aria-selected=true]').getBoundingClientRect(), all = $el.getBoundingClientRect(); $el.scrollLeft += (on.left + on.right - all.left - all.right) / 2"
            x-on:keydown="const step = { ArrowRight: 1, ArrowLeft: -1 }[$event.key]; if (step) { const all = [...$el.children]; const to = all[(all.indexOf(document.activeElement) + step * {{ $words->rtl ? -1 : 1 }} + all.length) % all.length]; to.focus(); to.click(); }">
            @foreach ($tabs as $key => [$word, $count])
                <button type="button" role="tab" id="pp-tab-{{ $key }}" aria-controls="pp-panel" aria-selected="{{ $key === $at ? 'true' : 'false' }}" tabindex="{{ $key === $at ? '0' : '-1' }}" wire:click="$set('tab', '{{ $key }}')">{{ $words->w($word) }} <span>{{ $count }}</span></button>
            @endforeach
        </div>

        <div id="pp-panel" role="tabpanel" aria-labelledby="pp-tab-{{ $at }}" wire:key="panel-{{ $at }}">
            @if ($at === 'facts' && ($one['topics'] !== [] || $one['not_heard'] !== []))
                <ul class="pp-rows pp-facts" aria-label="{{ $words->w('knows') }}">
                    @foreach ($one['topics'] as $row)
                        <li class="pp-row pp-fact" wire:key="fact-{{ $row['id'] }}" @if ($row['look'] !== null) data-unchecked @endif>
                            <div class="pp-what">
                                <p class="pp-quiet pp-said" lang="{{ $row['topic']['lang'] }}" dir="{{ $row['topic']['dir'] }}">{{ $row['topic']['text'] }}</p>
                                <b class="pp-said" lang="{{ $row['value']['lang'] }}" dir="{{ $row['value']['dir'] }}">{{ $row['value']['text'] }}</b>
                                @includeWhen($row['look'] !== null, 'filament.madad.not-checked', ['look' => $row['look']])
                                @if ($row['before'] !== null)<p class="pp-quiet">{{ $row['before'] }}</p>@endif
                                @foreach ($row['notes'] as $note)
                                    <div @if ($note['look'] !== null) data-unchecked @endif>
                                        <p class="pp-quiet pp-said" lang="{{ $note['lang'] }}" dir="{{ $note['dir'] }}">{{ $note['text'] }}</p>
                                        @includeWhen($note['look'] !== null, 'filament.madad.not-checked', ['look' => $note['look']])
                                    </div>
                                @endforeach
                            </div>
                            <div class="pp-proof">
                                @if ($row['quote'] !== null)<p class="pp-said" lang="{{ $row['quote']['lang'] }}" dir="{{ $row['quote']['dir'] }}">{{ $row['quote']['text'] }}</p>@endif
                                <p class="pp-quiet">{{ $row['proof'] }}</p>
                            </div>
                            <div class="pp-end">
                                <span class="pp-state" data-state="{{ $row['state'] }}">@svg($icons[$row['state']], ['aria-hidden' => 'true']){{ $row['says'] }}</span>
                                @if (isset($row['opens']['recording']))
                                    @php($hear = $row['opens']['hear'])
                                    <a class="pp-small pp-soft" href="{{ $recording($row['opens']['recording'], $row['opens']['ms']) }}" aria-label="{{ $words->w($hear ? 'hearOf' : 'openOf', ['what' => $row['topic']['text']]) }}">@svg($hear ? 'heroicon-o-play' : 'heroicon-o-document-text', ['aria-hidden' => 'true']){{ $words->w($hear ? 'hear' : 'open') }}</a>
                                @elseif (isset($row['opens']['page']))
                                    <button type="button" class="pp-small pp-soft" wire:click="mountAction('paper', { file: '{{ $row['opens']['file'] }}', page: {{ $row['opens']['page'] }} })" aria-label="{{ $words->w('openOf', ['what' => $row['topic']['text']]) }}">@svg('heroicon-o-document-text', ['aria-hidden' => 'true']){{ $words->w('open') }}</button>
                                @elseif (isset($row['opens']['file']))
                                    <a class="pp-small pp-soft" href="{{ $project }}?tab=files" aria-label="{{ $words->w('openOf', ['what' => $row['topic']['text']]) }}">@svg('heroicon-o-document-text', ['aria-hidden' => 'true']){{ $words->w('open') }}</a>
                                @endif
                            </div>
                        </li>
                    @endforeach
                    {{-- Two engines heard something else there. It is no fact: only the way to the line, where the words are put right. --}}
                    @foreach ($one['not_heard'] as $place)
                        @php($hear = $place['opens']['hear'])
                        <li class="pp-row pp-fact" wire:key="not-heard-{{ $place['opens']['recording'] }}-{{ $place['opens']['ms'] }}" data-not-heard>
                            <div class="pp-what"><span class="pp-state" data-state="unsure">@svg($icons['unsure'], ['aria-hidden' => 'true']){{ $words->w('line.notHeard') }}</span></div>
                            <div class="pp-proof"><p class="pp-quiet">{{ $place['proof'] }}</p></div>
                            <div class="pp-end">
                                <a class="pp-small pp-soft" href="{{ $recording($place['opens']['recording'], $place['opens']['ms']) }}" aria-label="{{ $words->w($hear ? 'hearOf' : 'openOf', ['what' => $place['proof']]) }}">@svg($hear ? 'heroicon-o-play' : 'heroicon-o-document-text', ['aria-hidden' => 'true']){{ $words->w($hear ? 'hear' : 'open') }}</a>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @elseif ($at === 'facts')
                <div class="pp-empty">
                    <h2>{{ $words->w('knowsNothing') }}</h2>
                    <p class="pp-calm">{{ $words->w('knowsNothingAbout') }}</p>
                    <x-filament::button tag="a" href="{{ $project }}?tab=files">{{ $words->w('uploadFiles') }}</x-filament::button>
                </div>
            @elseif ($at === 'agreed')
                @include('filament.madad.agreed')
            @elseif ($at === 'calls' && $one['calls'] !== [])
                <ul class="pp-rows" aria-label="{{ $words->w('calls') }}">
                    @foreach ($one['calls'] as $call)
                        <li class="pp-row" wire:key="call-{{ $call['id'] }}">
                            @svg($call['icon'], ['aria-hidden' => 'true', 'class' => 'pp-calm'])
                            <div class="pp-what">
                                <b class="pp-said" lang="{{ $call['title']['lang'] }}" dir="{{ $call['title']['dir'] }}">{{ $call['title']['text'] }}</b>
                                <p class="pp-quiet">{{ $call['about'] }}</p>
                            </div>
                            <div class="pp-end">
                                <span class="pp-quiet">{{ $call['facts'] }}</span>
                                <a class="pp-small pp-soft" href="{{ $recording($call['id']) }}" aria-label="{{ $words->w('openOf', ['what' => $call['title']['text']]) }}">{{ $words->w('open') }}</a>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @elseif ($at === 'calls')
                <div class="pp-empty">
                    <h2>{{ $words->w('noCalls') }}</h2>
                    <p class="pp-calm">{{ $words->w('noCallsAbout', ['name' => $name]) }}</p>
                </div>
            @elseif ($at === 'documents')
                <div class="pp-rules">
                    <ul class="pp-rows" aria-label="{{ $words->w('documents') }}">
                        @foreach ($one['documents'] as $paper)
                            <li class="pp-row" wire:key="paper-{{ $paper['id'] }}">
                                @svg('heroicon-o-document-text', ['aria-hidden' => 'true', 'class' => 'pp-calm'])
                                <div class="pp-what">
                                    <b class="pp-said" lang="{{ $paper['name']['lang'] }}" dir="{{ $paper['name']['dir'] }}">{{ $paper['name']['text'] }}</b>
                                    <p class="pp-quiet">{{ $paper['about'] }}</p>
                                </div>
                                <div class="pp-end"><span class="{{ $paper['failed'] ? 'pp-open' : 'pp-quiet' }}">{{ $paper['state'] }}</span></div>
                            </li>
                        @endforeach
                    </ul>
                    <div><x-filament::button tag="a" color="gray" href="{{ $project }}?tab=files">{{ $words->w('uploadFiles') }}</x-filament::button></div>
                </div>
            @else
                @livewire(\App\Livewire\Madad\OwnRules::class, ['projectId' => (string) $file->id], key('own-rules-'.$file->id))
            @endif
        </div>
    </div>
</x-filament-panels::page>
