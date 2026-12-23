{{--
    More › Versions (RTX-01), as the apps' VersionsDialog: the transcript, then its earlier versions (kept 30 days after
    an Improve replaced them), each with its language, the day it was made and Current or how long it is kept; "Use
    this version" makes one the transcript again. When a switch fails, why, over the list.
--}}
@php($versions = $this->transcriptVersions())
<div class="v2-versions" data-versions>
    @if ($this->versionProblem !== null)
        <p class="v2-help v2-versions-problem" role="alert" dir="auto" data-version-problem>{{ __('Couldn\'t switch to this version.') }} {{ __($this->versionProblemWords()) }}</p>
    @endif
    @if (collect($versions)->contains(fn (array $v): bool => ! $v['current']))
        <ul class="v2-versions-list">
            @foreach ($versions as $version)
                <li class="v2-versions-row" wire:key="version-{{ $version['transcript_id'] }}">
                    <span class="v2-versions-text">
                        <span class="v2-versions-language">{{ $version['language'] !== null ? __(\App\Stt\LanguageChoice::label($version['language'])) : __('Auto') }}</span>
                        @if ($version['about'] !== '')
                            <span class="v2-help">{{ $version['about'] }}</span>
                        @endif
                    </span>
                    @unless ($version['current'])
                        <button type="button" class="v2-btn v2-btn-secondary" wire:click="useTranscriptVersion(@js($version['transcript_id']))"
                            wire:loading.attr="disabled" wire:target="useTranscriptVersion" data-use-version="{{ $version['transcript_id'] }}">
                            <span wire:loading.remove wire:target="useTranscriptVersion">{{ __('Use this version') }}</span>
                            <span wire:loading wire:target="useTranscriptVersion">{{ __('Switching…') }}</span>
                        </button>
                    @endunless
                </li>
            @endforeach
        </ul>
    @else
        <p class="v2-help">{{ __('There are no earlier versions.') }}</p>
    @endif
</div>
