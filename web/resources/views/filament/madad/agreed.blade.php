{{-- The tab Agreed (design picture 63): the pages both sides said yes to, what changed step by step, and how strong it is. --}}
@if ($agreed['pages'] === [])
    <div class="pp-empty">
        <h2>{{ $words->w('agreed.none') }}</h2>
        <p class="pp-calm">{{ $words->w('agreed.noneAbout', ['name' => $name]) }}</p>
    </div>
@else
    <div class="pp-deal">
        <div class="pp-deal-main">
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
            @if ($agreed['quotes'] !== [])
                <section aria-labelledby="pp-deal-look">
                    <h2 id="pp-deal-look">{{ $words->w('agreed.look') }}</h2>
                    <p class="pp-quiet">{{ $words->w('agreed.lookAbout') }}</p>
                    <ul class="pp-rows">
                        @foreach ($agreed['quotes'] as $row)
                            <li class="pp-row" wire:key="quote-{{ $row['id'] }}">
                                <span class="pp-square pp-deal-icon" aria-hidden="true">@svg('heroicon-o-eye')</span>
                                <div class="pp-what">
                                    <b class="pp-said" lang="{{ $row['title']['lang'] }}" dir="{{ $row['title']['dir'] }}">{{ $row['title']['text'] }}</b>
                                    <p class="pp-quiet">{{ $row['about'] }}</p>
                                </div>
                                @if ($row['open'] !== null)
                                    <div class="pp-end">
                                        <a class="pp-small pp-soft" href="{{ $row['open'] }}" aria-label="{{ $words->w('openOf', ['what' => $row['title']['text']]) }}">@svg('heroicon-o-document-text', ['aria-hidden' => 'true']){{ $words->w('open') }}</a>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
            @if ($agreed['steps'] !== [])
                <section aria-labelledby="pp-deal-steps">
                    <h2 id="pp-deal-steps">{{ $words->w('agreed.steps') }}</h2>
                    <ul class="pp-deal-things">
                        @foreach ($agreed['steps'] as $thing)
                            <li>
                                <b class="pp-said" lang="{{ $thing['topic']['lang'] }}" dir="{{ $thing['topic']['dir'] }}">{{ $thing['topic']['text'] }}</b>
                                <ol>
                                    @foreach ($thing['steps'] as $step)
                                        <li>
                                            <div data-step="{{ $step['is'] }}">
                                                @if ($step['is'] === 'was')<s>{{ $step['value'] }}</s>@else<span>{{ $step['value'] }}</span>@endif
                                                <small>{{ $step['about'] }}</small>
                                            </div>
                                        </li>
                                    @endforeach
                                </ol>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
        <aside class="pp-deal-side" aria-labelledby="pp-deal-strong">
            <h2 id="pp-deal-strong">{{ $words->w('agreed.howStrong') }}</h2>
            <p class="pp-quiet">{{ $words->w('agreed.strongest') }}</p>
            <ol>
                @foreach ($agreed['levels'] as $level)
                    <li @if ($level['best']) data-best aria-current="true" @endif>
                        <span class="pp-deal-bars" aria-hidden="true">@for ($bar = 1; $bar <= 4; $bar++)<i @if ($bar <= $level['bars']) data-on @endif></i>@endfor</span>
                        <span><b>{{ $level['title'] }}</b><span class="pp-quiet">{{ $level['about'] }}</span></span>
                    </li>
                @endforeach
            </ol>
            @if ($agreed['waits'])<p class="pp-deal-note">{{ $words->w('agreed.stays') }}</p>@endif
        </aside>
    </div>
@endif
