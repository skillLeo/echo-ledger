{{-- A chart widget while it loads: its card's header and a plot of the chart's own size, with a quiet bar for each day,
     so nothing moves when the chart comes. $height: the chart's most height (the chart keeps its plot twice as wide as
     tall, up to that); $bars: how many days it draws. The box around it says "Loading" to screen readers; this part is
     hidden from them. --}}
@php
    $heights = [40, 65, 30, 55, 35, 70, 45, 25, 60, 40, 50, 30, 65, 45];
@endphp
<div class="el-csk">
    <div class="el-csk-head"><span class="el-skeleton"></span></div>
    <div class="el-csk-plot" style="--el-csk-most: {{ $height }}">
        @for ($i = 0; $i < $bars; $i++)
            <span class="el-csk-bar el-skeleton" style="height: {{ $heights[$i % count($heights)] }}%"></span>
        @endfor
    </div>
</div>
