{{--
    Files with a price, over a project's files (MM-03d, App\Livewire\Madad\OldPapers): the long and older ones that nobody
    read, each with its pages, its price and one button that names the price. While they are counted or read, how far it is.
    Nothing stands here when nothing waits for a yes, is followed or could not be read.
--}}
@php
    $sum = fn (float $usd): string => '$'.number_format($usd, 2);
    $pages = fn (int $count): string => $count === 1 ? __(':n page', ['n' => 1]) : __(':n pages', ['n' => number_format($count)]);
    $files = fn (int $count): string => trans_choice(':count file|:count files', $count, ['count' => number_format($count)]);
    $canAll = $off === null && count($papers) > 1 && $price['usd'] <= $credits_left_usd;
    $isShort = $off === null && array_any($papers, fn (array $paper): bool => $paper['usd'] > $credits_left_usd);
    $isOpen = $papers !== [] || $counting > 0 || $waiting > 0 || $failed !== [] || $notice !== null || $followed;
@endphp
<div @if ($look_again) wire:poll.visible.5s @endif>
@if ($isOpen)
    @include('livewire.madad.old-style')
    <div class="el-old" data-old-papers>
        <section aria-label="{{ __('Files with a price') }}">
            @if ($papers !== [])
                <div class="el-old-line">
                    <div>
                        <h3 class="el-old-title">{{ __('Read these files too?') }}</h3>
                        <p class="el-old-muted">{{ __('They are long, older or from somebody else, so you see the price first. Madad finds the prices, dates and promises in them.') }}</p>
                    </div>
                    @if ($canAll)
                        <x-filament::button wire:click="read({{ \Illuminate\Support\Js::from(array_column($papers, 'paper_id')) }}, {{ $price['usd'] }})" wire:loading.attr="disabled" data-old-yes>
                            {{ __('Read :files for :price', ['files' => $files(count($papers)), 'price' => $sum($price['usd'])]) }}
                        </x-filament::button>
                    @endif
                </div>
                <ul class="el-old-list" role="list">
                    @foreach ($papers as $paper)
                        <li class="el-old-line" wire:key="old-paper-{{ $paper['paper_id'] }}" data-old-paper>
                            <div>
                                <p class="el-old-name" dir="auto">{{ $paper['name'] }}</p>
                                <p class="el-old-muted el-old-sum">{{ $pages($paper['pages']) }} · <bdi>{{ $sum($paper['usd']) }}</bdi>@if ($paper['again']) · {{ __('Could not be read last time') }}@endif</p>
                            </div>
                            @if ($off === null && $paper['usd'] <= $credits_left_usd)
                                <x-filament::button color="gray" wire:click="read({{ \Illuminate\Support\Js::from([$paper['paper_id']]) }}, {{ $paper['usd'] }})" wire:loading.attr="disabled"
                                    aria-label="{{ __('Read :name for :price', ['name' => $paper['name'], 'price' => $sum($paper['usd'])]) }}">
                                    {{ __('Read for :price', ['price' => $sum($paper['usd'])]) }}
                                </x-filament::button>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @if ($off !== null)
                    <p class="el-old-told"><x-filament::icon icon="heroicon-o-information-circle" aria-hidden="true" /><span>{{ $off['message'] }}</span></p>
                @elseif ($isShort)
                    <p class="el-old-told"><x-filament::icon icon="heroicon-o-information-circle" aria-hidden="true" /><span>{{ __('You have :left of AI credits left this month. That is not enough for every file here.', ['left' => $sum($credits_left_usd)]) }}</span></p>
                @else
                    <p class="el-old-muted">{{ __('It is paid from your AI credits: :left left this month.', ['left' => $sum($credits_left_usd)]) }}</p>
                @endif
                @if ($more > 0)
                    <p class="el-old-muted">{{ trans_choice(':count more file follows when these are read.|:count more files follow when these are read.', $more, ['count' => number_format($more)]) }}</p>
                @endif
            @elseif ($waiting === 0 && $counting === 0 && $followed)
                <h3 class="el-old-title">{{ __('Files') }}</h3>
                <p class="el-old-muted" role="status">{{ trans_choice(':count file is read.|:count files are read.', $done, ['count' => number_format($done)]) }}</p>
            @endif
            @if ($counting > 0)
                <p class="el-old-muted" role="status">{{ trans_choice('Counting the pages of :count file. This costs nothing.|Counting the pages of :count files. This costs nothing.', $counting, ['count' => number_format($counting)]) }}</p>
            @endif
            @if ($waiting > 0)
                <p class="el-old-muted" role="status" data-old-waiting>{{ $waits_for === null
                    ? trans_choice('Reading :count file. You can leave this page.|Reading :count files. You can leave this page.', $waiting, ['count' => number_format($waiting)])
                    : ($waits_for === 'credits'
                        ? trans_choice(':count file waits until there are AI credits again.|:count files wait until there are AI credits again.', $waiting, ['count' => number_format($waiting)])
                        : trans_choice(':count file cannot be read right now. It waits and is tried again.|:count files cannot be read right now. They wait and are tried again.', $waiting, ['count' => number_format($waiting)])) }}</p>
            @endif
            @foreach ($failed as $one)
                <p class="el-old-muted" data-old-failed="{{ $one['why'] }}"><bdi>{{ $one['name'] }}</bdi> · {{ match ($one['why']) {
                    'password' => __('Could not be read: it has a password'),
                    'too_large' => __('Could not be read: it is too long'),
                    default => __('Could not be read'),
                } }}</p>
            @endforeach
            @if ($notice !== null)
                <p class="el-old-told" role="alert"><x-filament::icon icon="heroicon-o-exclamation-triangle" aria-hidden="true" /><span>{{ $notice }}</span></p>
            @endif
        </section>
    </div>
@endif
</div>
