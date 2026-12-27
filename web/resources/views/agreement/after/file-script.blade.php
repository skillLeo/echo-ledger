{{-- Sends a file in parts to the page's own address and hands its id to the list. What the server says about it is shown as text. A part that did not arrive is sent again; the same file once more goes on where it stopped. --}}
<script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
    (function () {
        var add = document.getElementById('attach'), pick = document.getElementById('file'), bar = document.getElementById('file-bar'), note = document.getElementById('file-note');
        var edit = document.getElementById('edit'), page = document.getElementById('page'), name = document.getElementById('name'), isBusy = false;
        var words = { again: @json($say('file_again')), big: @json($say('file_big')), many: @json($say('file_many')), comes: @json($say('file_comes')) };
        var most = {{ App\Services\ClientAi\ClientWorkspace::MAX_FILE_BYTES }}, room = {{ $mostFiles - $files->count() }}, to = @json($address.'/files?lang='.$language);
        function keep() { if (name) { edit.elements.name.value = name.value; } }
        // Not behind the bar with Send, which stays at the bottom of a phone.
        function say(text) { note.textContent = text; note.hidden = text === ''; if (text !== '') { note.scrollIntoView({ block: 'center' }); } }
        function hold(event) { if (isBusy) { event.preventDefault(); say(words.comes); } }
        edit.addEventListener('submit', keep);
        [edit, page].forEach(function (form) { form.addEventListener('submit', hold); });
        if (!add || !window.fetch || !window.crypto || !crypto.subtle) { return; }
        document.getElementById('files').hidden = add.hidden = false;

        function hidden(called, value) {
            var field = document.createElement('input');
            field.type = 'hidden';
            field.name = called;
            field.value = value;
            edit.appendChild(field);
        }
        function wait(ms) { return new Promise(function (go) { setTimeout(go, ms); }); }
        function hash(bytes) {
            return crypto.subtle.digest('SHA-256', bytes).then(function (sum) {
                return Array.prototype.map.call(new Uint8Array(sum), function (one) { return ('0' + one.toString(16)).slice(-2); }).join('');
            });
        }
        // A no of the server is said once. Without an answer, or with one that is not its own, it is tried again.
        function send(body, headers, tries) {
            return fetch(to, { method: 'POST', body: body, headers: headers, credentials: 'same-origin' }).then(function (answer) {
                return answer.status === 422 || answer.ok ? answer.json() : Promise.reject(new Error());
            }).then(function (answer) {
                return answer.note ? Promise.reject(answer) : answer;
            }).catch(function (error) {
                return error.say || tries < 1 ? Promise.reject(error) : wait(1500 * (5 - tries)).then(function () { return send(body, headers, tries - 1); });
            });
        }
        function parts(bytes, state) {
            if (!state.missing.length) { return Promise.resolve(state.id); }
            var index = state.missing[0], part = bytes.slice(index * state.part_bytes, (index + 1) * state.part_bytes);
            bar.value = index * state.part_bytes / bytes.byteLength;
            return hash(part).then(function (sum) {
                return send(part, { 'Content-Type': 'application/octet-stream', 'Upload-Code': page.elements.code.value, 'Upload-Id': state.id, 'Upload-Chunk-Index': String(index), 'Upload-Chunk-Sha256': sum }, 4);
            }).then(function (next) { return parts(bytes, next); });
        }
        function one(file) {
            if (file.size > most) { return Promise.reject({ note: 'file_big', say: words.big }); }
            return new Response(file).arrayBuffer().then(function (bytes) {
                return hash(bytes).then(function (sum) {
                    return send(new URLSearchParams({ code: page.elements.code.value, name: file.name, type: file.type, size: String(file.size), sha256: sum }), {}, 4);
                }).then(function (state) { return parts(bytes, state); });
            });
        }
        pick.addEventListener('change', function () {
            var files = Array.prototype.slice.call(pick.files), ids = [];
            if (isBusy || !files.length) { return; }
            if (files.length > room) { pick.value = ''; say(words.many); return; }
            isBusy = true;
            pick.disabled = true;
            add.classList.add('rest-now');
            bar.hidden = false;
            say(words.comes);
            files.reduce(function (before, file) {
                return before.then(function () { bar.value = 0; return one(file); }).then(function (id) { ids.push(id); });
            }, Promise.resolve()).then(function () { return null; }, function (error) { return error && error.say ? error : { note: 'file_again', say: words.again }; }).then(function (missed) {
                isBusy = false;
                pick.disabled = false;
                add.classList.remove('rest-now');
                pick.value = '';
                bar.hidden = true;
                say(missed ? missed.say : '');
                if (!ids.length) { return; }
                // Those that arrived go into the list, and the page says why another one did not.
                keep();
                hidden('missed', missed ? missed.note : '');
                hidden('do', 'file:' + ids.join(','));
                edit.submit();
            });
        });
    })();
</script>
