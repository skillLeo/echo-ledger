{{-- The tab Agreed (design picture 63): the pages both sides said yes to, and the newest one word for word. --}}
@if ($agreed['pages'] === [])
    <div class="pp-empty">
        <h2>{{ $words->w('agreed.none') }}</h2>
        <p class="pp-calm">{{ $words->w('agreed.noneAbout', ['name' => $name]) }}</p>
    </div>
@else
    <div class="pp-deal">
        <section aria-labelledby="pp-deal-pages">
            <h2 id="pp-deal-pages">{{ $words->w('agreed.pages') }}</h2>
            <ul class="pp-rows">
                @foreach ($agreed['pages'] as $row)
                    <li class="pp-row" @if ($row['is'] === 'signed') data-signed @endif wire:key="agreed-{{ $row['id'] }}">
                        <span class="pp-square pp-deal-icon @if ($row['is'] !== 'call') pp-on @endif" aria-hidden="true">@svg(['signed' => 'heroicon-o-pencil-square', 'confirmed' => 'heroicon-o-document-check', 'call' => 'heroicon-o-phone'][$row['is']])</span>
                        <div class="pp-what">
                            <b class="pp-said" lang="{{ $row['title']['lang'] }}" dir="{{ $row['title']['dir'] }}">{{ $row['title']['text'] }}</b>
                            <p class="pp-quiet">{{ $row['about'] }}</p>
                        </div>
                        <div class="pp-end">
                            <span class="pp-state pp-good">@svg($row['is'] === 'call' ? 'heroicon-o-check' : 'heroicon-o-check-circle', ['aria-hidden' => 'true']){{ $row['state'] }}</span>
                            @if ($row['open'] !== null)
                                <a class="pp-small pp-soft" href="{{ $row['open'] }}" aria-label="{{ $words->w('openOf', ['what' => $row['title']['text']]) }}">@svg('heroicon-o-document-text', ['aria-hidden' => 'true']){{ $words->w('open') }}</a>
                            @elseif ($row['hear'] !== null)
                                <a class="pp-small pp-soft" href="{{ $recording($row['hear']['recording'], $row['hear']['ms']) }}" aria-label="{{ $words->w('hearOf', ['what' => $row['title']['text']]) }}">@svg('heroicon-o-play', ['aria-hidden' => 'true']){{ $words->w('hear') }}</a>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
        @if ($agreed['quote'] !== null)
            <section aria-labelledby="pp-deal-quote">
                <h2 id="pp-deal-quote">{{ $agreed['quote']['about'] }}</h2>
                <p class="pp-quiet">{{ $words->w('agreed.quoted') }}</p>
                <div class="pp-deal-quote">
                    <ul>
                        @foreach ($agreed['quote']['lines'] as $line)
                            <li class="pp-said" lang="{{ $line['lang'] }}" dir="{{ $line['dir'] }}">{{ $line['text'] }}</li>
                        @endforeach
                    </ul>
                    @if ($agreed['quote']['open'] !== null)
                        <a class="pp-small pp-soft" href="{{ $agreed['quote']['open'] }}" aria-label="{{ $words->w('openOf', ['what' => $agreed['quote']['about']]) }}">@svg('heroicon-o-document-text', ['aria-hidden' => 'true']){{ $words->w('open') }}</a>
                    @endif
                </div>
                @foreach ($agreed['quote']['asked'] as $asked)
                    <div class="pp-deal-quote" data-asked>
                        <p><span class="pp-quiet">{{ $asked['about'] }}</span><b class="pp-said" lang="{{ $asked['line']['lang'] }}" dir="{{ $asked['line']['dir'] }}">{{ $asked['line']['text'] }}</b></p>
                        @if ($asked['open'] !== null)
                            <a class="pp-small pp-soft" href="{{ $asked['open'] }}" aria-label="{{ $words->w('openOf', ['what' => $asked['line']['text']]) }}">@svg('heroicon-o-document-text', ['aria-hidden' => 'true']){{ $words->w('open') }}</a>
                        @endif
                    </div>
                @endforeach
            </section>
        @endif
    </div>
@endif
