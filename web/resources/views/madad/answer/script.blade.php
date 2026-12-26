{{-- While the owner chooses, the fair answer writes itself, until they change a word of it. Nothing is sent by it. --}}
<script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
    (function () {
        var form = document.getElementById('reply'), data = document.getElementById('fair'), copy = document.getElementById('copy');
        if (copy && navigator.clipboard) {
            copy.hidden = false;
            copy.addEventListener('click', function () {
                navigator.clipboard.writeText(document.getElementById('ready').textContent).then(function () { copy.textContent = copy.getAttribute('data-done'); });
            });
        }
        if (!form || !data) { return; }
        var fair = JSON.parse(data.textContent), note = document.getElementById('note'), means = document.getElementById('means'), write = document.getElementById('write'), own = note.value !== '', ready = Object.keys(fair.to).length > 0;
        function chosen(id) {
            var one = form.querySelector('input[name="a[' + id + ']"]:checked');
            return one ? one.value : '';
        }
        function offered(id, language) {
            var parts = [];
            form.querySelectorAll('input[name^="o[' + id + ']"]').forEach(function (field) {
                if (field.value === '') { return; }
                var part = field.getAttribute('data-part');
                parts.push(part === 'money' ? field.value + ' ' + field.getAttribute('data-unit') : part === 'percent' ? field.value + '%' : part === 'date'
                    ? new Intl.DateTimeFormat(language + '-u-nu-latn-ca-gregory', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(field.value + 'T00:00:00Z')) : field.value);
            });
            return '\u2068' + parts.join(', ') + '\u2069';
        }
        function text(all, language) {
            var says = '';
            ['keep', 'offer', 'accept'].forEach(function (how) {
                Object.keys(all).forEach(function (id) {
                    if (chosen(id) !== how) { return; }
                    var next = (says + ' ' + all[id][how].replace(':new', offered(id, language))).trim();
                    if (next.length <= note.maxLength) { says = next; }
                });
            });
            return says;
        }
        // "I know" was asked for what was chosen then. With another choice the question goes, and its tick with it.
        var asks = form.querySelectorAll('[data-asks]'), sure = form.querySelector('[name="sure"]');
        function choice() {
            return Array.prototype.map.call(form.querySelectorAll('input[name^="a["]:checked, input[name^="o["]'), function (field) { return field.name + '=' + field.value; }).join('&');
        }
        var refused = choice();
        function ask() {
            var isSame = choice() === refused;
            asks.forEach(function (part) { part.hidden = !isSame; });
            if (sure && !isSame) { sure.checked = false; }
        }
        function fill() {
            write.hidden = !own || !ready;
            if (own || !ready) { return; }
            note.value = text(fair.to, fair.language);
            if (means) {
                means.textContent = means.getAttribute('data-says') + ' ' + text(fair.own, document.documentElement.lang);
                means.hidden = note.value === '';
            }
        }
        form.addEventListener('change', function (event) { if (event.target !== note) { ask(); fill(); } });
        form.addEventListener('input', function (event) {
            if (event.target === note) { own = note.value !== ''; if (means) { means.hidden = true; } write.hidden = !ready; } else { ask(); fill(); }
        });
        write.addEventListener('click', function () { own = false; fill(); });
        form.addEventListener('submit', function () { setTimeout(function () { form.querySelectorAll('.bar button').forEach(function (button) { button.disabled = true; }); }, 0); });
        addEventListener('pageshow', function () { form.querySelectorAll('.bar button').forEach(function (button) { button.disabled = false; }); });
        // A press that was refused brings the text back. While nobody changed a word of it, it goes on following the choice.
        if (ready && note.value === text(fair.to, fair.language)) { own = false; }
        fill();
    })();
</script>
