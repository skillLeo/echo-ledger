<x-mail::message>
# {{ __('Your export is ready') }}

{{ __('Your :app data is in one ZIP file (:size): every recording\'s audio, its transcripts in each view that was made, the screens, your projects\' files and notes, and a manifest.json that lists them.', ['app' => \App\Support\Brand::name(), 'size' => $size]) }}

<x-mail::button :url="$url">
{{ __('Download my data') }}
</x-mail::button>

{{ __('The button opens Privacy & data, which asks you to sign in and confirm it\'s you before the download. The export is there until :expires; after that the file is deleted. Keep the ZIP somewhere safe: it holds your recordings unencrypted.', ['expires' => $expires]) }}
</x-mail::message>
