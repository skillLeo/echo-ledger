{{-- The minute of an earlier call: a press opens it there. In a window of the app, which has only its own call, it is only said. --}}
@if ($moment === null)
    <span class="minute"><bdi>{{ $clock($old['start_ms']) }}</bdi></span>
@else
    <a class="minute" href="{{ $moment($old['call'], $old['start_ms']) }}" target="_blank" rel="noopener" aria-label="{{ $say('hear', ['time' => $clock($old['start_ms'])]) }}">@include('madad.check.icon', ['icon' => 'play'])<bdi>{{ $clock($old['start_ms']) }}</bdi></a>
@endif
