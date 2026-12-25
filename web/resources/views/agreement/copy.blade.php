{{-- The client's page as a file to keep: what was shown in all its languages, and the last answer. All words escaped. --}}
<!doctype html>
<html lang="{{ array_key_first($parts) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $parts[array_key_first($parts)]['t']['title'] }}</title>
    <style>
        body { max-width: 640px; margin: 0 auto; padding: 24px 16px; color: #19191B; background: #FFFFFF; font: 15px/1.7 system-ui, -apple-system, "Segoe UI", Roboto, "Noto Nastaliq Urdu", "Noto Sans Arabic", sans-serif; }
        section + section { margin-top: 32px; padding-top: 24px; border-top: 1px solid #DDDAD3; }
        h1 { margin: 0; font-size: 20px; }
        dl { margin: 16px 0; }
        dt { color: #5B5B62; font-size: 13px; }
        dd { margin: 0 0 12px; font-weight: 600; overflow-wrap: anywhere; }
        .small { color: #5B5B62; font-size: 12px; overflow-wrap: anywhere; }
    </style>
</head>
<body>
@foreach ($parts as $language => ['shown' => $shown, 't' => $t, 'dir' => $dir, 'answered' => $answered])
    <section lang="{{ $language }}" dir="{{ $dir }}">
        <h1>{{ str_replace(':name', "\u{2068}".$shown['from']."\u{2069}", $t['from']) }}</h1>
        <p>{{ str_replace(':when', $shown['when'], $t['when']) }}</p>
        <dl>
            @foreach ($shown['points'] as [$topic, $value])
                <dt>{{ $line($topic) }}</dt><dd>{{ $line($value) }}</dd>
            @endforeach
        </dl>
        @if ($answered !== null)
            <p>{{ $answered }}</p>
        @endif
        <p>{{ $t['record'] }}</p>
    </section>
@endforeach
<p class="small" dir="ltr">{{ $page->version }} · {{ $page->fingerprint }}</p>
</body>
</html>
