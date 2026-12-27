{{-- For a version that is not sent: change it, or take the agreement back. The form stands apart, as this can be inside of another one. --}}
@if ($standing !== null)
    <div class="ways-back">
        @if ($change !== null)
            <a class="btn" href="{{ $change.(str_contains($here, '?lang=') ? '&lang='.$language : '') }}">{{ $say('change_it') }}</a>
        @endif
        <details class="back"><summary>{{ $say('take_back') }}</summary>
            <p>{{ $say('take_back_text') }}</p>
            <button class="btn" form="take-back" name="do" value="take_back" formnovalidate>{{ $say('take_back') }}</button>
        </details>
    </div>
@endif
