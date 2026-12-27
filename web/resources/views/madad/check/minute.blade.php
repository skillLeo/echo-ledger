{{-- The minute of a line: a press plays that moment. Only its owner ever has it. --}}
@if ($sound !== null)
    <button type="button" class="minute" data-hear="{{ $line['start_ms'] }}" data-end="{{ $line['end_ms'] }}" aria-label="{{ $say('hear', ['time' => $clock($line['start_ms'])]) }}">@include('madad.check.icon', ['icon' => 'play'])<bdi>{{ $clock($line['start_ms']) }}</bdi></button>
@else
    <span class="minute">{{ $clock($line['start_ms']) }}</span>
@endif
