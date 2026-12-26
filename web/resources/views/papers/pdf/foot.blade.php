{{-- At the foot of every sheet: who wrote it, and which sheet of how many it is. --}}
@php($isTurned = App\Services\Madad\Papers\PaperText::isRightToLeft($first))
@php($sheet = str_replace([':pages', ':page'], [$sheets, '{PAGENO}'], $paper->pages))
<table class="foot">
    <tr>
        @if ($isTurned)
            <td class="{{ $first }}" lang="{{ $first }}" dir="rtl" width="110" style="text-align: left">{{ $sheet }}</td>
            <td class="{{ $first }}" lang="{{ $first }}" dir="rtl">{!! $text($paper->foot, $first) !!}</td>
        @else
            <td>{!! $text($paper->foot, $first) !!}</td>
            <td width="110" style="text-align: right">{{ $sheet }}</td>
        @endif
    </tr>
</table>
