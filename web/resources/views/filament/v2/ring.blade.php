{{--
    How far something on its way is: one thin ring, round a row's mark or before a line (`line`). Its arc is there only where
    the server knows how far (`percent`); without it the ring is an empty circle and says nothing to a screen reader.
--}}
<span @class(['v2-ring', 'is-line' => $line ?? false, 'is-none' => $percent === null]) style="--ring: {{ $percent ?? 0 }}"
    @if ($percent === null) aria-hidden="true" @else role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}" aria-label="{{ $label }}" @endif>
    <svg viewBox="0 0 32 32" fill="none" focusable="false" aria-hidden="true"><circle class="v2-ring-track" cx="16" cy="16" r="15" /><circle class="v2-ring-arc" cx="16" cy="16" r="15" pathLength="100" stroke-linecap="round" /></svg>
</span>
