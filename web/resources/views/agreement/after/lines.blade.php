{{-- The page to read: what it says about their answer, then its lines in their groups. Drawn behind a sheet it is only a picture. --}}
@php($h = $isDrawn ? 'p' : 'h2')
@if ($note !== null && ! $isDrawn)
    <p class="note" role="alert">{{ $say($note) }}</p>
@endif
@if ($info !== null && $info !== $note && ! $isDrawn)
    <div class="card{{ $isAgreed ? ' good' : ($info === 'late' ? ' warn' : '') }}">
        <p>{{ $say($info) }}</p>
        @if ($isAgreed)
            <a class="btn" href="{{ $here(['lang' => $language, 'step' => 'done']) }}">{{ $say('show_next') }}</a>
        @endif
    </div>
@endif
@if ($standing !== [] && ! $isAgreed && ! $isDrawn)
    <div class="card">
        @foreach ($standing as $sentence)
            <p @class(['t2' => ! $loop->first])>{{ $sentence }}</p>
        @endforeach
        @if ($answered === 'yes')
            <p>{{ $say('waits') }}</p>
        @endif
    </div>
@endif
@if ($isDrawn)
    <p class="h1">{{ $title }}</p>
@else
    {{-- What the page is answered with. It stands once on every page to read, also where nothing can be pressed. --}}
    <form id="page" method="post" action="{{ $here(['lang' => $language]) }}">
        <input type="hidden" name="fingerprint" value="{{ $fingerprint }}">
        <input type="hidden" name="code" value="{{ $code }}">
        @if ($answers && in_array($answered, ['no', 'changes'], true))
            <input type="hidden" name="last" value="{{ $last }}">
            <button class="btn" name="answer" value="back">{{ $say('take_back') }}</button>
        @endif
    </form>
    @if ($answers)
        <input type="hidden" form="go" name="lang" value="{{ $language }}">
        <input type="hidden" form="go" name="seen" value="{{ $seen }}">
    @endif
    <h1>{{ $title }}</h1>
@endif
@if ($look->title() !== '')
    <p class="about narrow">{{ $look->title() }}</p>
@endif
<p class="t2 call">{{ $when }}</p>
@foreach ($look->groups() as $group)
    <section class="group {{ $group['group'] }}">
        <div class="head">
            <{{ $h }} class="h2">{{ $group['title'] }}</{{ $h }}>
            @if ($group['group'] === 'price_dates' && ($isAgreed || $mayYes))
                <span class="chip">{{ $say($isAgreed ? ($isForTwo ? 'both_yes' : 'all_yes_short') : 'needs_yes') }}</span>
            @endif
        </div>
        <ul>
            @foreach ($group['lines'] as $row)
                <li{!! $isDrawn ? '' : ' id="line-'.e($row['id']).'"' !!}>
                    @if ($group['group'] === 'price_dates')
                        @if ($row['who'].$row['about'] !== '')
                            <span class="k">@if ($row['who'] !== ''){{ $row['who'] }} · @endif{{ $row['about'] }}</span>
                        @endif
                        <span class="v">{{ $row['says'] }}</span>
                    @else
                        @if ($group['group'] === 'tasks' && $row['who'] !== '')
                            <span class="face" aria-hidden="true">{{ mb_strtoupper(mb_substr($row['who'], 0, 1)) }}</span>
                        @endif
                        <span class="says">@if ($row['who'] !== '')<b>{{ $row['who'] }}</b> · @endif{{ $row['says'] }}</span>
                    @endif
                    @foreach (array_filter([$row['more'], $row['note'], $row['added'] ? $say('added') : '']) as $small)
                        <span class="s">{{ $small }}</span>
                    @endforeach
                    @if ($row['offered'] !== [] && $mayYes)
                        @if ($isDrawn)
                            <span class="btn">{{ $say($row['days'] ? 'pick_day' : 'pick_one') }}</span>
                        @else
                            <fieldset>
                                <legend>{{ $say($row['days'] ? 'pick_day' : 'pick_one') }}</legend>
                                @foreach ($row['offered'] as $number => $one)
                                    <label class="pick"><input type="radio" form="go" name="pick[{{ $row['id'] }}]" value="{{ $number }}" @checked(($pick[$row['id']] ?? null) === (string) $number)><span>{{ $one }}</span></label>
                                @endforeach
                                <label class="pick"><input type="radio" form="go" name="pick[{{ $row['id'] }}]" value="" @checked(! isset($pick[$row['id']]))><span>{{ $say('leave_open') }}</span></label>
                            </fieldset>
                        @endif
                    @elseif ($row['offered'] !== [])
                        <span class="s">{{ implode(' · ', $row['offered']) }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>
@endforeach
<p class="t2 by">{{ $say('by') }} {{ $say('free') }}</p>
