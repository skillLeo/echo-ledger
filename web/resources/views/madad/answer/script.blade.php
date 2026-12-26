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
        // As the page writes a day, so the server knows the sentence again: "Thursday 14 January 2027".
        function day(typed, language) {
            var at = new Date(typed + 'T00:00:00Z'), words = fair.days[language];
            return isNaN(at) ? typed : words.weekdays[(at.getUTCDay() + 6) % 7] + ' ' + at.getUTCDate() + ' ' + words.months[at.getUTCMonth()] + ' ' + at.getUTCFullYear();
        }
        function sentence(says, how, id, language) {
            var at = how === 'offer' ? says.lastIndexOf(':new') : -1;
            return at < 0 ? says : says.slice(0, at) + offered(id, language) + says.slice(at + 4);
        }
        // The digits of any keyboard as 0 to 9, as the server reads them.
        function latin(typed) {
            return typed.replace(/[\u200b-\u200f\u061c\u202a-\u202e\u2066-\u2069]/g, '').replace(/[\u0660-\u0669]/g, function (one) { return one.charCodeAt(0) - 0x660; })
                .replace(/[\u06f0-\u06f9]/g, function (one) { return one.charCodeAt(0) - 0x6f0; }).trim();
        }
        function number(typed) { return Number(latin(typed).replace(/[\s,\u066c%\u066a]/g, '').replace('\u066b', '.')); }
        // Only what is another one than on the page: beside "2,000 SAR" the old "50%" would be wrong.
        function isNew(field) {
            var part = field.getAttribute('data-part'), now = field.getAttribute('data-now');
            if (field.value.trim() === '') { return false; }
            return part === 'money' || part === 'percent' ? now === '' || number(field.value) !== number(now) : field.value !== now;
        }
        function offered(id, language) {
            var parts = [];
            form.querySelectorAll('input[name^="o[' + id + ']"]').forEach(function (field) {
                if (!isNew(field)) { return; }
                var typed = latin(field.value), part = field.getAttribute('data-part');
                parts.push(part === 'money' ? typed + ' ' + field.getAttribute('data-unit') : part === 'percent' ? number(typed) + '%' : part === 'date' ? day(typed, language) : typed);
            });
            return '\u2068' + parts.join(', ') + '\u2069';
        }
        function text(all, language) {
            var says = '';
            ['keep', 'offer', 'accept'].forEach(function (how) {
                Object.keys(all).forEach(function (id) {
                    if (chosen(id) !== how) { return; }
                    var next = (says + ' ' + sentence(all[id][how], how, id, language)).trim();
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
        // A press that was refused brings the text back. While nobody changed a word of it, it goes on following the choice; a box they
        // emptied stays empty.
        if (ready && fair.back) { own = note.value !== text(fair.to, fair.language); }
        fill();
    })();
</script>
