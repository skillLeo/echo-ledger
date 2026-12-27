{{-- A line of the page, to change it. What is typed is kept while it is typed, and is on the page only after "Save". --}}
@php
    $text = static fn (mixed $is, string $else): string => is_string($is) ? $is : $else;
    $value = $line['value'];
    $isPart = isset($value['percent']);
    // While it is asked which money was meant, the list does not answer it by itself.
    $noUnit = in_array('ask which money was meant', $line['open'], true);
@endphp
<form method="post" action="{{ $here('.change') }}" class="edit" id="edit" data-keep="{{ $line['id'] }}" lang="{{ $language }}" dir="{{ $dir }}">
    @csrf
    <input type="hidden" name="do" value="edit"><input type="hidden" name="id" value="{{ $line['id'] }}">
    <h4>{{ $say('edit') }}</h4>
    @if ($line['quote'] !== '')<p class="heard-as" dir="auto">{{ $say('was_said') }}: “{{ $line['quote'] }}”</p>@endif
    @foreach (['label', 'text'] as $field)
        @foreach ($line[$field] === [] ? [] : array_unique([...array_keys($line[$field]), ...$check->languages()]) as $one)
            <label><span>{{ $say('words') }}@if (count($check->languages()) > 1) · {{ ['en' => 'English', 'ar' => 'العربية', 'ur' => 'اردو'][$one] }}@endif</span>
                <input class="field" name="{{ $field }}[{{ $one }}]" lang="{{ $one }}" dir="{{ $one === 'en' ? 'ltr' : 'rtl' }}" maxlength="300" autocomplete="off" value="{{ $text($typed[$field][$one] ?? null, $line[$field][$one] ?? '') }}" @if ($error($field)) aria-invalid="true" @endif></label>
        @endforeach
        @if ($error($field))<p class="wrong" role="alert">{{ $say($no->word) }}</p>@endif
    @endforeach
    @if (count($check->languages()) > 1)<p class="hint">{{ $say('words_two') }}</p>@endif
    <div class="row">
        @if ($isPart)
            <label class="short"><span>{{ $say('percent') }}</span><input class="field" name="percent" inputmode="numeric" dir="ltr" autocomplete="off" value="{{ $text($typed['percent'] ?? null, (string) $value['percent']) }}" @if ($error('percent')) aria-invalid="true" @endif></label>
        @elseif (isset($value['money']) || $line['group'] === 'price_dates')
            <label class="short"><span>{{ $say('amount') }}</span><input class="field" name="money" inputmode="decimal" dir="ltr" autocomplete="off" value="{{ $text($typed['money'] ?? null, isset($value['money'], $value['unit']) ? $amount($value['money'], $value['unit']) : '') }}" @if ($error('money')) aria-invalid="true" @endif></label>
            <label class="short"><span>{{ $say('unit') }}</span><select class="field" name="unit" @if ($error('unit')) aria-invalid="true" @endif>@if ($noUnit)<option value="" @selected($text($typed['unit'] ?? null, '') === '')>—</option>@endif @foreach ($units as $unit => $name)<option value="{{ $unit }}" @selected($text($typed['unit'] ?? null, $noUnit ? '' : $value['unit'] ?? array_column($line['options'], 'unit')[0] ?? 'SAR') === $unit)>{{ $name }}</option>@endforeach</select></label>
        @endif
        <label class="short"><span>{{ $say('date') }}</span><input class="field" type="date" name="date" value="{{ $text($typed['date'] ?? null, $value['date'] ?? '') }}" @if ($error('date')) aria-invalid="true" @endif></label>
        <label class="short"><span>{{ $say('time') }}</span><input class="field" type="time" name="time" value="{{ $text($typed['time'] ?? null, $value['time'] ?? '') }}" @if ($error('time')) aria-invalid="true" @endif></label>
    </div>
    @foreach (['percent', 'money', 'unit', 'date', 'time'] as $field)
        @if ($error($field))<p class="wrong" role="alert">{{ $say($no->word) }}</p>@endif
    @endforeach
    @if ($line['group'] === 'tasks')
        @include('madad.check.who', ['picked' => $text($typed['who'] ?? null, (string) $line['who'])])
    @endif
    @unless ($line['mine'])
        <fieldset>
            <legend>{{ $say('why') }}</legend>
            @foreach (['said' => 'why_said', 'want' => 'why_want'] as $one => $word)
                <label class="pick"><input type="radio" name="why" value="{{ $one }}" @checked(($typed['why'] ?? null) === $one)><span>{{ $say($word) }}@if ($one === 'want')<small>{{ $say('why_text') }}</small>@endif</span></label>
            @endforeach
            @if ($error('why'))<p class="wrong" role="alert">{{ $say($no->word) }}</p>@endif
        </fieldset>
    @endunless
    <div class="acts">
        <button class="btn main">{{ $say('save') }}</button>
        <button class="btn" name="do" value="close" formnovalidate>{{ $say('cancel') }}</button>
        <button class="link" name="do" value="out" formnovalidate>{{ $say('leave_out') }}</button>
    </div>
</form>
