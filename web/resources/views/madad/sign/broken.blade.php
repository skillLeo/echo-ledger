{{-- A signature was changed or is gone, so nothing here says that it is signed. The confirmed page is still there for a new one. --}}
<main class="main stopped">
    <h1>{{ $say('broken') }}</h1>
    <p class="law part">@include('madad.sign.icon', ['icon' => 'warn'])<span>{{ $say('broken_text') }}</span></p>
    <p class="part acts"><a class="btn main" href="{{ $source }}">{{ $say('make') }}</a><a class="btn" href="{{ $back }}">{{ $say('back') }}</a></p>
</main>
