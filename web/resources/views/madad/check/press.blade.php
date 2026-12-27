{{-- One button that is one press. Everything it says to the server stands in its own form, so it works without a script too. --}}
<form method="post" action="{{ $here('.change', $with ?? []) }}" class="press">
    @csrf
    <input type="hidden" name="do" value="{{ $do }}">
    <input type="hidden" name="id" value="{{ $id ?? '' }}">
    @foreach ($fields ?? [] as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach
    <button class="{{ $class ?? 'btn' }}"><bdi>{{ $text }}</bdi></button>
</form>
