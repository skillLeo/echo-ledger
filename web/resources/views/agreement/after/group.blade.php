{{-- One group of lines. The price and the dates stand in the box that needs a yes. --}}
<section class="group {{ $group['group'] }}">
    @if ($group['title'] !== '')
    <div class="head">
        <{{ $h }} class="h2">{{ $group['title'] }}</{{ $h }}>
        @if ($group['group'] === 'price_dates' && ($isAgreed || $mayYes))
            <span class="chip">{{ $say(match (true) { $isAgreed && $toSign => 'signed', $isAgreed => $isForTwo ? 'both_yes' : 'all_yes_short', default => 'needs_yes' }) }}</span>
        @endif
    </div>
    @endif
    <ul>
        @foreach ($group['lines'] as $row)
            <li{!! $isDrawn ? '' : ' id="line-'.e($row['id']).'"' !!}{!! $answers ? ' class="has-pen"' : '' !!}>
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
                @if ($answers && $isDrawn)
                    <span class="pen">@include('agreement.after.icon', ['icon' => 'pen'])</span>
                @elseif ($answers)
                    <button class="pen" form="go" name="edit" value="{{ $numbers[$row['id']] ?? '' }}" aria-label="{{ str_replace(':what', implode(' · ', array_filter([$row['who'], $row['about']])) ?: $row['says'], $say('edit_line')) }}">@include('agreement.after.icon', ['icon' => 'pen'])</button>
                @endif
            </li>
        @endforeach
    </ul>
</section>
