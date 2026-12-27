<fieldset>
    <legend>{{ $say('who') }}</legend>
    <div class="acts">
        @foreach (['me' => $say('me'), 'them' => $them] as $one => $name)
            <label class="pick"><input type="radio" name="who" value="{{ $one }}" @checked($picked === $one)><span><bdi>{{ $name }}</bdi></span></label>
        @endforeach
    </div>
    @if ($error('who'))<p class="wrong" role="alert">{{ $say($no->word) }}</p>@endif
</fieldset>
