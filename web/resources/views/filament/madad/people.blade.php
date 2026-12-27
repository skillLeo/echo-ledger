{{--
    People & projects (App\Filament\Pages\Madad\People; design pictures 22 and 25). The search and the labels work in the
    browser, on the cards that are here: nothing that is typed leaves the page. Its direction and language are its own.
--}}
@php
    $dir = $words->rtl ? 'rtl' : 'ltr';
    $some = $people !== [];
@endphp
<x-filament-panels::page>
    @include('filament.madad.people-style')
    <div class="el-pp" lang="{{ $words->lang }}" dir="{{ $dir }}" data-people
        x-data="{
            q: '', label: '',
            fold(text) { return text.normalize('NFKD').replace(/\p{M}|[\u2066-\u2069]/gu, '').replace(/(\d),(?=\d{3})/g, '$1').toLowerCase() },
            fits(card) { return (this.label === '' || card.dataset.label === this.label) && this.fold(this.q).split(/\s+/).every((word) => card.dataset.find.includes(word)) },
            none() { return (this.q !== '' || this.label !== '') && ! [...this.$refs.cards.children].some((card) => this.fits(card)) },
        }">
        @if ($some)
            <div class="pp-head">
                <div class="pp-titles">
                    <h1>{{ $words->w('title') }}</h1>
                    <p>{{ $words->w('about') }}</p>
                </div>
                <div class="pp-does">
                    <a class="pp-link" href="{{ \App\Filament\Resources\Clients\ClientResource::getUrl('index') }}">{{ $words->w('archivedShared') }}</a>
                    {{ $this->addAction }}
                </div>
            </div>
            <div class="pp-tools">
                <div class="pp-labels" role="group" aria-label="{{ $words->w('filter') }}">
                    <button type="button" class="pp-chip" x-bind:aria-pressed="label === ''" aria-pressed="true" x-on:click="label = ''">{{ $words->w('all') }} {{ count($people) }}</button>
                    @foreach ($labels as $kind => $count)
                        <button type="button" class="pp-chip" x-bind:aria-pressed="label === '{{ $kind }}'" aria-pressed="false" x-on:click="label = label === '{{ $kind }}' ? '' : '{{ $kind }}'">{{ $words->w('labels.'.$kind) }} {{ $count }}</button>
                    @endforeach
                </div>
                <input type="search" class="pp-field pp-search" x-model="q" placeholder="{{ $words->w('search') }}" aria-label="{{ $words->w('search') }}" autocomplete="off" spellcheck="false" maxlength="100">
            </div>
            <div class="pp-grid" x-ref="cards">
                @foreach ($people as $one)
                    <article class="pp-card @if ($one['soon']) pp-soon @endif" wire:key="person-{{ $one['id'] }}" data-find="{{ $one['find'] }}" data-label="{{ $one['kind'] }}" x-show="fits($el)">
                        <div class="pp-card-head">
                            <span class="pp-square @if ($one['soon']) pp-on @endif" aria-hidden="true">{{ $one['letter'] }}</span>
                            <div>
                                <h2><a href="{{ \App\Filament\Support\PeoplePages::fileUrl($one['id']) }}" lang="{{ $one['name']['lang'] }}" title="{{ $one['name']['text'] }}"><bdi>{{ $one['name']['text'] }}</bdi></a></h2>
                                <p class="pp-quiet">{{ $one['about'] }}</p>
                            </div>
                        </div>
                        <p class="pp-when">@svg('heroicon-o-calendar', ['aria-hidden' => 'true'])<span>{{ $one['when'] }}</span></p>
                        <dl>
                            <div><dt>{{ $words->w($one['interview'] ? 'mustHave' : 'lastAgreed') }}</dt><dd>{{ $one['agreed'] }}</dd></div>
                            <div><dt>{{ $words->w($one['interview'] ? 'toPrepare' : 'toSettle') }}</dt><dd>
                                @forelse ($one['settle'] as $point)
                                    <span class="pp-point" @if ($point['look'] !== null) data-unchecked @endif>{{ $point['text'] }}
                                        @if ($point['look'] !== null)
                                            <a class="pp-mark" href="{{ \App\Filament\Support\PeoplePages::fileUrl($one['id']) }}#look-{{ $point['look']['id'] }}" aria-label="{{ $words->w('fact.notChecked') }}: {{ $point['look']['about'] }}">@svg('heroicon-o-eye', ['aria-hidden' => 'true'])<span>{{ $words->w('fact.notChecked') }}</span></a>
                                        @endif
                                    </span>
                                @empty
                                    {{ $words->w('nothing') }}
                                @endforelse
                            </dd></div>
                        </dl>
                        <div class="pp-foot">
                            <span class="{{ $one['has_agreed'] ? 'pp-good' : 'pp-calm' }}">@svg('heroicon-o-check-circle', ['aria-hidden' => 'true']){{ $one['agreed_count'] }}</span>
                            <span class="{{ $one['has_open'] ? 'pp-open' : 'pp-calm' }}">@svg($one['has_open'] ? 'heroicon-o-clock' : 'heroicon-o-check', ['aria-hidden' => 'true']){{ $one['open_count'] }}</span>
                        </div>
                    </article>
                @endforeach
            </div>
            <div class="pp-empty" role="status" x-cloak x-show="none()">
                <h2>{{ $words->w('noneFound') }}</h2>
                <p class="pp-quiet">{{ $words->w('noneFoundAbout') }}</p>
                <button type="button" class="pp-small" x-on:click="q = ''; label = ''">{{ $words->w('clearSearch') }}</button>
            </div>
        @else
            <section class="pp-first">
                <div class="pp-drawn" aria-hidden="true">
                    <ul>
                        @foreach (['onlyCalls' => 'heroicon-o-phone', 'documents' => 'heroicon-o-document-text', 'rules' => 'heroicon-o-chat-bubble-bottom-center-text'] as $what => $icon)
                            <li>@svg($icon)<span>{{ $words->w($what) }}</span></li>
                        @endforeach
                    </ul>
                    <span class="pp-stem"></span>
                    <span class="pp-square pp-on">@svg('heroicon-o-users')</span>
                    <span class="pp-stem"></span>
                    <div class="pp-agreed">
                        <span class="pp-good">@svg('heroicon-o-check-circle')</span>
                        <span><b>{{ $words->w('firstAgreed', ['value' => '5,000']) }}</b><span class="pp-quiet">{{ $words->dots(\App\Services\Madad\Shown\ValueWords::day('2026-12-01', $words->lang, weekday: false), $words->w('minute', ['time' => '14:32'])) }}</span></span>
                    </div>
                </div>
                <div>
                    <h1>{{ $words->w('title') }}</h1>
                    <p class="pp-calm">{{ $words->w('firstAbout') }}</p>
                </div>
                <ul class="pp-kinds">
                    @foreach (\App\Models\Client::KINDS as $kind)
                        <li>{{ $words->w('label.'.$kind) }}</li>
                    @endforeach
                </ul>
                <ol class="pp-steps">
                    @foreach (['first1', 'first2', 'first3'] as $step)
                        <li><span class="pp-number" aria-hidden="true">{{ $loop->iteration }}</span><span>{{ $words->w($step) }}</span></li>
                    @endforeach
                </ol>
                {{ $this->addAction->extraAttributes(['style' => 'width: 100%']) }}
                <a class="pp-link" href="{{ \App\Filament\Resources\Clients\ClientResource::getUrl('index') }}">{{ $words->w('archivedShared') }}</a>
            </section>
        @endif

        @if ($some && ($loose['count'] > 0 || $filedIn !== null))
            <section class="pp-loose" data-loose>
                <span class="pp-square" aria-hidden="true">@svg('heroicon-o-phone')</span>
                <div role="status">
                    <h2>{{ $filedIn !== null ? $words->w('filed', ['name' => $filedIn]) : $words->n('loose', $loose['count']) }}</h2>
                    @if ($filedIn === null)
                        <p class="pp-calm">{{ $suggestion === null ? $words->w('loose.none') : $words->w('loose.'.$suggestion['reason'], ['name' => $suggestion['name']]) }}</p>
                    @elseif ($loose['count'] > 0)
                        <p class="pp-calm">{{ $words->n('loose', $loose['count']) }}</p>
                    @endif
                </div>
                <div class="pp-does">
                    @if ($filedIn !== null)
                        <x-filament::button color="gray" wire:click="putBack" wire:loading.attr="disabled">{{ $words->w('undo') }}</x-filament::button>
                    @elseif ($suggestion !== null)
                        <x-filament::button wire:click="putIn('{{ $suggestion['id'] }}', '{{ implode(',', $suggestion['calls']) }}')" wire:loading.attr="disabled">{{ $words->w('putInFile', ['name' => $suggestion['name']]) }}</x-filament::button>
                    @endif
                    @if ($loose['count'] > 0)
                        {{ $this->chooseAction }}
                    @endif
                </div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
