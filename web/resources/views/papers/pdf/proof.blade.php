{{-- The last lines: both signatures of an agreement, who sent it, who said yes and when, and how to check the file. In the first
    language, its name in each. A signature is drawn again from its points, or written from its letters. --}}
@php($isTurned = App\Services\Madad\Papers\PaperText::isRightToLeft($first))
@php($side = $isTurned ? 'dir="rtl" ' : '')
@if ($paper->hands !== [])
    <table class="hands">
        @foreach (['pic', 'name', 'when'] as $row)
            <tr class="{{ $row }}">
                @foreach ($isTurned ? array_reverse($paper->hands) : $paper->hands as $n => $one)
                    @if ($n > 0)<td width="4%"></td>@endif
                    <td width="48%" @class([$first, 'on' => $row === 'name']) lang="{{ $first }}" @if ($isTurned) dir="rtl" @endif>@if ($row === 'name')<b>{!! $text($one['name'], $first) !!}</b>@elseif ($row === 'when'){!! $text($one['at'], $first) !!}@elseif ($one['hand']->isDrawn())<img src="data:image/svg+xml;base64,{{ base64_encode($one['hand']->svg('#2B4C8C', 46, 220)) }}">@else<span class="typed">{!! $text($one['hand']->letters, $first) !!}</span>@endif</td>
                @endforeach
            </tr>
        @endforeach
    </table>
@endif
<div class="proof">
    <table>
        <tr>
            @foreach ($columns as $lang)
                <td class="h {{ $lang }}" lang="{{ $lang }}" @if ($lang !== 'en') dir="rtl" @endif>{!! $text($paper->proofTitle[$lang], $lang) !!}</td>
            @endforeach
        </tr>
    </table>
    <table>
        @foreach ($paper->proofInPdf as [$name, $says])
            <tr>
                @if ($isTurned)
                    <td {!! $side !!}class="{{ $first }}" lang="{{ $first }}">{!! $text($says, $first) !!}</td>
                    <td {!! $side !!}class="n {{ $first }}" lang="{{ $first }}">{!! $text($name, $first) !!}</td>
                @else
                    <td class="n">{!! $text($name, $first) !!}</td>
                    <td>{!! $text($says, $first) !!}</td>
                @endif
            </tr>
        @endforeach
    </table>
</div>
