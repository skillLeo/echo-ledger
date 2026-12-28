{{-- No page is left in this month, before one is made: why, from when there are new ones, and what was heard, to take along without a page. --}}
@php
    $plain = static fn (string $key, array $with = []): string => \App\Services\Madad\Checking\CheckWords::say($language, $key, $with);
    // A sentence with a price and a day in it is two facts and one line.
    $rows = array_values(array_unique(array_map(static fn (array $line): string => $clock($line['at_ms']).' · '.match ($line['by']) { 'me' => $plain('by_me').': ', 'them' => $them.': ', default => '' }.$line['words']
        .($line['right'] === null ? '' : ' '.$plain('notes_right', ['right' => $line['right']])).($line['in_doubt'] ? ' '.$plain('notes_doubt') : ''), $notes)));
    $copy = implode("\n", [$plain('notes_of', ['person' => $them, 'day' => $day($check->call->started_at)]), $plain('notes_today'), ...(\App\Services\Madad\Checking\HeardSoFar::isChecked($notes) ? [] : [$plain('heard_unchecked')]), '', ...$rows, '', $plain('notes_rest')]);
@endphp
<h1>{{ $say($month['limit'] === 0 ? 'month_none' : 'month_full') }}</h1>
{{-- The middle of the day: it is the same day for whoever reads it in another time zone. --}}
<p class="t2 lead">@if ($month['limit'] !== 0){{ $say('month_full_text', ['of' => $month['limit'], 'day' => $day($month['next']->copy()->addHours(12))]) }} @endif{{ $say('month_safe') }}</p>
@if ($notes !== [])
    <section class="taken">
        <h2><label for="notes">{{ $say('notes') }}</label></h2>
        <textarea class="field" id="notes" dir="{{ $dir }}" rows="{{ min(18, 2 * count($rows) + 8) }}" readonly>{{ $copy }}</textarea>
        <div class="acts">
            <button type="button" class="btn main" data-copy="notes" data-done="{{ $say('copied') }}" hidden>@include('madad.check.icon', ['icon' => 'copy'])<span aria-live="polite">{{ $say('copy_notes') }}</span></button>
            <a class="btn" href="{{ $recording }}">{{ $say($inWindow ? 'close' : 'open_call') }}</a>
        </div>
    </section>
@else
    <p class="note">{{ $say('no_notes') }}</p>
    <a class="btn main wide" href="{{ $recording }}">{{ $say($inWindow ? 'close' : 'open_call') }}</a>
@endif
