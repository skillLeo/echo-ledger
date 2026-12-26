{{-- A line of the owner's own. What was said in the call stands above it for them alone: its fields begin empty, so no quote gets onto the page. --}}
@php
    $text = static fn (mixed $is, string $else): string => is_string($is) ? $is : $else;
    $row = array_find($leftOut, static fn (array $one): bool => $one['id'] === $add);
    $missing = array_find($notSaid, static fn (array $one): bool => 'not_said:'.$one['id'] === $add);
    $picked = $text($typed['group'] ?? null, $missing === null ? '' : 'terms');
@endphp
<form method="post" action="{{ $here('.change') }}" class="edit own" id="edit" data-keep="{{ $add }}">
    @csrf
    <input type="hidden" name="do" value="add"><input type="hidden" name="id" value="{{ $add === 'new' ? '' : $add }}">
    <h2>{{ $say('new') }}</h2>
    <p class="hint">{{ $say('new_text') }}</p>
    @if ($row !== null)<p class="heard-as" dir="auto">{{ $say('was_said') }} · {{ $clock($row['start_ms']) }}: “{{ $row['words'] }}”</p>@endif
    @if ($missing !== null)<p><b>{{ $missing[$language] }}</b></p>@endif
    <fieldset>
        <legend>{{ $say('what_is_it') }}</legend>
        <div class="acts">
            @foreach (\App\Services\Madad\Checking\Press::GROUPS as $one)
                <label class="pick"><input type="radio" name="group" value="{{ $one }}" @checked($picked === $one)><span>{{ $say('is_'.$one) }}</span></label>
            @endforeach
        </div>
        @if ($error('group'))<p class="wrong" role="alert">{{ $say($no->word) }}</p>@endif
    </fieldset>
    @foreach ($check->languages() as $one)
        <label><span>{{ $say('words') }}@if (count($check->languages()) > 1) · {{ ['en' => 'English', 'ar' => 'العربية', 'ur' => 'اردو'][$one] }}@endif</span>
            <input class="field" name="words[{{ $one }}]" lang="{{ $one }}" dir="{{ $one === 'en' ? 'ltr' : 'rtl' }}" maxlength="300" autocomplete="off" value="{{ $text($typed['words'][$one] ?? null, '') }}" @if ($error('words')) aria-invalid="true" @endif></label>
    @endforeach
    @if ($error('words'))<p class="wrong" role="alert">{{ $say($no->word) }}</p>@endif
    <p class="hint">{{ $say('words_text') }}@if (count($check->languages()) > 1) {{ $say('words_two') }}@endif</p>
    <div class="row">
        <label class="short"><span>{{ $say('amount') }}</span><input class="field" name="money" inputmode="decimal" dir="ltr" autocomplete="off" value="{{ $text($typed['money'] ?? null, '') }}" @if ($error('money')) aria-invalid="true" @endif></label>
        <label class="short"><span>{{ $say('unit') }}</span><select class="field" name="unit">@foreach ($units as $unit => $name)<option value="{{ $unit }}" @selected($text($typed['unit'] ?? null, 'SAR') === $unit)>{{ $name }}</option>@endforeach</select></label>
        <label class="short"><span>{{ $say('date') }}</span><input class="field" type="date" name="date" value="{{ $text($typed['date'] ?? null, '') }}" @if ($error('date')) aria-invalid="true" @endif></label>
    </div>
    @foreach (['money', 'date'] as $field)
        @if ($error($field))<p class="wrong" role="alert">{{ $say($no->word) }}</p>@endif
    @endforeach
    @include('madad.check.who', ['picked' => $text($typed['who'] ?? null, '')])
    <div class="acts">
        <button class="btn main">{{ $say('save') }}</button>
        <button class="btn" name="do" value="close" formnovalidate>{{ $say('cancel') }}</button>
    </div>
</form>
