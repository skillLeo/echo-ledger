{{-- A stats widget while it loads: its cards as quiet blocks of their final size and grid, so nothing moves when the
     numbers come. $cards: per card, whether it has a line under its number. The box around it says "Loading" to
     screen readers; this part is hidden from them. --}}
<div class="el-wsk">
    @if ($heading)
        <span class="el-wsk-heading"><span class="el-skeleton"></span></span>
    @endif
    <div class="el-wsk-grid">
        @foreach ($cards as $described)
            <div class="fi-wi-stats-overview-stat el-wsk-card">
                <div class="fi-wi-stats-overview-stat-content">
                    <span class="el-wsk-line el-wsk-label"><span class="el-skeleton"></span></span>
                    <span class="el-wsk-line el-wsk-value"><span class="el-skeleton"></span></span>
                    @if ($described)
                        <span class="el-wsk-line el-wsk-desc"><span class="el-skeleton"></span></span>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
</div>
