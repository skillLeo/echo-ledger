{{-- "Keep or discard?": the phone's Needs action card for calls waiting for a decision, in the console's language. --}}
<div class="el-waiting" data-waiting-decisions>
    @svg('heroicon-o-clock', 'el-waiting-icon', ['aria-hidden' => 'true'])
    <p class="el-waiting-title">{{ __('Keep or discard?') }}</p>
    <a href="{{ $reviewUrl }}" class="el-text-btn el-waiting-action">{{ __('Review') }}</a>
    <p class="el-waiting-line">{{ $line }}</p>
    <p class="el-waiting-hint">{{ __('The phone or computer that recorded them decides Keep or Discard.') }}</p>
</div>
