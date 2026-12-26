{{-- The last lines: who sent it, who said yes and when, and how to check the file. In the first language, its name in each. --}}
@php($isTurned = App\Services\Madad\Papers\PaperText::isRightToLeft($first))
@php($side = $isTurned ? 'dir="rtl" ' : '')
<div class="proof">
    <table>
        <tr>
            @foreach ($columns as $lang)
                <td class="h {{ $lang }}" lang="{{ $lang }}" @if ($lang !== 'en') dir="rtl" @endif>{!! $text($paper->proofTitle[$lang], $lang) !!}</td>
            @endforeach
        </tr>
    </table>
    <table>
        @foreach ($paper->proof as [$name, $says])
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
