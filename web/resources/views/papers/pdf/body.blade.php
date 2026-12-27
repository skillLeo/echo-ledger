{{-- The page in all its languages, side by side: its title, its call, and its groups of lines. One line is never cut in two. --}}
@php
    $isRight = App\Services\Madad\Papers\PaperText::isRightToLeft(...);
    $width = round(100 / count($columns), 2).'%';
    // The side a language is read from, and the line between two of them.
    $cell = fn (string $lang, int $n): string => 'class="'.$lang.' '.($isRight($lang) ? 'r' : 'l').($n > 0 ? ' next' : '').($n < count($columns) - 1 ? ' more' : '').'" lang="'.$lang.'" width="'.$width.'"'.($isRight($lang) ? ' dir="rtl"' : '');
@endphp
<div @class(['three' => count($columns) > 2])>
<table class="title" autosize="1">
    @foreach (['t' => $paper->title, 'between' => $paper->between, 'call' => $paper->call] as $row => $says)
        @if (array_filter($says) !== [])
            <tr class="{{ $row }}">
                @foreach ($columns as $n => $lang)
                    <td {!! $cell($lang, $n) !!}>{!! $text($says[$lang], $lang) !!}</td>
                @endforeach
            </tr>
        @endif
    @endforeach
</table>
@foreach ($paper->groups as $group)
    <table autosize="1">
        {{-- The name of a group stays with its first line. --}}
        <thead><tr class="group">
            @foreach ($columns as $n => $lang)
                <td {!! $cell($lang, $n) !!}>{!! $text($group['title'][$lang], $lang) !!}</td>
            @endforeach
        </tr></thead>
        <tbody>
        @foreach ($group['lines'] as $line)
            <tr class="line" style="page-break-inside: avoid">
                @foreach ($columns as $n => $lang)
                    @php($row = $line[$lang])
                    <td {!! $cell($lang, $n) !!}>@if ($group['group'] === 'price_dates')@if ($row['who'].$row['about'] !== '')<div class="about">{!! $text(implode(' · ', array_filter([$row['who'], $row['about']])), $lang) !!}</div>@endif<div class="big">{!! $text($row['says'], $lang) !!}</div>@else<div>@if ($row['who'] !== '')<b>{!! $text($row['who'], $lang) !!}</b> · @endif{!! $text($row['says'], $lang) !!}</div>@endif
@foreach ($row['small'] as $small)<div class="small">{!! $text($small, $lang) !!}</div>@endforeach</td>
                @endforeach
            </tr>
        @endforeach
        </tbody>
    </table>
@endforeach
</div>
