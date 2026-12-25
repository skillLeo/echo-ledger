{{-- One line at the top of the Library while a call of this person runs (MC-13, App\Services\Madad\FollowedCall). It names nobody. --}}
<div class="el-live el-live-foot" data-follow-call>
    <span>{{ __('A call is running now.') }}</span>
    <x-filament::button tag="a" :href="$address" target="_blank" size="sm">{{ __('Follow the call here') }}</x-filament::button>
</div>
