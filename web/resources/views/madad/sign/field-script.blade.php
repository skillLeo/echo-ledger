{{-- Draws in the field, writes the typed letters as a signature, and sends each form once. Nothing leaves the page before the press. --}}
<script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
    (function () {
        var box = document.getElementById('signs');
        if (!box) { return; }
        var form = box.form || box.closest('form'), ink = box.querySelector('.ink'), canvas = ink.querySelector('canvas'), typed = box.querySelector('.typed'), letters = box.querySelector('#letters'), hand = box.querySelector('.hand');
        var kept = box.querySelector('[name="drawn"]'), ways = box.querySelectorAll('[name="way"]'), pen = canvas.getContext('2d'), strokes = [], now = null, points = 0;
        try { strokes = JSON.parse(kept.value || '[]'); } catch (e) { strokes = []; }
        strokes.forEach(function (one) { points += one.length; });
        function draw() {
            pen.clearRect(0, 0, 1000, 320);
            pen.lineWidth = 7; pen.lineCap = pen.lineJoin = 'round'; pen.strokeStyle = '{{ App\Services\Madad\Signing\Handwriting::INK }}';
            strokes.forEach(function (one) {
                pen.beginPath(); pen.moveTo(one[0][0], one[0][1]);
                (one.length > 1 ? one.slice(1) : [[one[0][0] + 1, one[0][1]]]).forEach(function (at) { pen.lineTo(at[0], at[1]); });
                pen.stroke();
            });
        }
        function keep() { kept.value = strokes.length ? JSON.stringify(strokes) : ''; }
        function at(e) {
            var r = canvas.getBoundingClientRect();
            return [Math.max(0, Math.min(1000, Math.round((e.clientX - r.left) * 1000 / r.width))), Math.max(0, Math.min(320, Math.round((e.clientY - r.top) * 320 / r.height)))];
        }
        function show(way) { ink.hidden = way !== 'draw'; typed.hidden = way === 'draw'; }
        canvas.addEventListener('pointerdown', function (e) {
            if (e.button || strokes.length >= 80 || points >= 2900) { return; }
            e.preventDefault(); try { canvas.setPointerCapture(e.pointerId); } catch (x) {}
            now = [at(e)]; points++; strokes.push(now); draw();
        });
        canvas.addEventListener('pointermove', function (e) {
            if (!now || points >= 2900) { return; }
            var p = at(e), last = now[now.length - 1];
            if (Math.abs(p[0] - last[0]) + Math.abs(p[1] - last[1]) < 6) { return; }
            now.push(p); points++; draw();
        });
        ['pointerup', 'pointercancel'].forEach(function (name) { canvas.addEventListener(name, function () { now = null; keep(); }); });
        ink.querySelector('.wipe').addEventListener('click', function () { strokes = []; points = 0; now = null; keep(); draw(); });
        letters.addEventListener('input', function () { hand.textContent = letters.value; });
        ways.forEach(function (one) { one.disabled = false; one.addEventListener('change', function () { show(one.value); }); });
        box.querySelector('.ways2').hidden = false;
        var first = letters.value !== '' && !strokes.length ? 'type' : 'draw';
        ways.forEach(function (one) { one.checked = one.value === first; });
        show(first); draw();
        // One press is one. Only what was on is put off and on again: the button to sign waits for a code.
        var off = [];
        form.addEventListener('submit', function () { keep(); setTimeout(function () { form.querySelectorAll('button[name="do"]:not(:disabled)').forEach(function (b) { b.disabled = true; off.push(b); }); }, 0); });
        addEventListener('pageshow', function () { off.splice(0).forEach(function (b) { b.disabled = false; }); });
    })();
</script>
