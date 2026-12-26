{{-- Every press on the page in its order. --}}
<ul class="happened">
    @foreach ($answer->happened($language) as $press)
        <li @class(['good' => $press['good']])><i aria-hidden="true"></i><span>{{ $say($press['what'], $press['with']) }}<small>{{ $when($press['at']) }}</small></span></li>
    @endforeach
</ul>
