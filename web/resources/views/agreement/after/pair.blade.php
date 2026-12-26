<span class="pair">
    @if ($old !== '')
        <del><span class="hear">{{ $say('before') }}: </span><i aria-hidden="true">&minus;</i> {{ $old }}</del>
    @endif
    @if ($new !== '')
        <ins><span class="hear">{{ $say('after') }}: </span><i aria-hidden="true">+</i> {{ $new }}</ins>
    @endif
</span>
