{{-- At the top of every sheet: what kind of page it is, in each language. The mark stands where the first language begins. --}}
@php($isTurned = App\Services\Madad\Papers\PaperText::isRightToLeft($columns[0]))
<table class="head">
    <tr>
        @if (! $isTurned)
            <td width="42" class="kind">@include('papers.pdf.mark')</td>
        @endif
        @foreach ($columns as $lang)
            <td class="kind {{ $lang }}" lang="{{ $lang }}" @if ($lang !== 'en') dir="rtl" @endif>{!! $text($paper->kind[$lang], $lang) !!}</td>
        @endforeach
        @if ($isTurned)
            <td width="42" class="kind" style="text-align: right">@include('papers.pdf.mark')</td>
        @endif
    </tr>
</table>
