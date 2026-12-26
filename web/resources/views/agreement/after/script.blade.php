{{-- "Opened": three seconds on a screen and one touch, scroll or key. A robot that only loads the page is nobody. And an iPhone lays
     its keyboard over the page, so the button under a field goes up by as much. --}}
<script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
    (function () {
        var form = document.getElementById('page'), seen = 0, touched = false, told = false, view = window.visualViewport;
        function tell() {
            if (told || !touched || seen < 3) { return; }
            told = true;
            var send = new XMLHttpRequest();
            send.open('POST', form.action);
            send.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            send.send('answer=opened&code=' + encodeURIComponent(form.elements.code.value));
        }
        ['pointerdown', 'touchstart', 'scroll', 'keydown'].forEach(function (what) {
            addEventListener(what, function (event) { touched = touched || event.isTrusted; tell(); }, { passive: true });
        });
        setInterval(function () { seen += document.visibilityState === 'visible' ? 1 : 0; tell(); }, 1000);
        function lift() {
            var hidden = view.scale > 1.01 ? 0 : Math.max(0, Math.round(innerHeight - view.height - view.offsetTop));
            document.documentElement.style.setProperty('--keys', hidden + 'px');
        }
        if (view) { view.addEventListener('resize', lift); view.addEventListener('scroll', lift); }
    })();
</script>
