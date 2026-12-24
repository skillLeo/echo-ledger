@extends('share.layout')

@section('title', $link->title)

@section('footer', __('Sent with :app', ['app' => \App\Support\Brand::name()]))

{{-- A request link's page as a message (flag request_messages): a formatted message, voice notes, screenshots and files,
     the sender's name and email, then Review and send. The scripts are resources/js/request/*.js; without them the page
     says sending needs JavaScript. Words the scripts show come from here, so they follow the visitor's language. --}}
@php
    $words = [
        'message' => [
            'placeholder' => __('Add instructions or details (optional)'),
            'draftSaved' => __('Draft saved in this browser'),
            'draftRestored' => __('Your draft is back'),
            'nearLimit' => __(':left characters left.'),
            'nearLimitOne' => __('1 character left.'),
            'atLimit' => __('The message is at its limit of :limit characters.'),
        ],
    ];
@endphp

@section('content')
    <div class="card rq" id="request" data-config='@json($config)' data-words='@json($words)'>
        <h1 dir="auto">{{ $link->title }}</h1>
        <div data-step="compose">
            <p class="facts">
                {{ trans_choice('Up to :count file, :size each.|Up to :count files, :size each.', $link->max_files, ['count' => $link->max_files, 'size' => $link->max_mb.' MB']) }}
                @if ($link->expires_at) {{ __('Open until :date.', ['date' => $link->expires_at->copy()->setTimezone(app(\App\Services\SettingsRepository::class)->displayTimezone())->format('j M Y, H:i T')]) }} @endif
            </p>

            <section class="rq-part rq-part-first" aria-labelledby="rq-message-title">
                <h2 class="rq-part-title" id="rq-message-title">{{ __('Your message') }} <span class="rq-optional">{{ __('optional') }}</span></h2>
                <div class="rq-editor">
                    <div class="rq-toolbar" role="toolbar" aria-label="{{ __('Formatting') }}">
                        <details class="rq-pick">
                            <summary class="rq-tool" aria-label="{{ __('Text style') }}" title="{{ __('Text style') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7V4h16v3M9 20h6M12 4v16"/></svg><svg class="rq-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                            <div class="rq-menu">
                                <button type="button" data-format="paragraph:none">{{ __('Normal text') }}</button>
                                <button type="button" data-format="heading:2" class="rq-m-h2">{{ __('Heading') }}</button>
                                <button type="button" data-format="heading:3" class="rq-m-h3">{{ __('Subheading') }}</button>
                            </div>
                        </details>
                        <details class="rq-pick">
                            <summary class="rq-tool" aria-label="{{ __('Text size') }}" title="{{ __('Text size') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m2 18 5-12 5 12M3.8 14h6.4M14 18l3.5-8 3.5 8M15.2 15.5h4.6"/></svg><svg class="rq-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                            <div class="rq-menu">
                                <button type="button" data-format="textSize:small" class="rq-m-small">{{ __('Small') }}</button>
                                <button type="button" data-format="textSize:normal">{{ __('Normal') }}</button>
                                <button type="button" data-format="textSize:large" class="rq-m-large">{{ __('Large') }}</button>
                            </div>
                        </details>
                        <span class="rq-sep" aria-hidden="true"></span>
                        <button type="button" class="rq-tool" data-format="bold" aria-label="{{ __('Bold') }}" title="{{ __('Bold') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 12h8a4 4 0 0 1 0 8H7V4h7a4 4 0 0 1 0 8"/></svg></button>
                        <button type="button" class="rq-tool" data-format="italic" aria-label="{{ __('Italic') }}" title="{{ __('Italic') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 4h-9M14 20H5M15 4 9 20"/></svg></button>
                        <button type="button" class="rq-tool" data-format="underline" aria-label="{{ __('Underline') }}" title="{{ __('Underline') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 4v6a6 6 0 0 0 12 0V4M4 20h16"/></svg></button>
                        <button type="button" class="rq-tool" data-format="strike" aria-label="{{ __('Strikethrough') }}" title="{{ __('Strikethrough') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 4H9a3 3 0 0 0-2.83 4M14 12a4 4 0 0 1 0 8H6M4 12h16"/></svg></button>
                        <details class="rq-pick">
                            <summary class="rq-tool" aria-label="{{ __('Text colour') }}" title="{{ __('Text colour') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 16 6-12 6 12M8 12h8"/><path class="rq-bar" d="M4 20h16"/></svg><svg class="rq-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                            <div class="rq-menu rq-swatches">
                                <button type="button" data-format="textColor:none" aria-label="{{ __('Default colour') }}" title="{{ __('Default colour') }}"><span class="rq-swatch"></span></button>
                                @foreach (['gray' => __('Gray'), 'red' => __('Red'), 'amber' => __('Amber'), 'green' => __('Green'), 'blue' => __('Blue'), 'purple' => __('Purple')] as $colour => $name)
                                    <button type="button" data-format="textColor:{{ $colour }}" aria-label="{{ $name }}" title="{{ $name }}"><span class="rq-swatch" data-color="{{ $colour }}"></span></button>
                                @endforeach
                            </div>
                        </details>
                        <span class="rq-sep" aria-hidden="true"></span>
                        <button type="button" class="rq-tool" data-format="bulletList" aria-label="{{ __('Bulleted list') }}" title="{{ __('Bulleted list') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h.01M3 12h.01M3 18h.01M8 6h13M8 12h13M8 18h13"/></svg></button>
                        <button type="button" class="rq-tool" data-format="orderedList" aria-label="{{ __('Numbered list') }}" title="{{ __('Numbered list') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 6h11M10 12h11M10 18h11M4 6h1v4M4 10h2M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/></svg></button>
                        <button type="button" class="rq-tool" data-format="blockquote" aria-label="{{ __('Quote') }}" title="{{ __('Quote') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7h4v5c0 3-2 5-4 5M14 7h4v5c0 3-2 5-4 5"/></svg></button>
                        <button type="button" class="rq-tool" data-format="link" aria-label="{{ __('Link') }}" title="{{ __('Link') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg></button>
                        <span class="rq-sep" aria-hidden="true"></span>
                        <button type="button" class="rq-tool" data-history="undo" aria-label="{{ __('Undo') }}" title="{{ __('Undo') }}"><svg class="rq-flip" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 14 4 9l5-5M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/></svg></button>
                        <button type="button" class="rq-tool" data-history="redo" aria-label="{{ __('Redo') }}" title="{{ __('Redo') }}"><svg class="rq-flip" viewBox="0 0 24 24" aria-hidden="true"><path d="m15 14 5-5-5-5M20 9H9.5a5.5 5.5 0 0 0 0 11H13"/></svg></button>
                    </div>
                    <form class="rq-linkbar" hidden>
                        <input type="text" inputmode="url" autocomplete="off" spellcheck="false" dir="ltr" aria-label="{{ __('Link address') }}" placeholder="{{ __('Paste or type a link') }}">
                        <button type="submit" class="rq-small">{{ __('Save link') }}</button>
                        <button type="button" class="rq-small rq-quiet" data-link="remove">{{ __('Remove link') }}</button>
                    </form>
                    <div class="rq-text"></div>
                    <div class="rq-editor-foot">
                        <span class="rq-draft"></span>
                        <span class="rq-count" id="rq-count" data-state="ok" dir="ltr">0 / {{ number_format((int) ($config['messageMaxChars'] ?? 20000)) }}</span>
                    </div>
                </div>
            </section>

            <p class="rq-said rq-message-said" aria-live="polite"></p>

        </div>

        <noscript><p class="error">{{ __('Sending a message needs JavaScript.') }}</p></noscript>
    </div>
    @vite(['resources/css/request.css', 'resources/js/request/page.js'])
@endsection
