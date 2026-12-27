{{-- Every press on the agreement in its order. --}}
<h2 class="gap">{{ App\Services\Madad\Answering\AnswerWords::say($language, 'happened') }}</h2>
<ul class="happened">
    @foreach ($happened as $one)
        <li @class(['good' => $one['good']])><i aria-hidden="true"></i><span>{{ $one['says'] }}<small>{{ $when($one['at']) }}</small></span></li>
    @endforeach
</ul>
