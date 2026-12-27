{{-- Nobody signs this here. The confirmed page stays, and nothing was made. --}}
<main class="main stopped">
    <h1>{{ $say('title') }}</h1>
    <p class="law part">@include('madad.sign.icon', ['icon' => 'warn'])<span>{{ $say($stop, ['person' => $other]) }}</span></p>
    @include('madad.sign.ways-back')
    <p class="part"><a class="btn" href="{{ $back }}">{{ $say('back') }}</a></p>
</main>
