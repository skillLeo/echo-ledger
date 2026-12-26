{{-- One press begins, one ends, two minutes at the most. The sound stays in this page until "Show me the changes": then it goes to the page's own address, once, and what it was is shown by the next page. No microphone, or nobody who answers for it: "Write" and their own browser. --}}
<script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
    (function () {
        function by(id) { return document.getElementById(id); }
        var form = by('page'), can = by('can'), cannot = by('cannot'), mic = by('mic'), play = by('play'), use = by('use'), again = by('again'), out = by('out'), copy = by('copy');
        var bars = by('bars').children, most = {{ App\Services\Madad\Voice\PageVoices::SECONDS }}, to = @json($here(['lang' => $language])), link = @json($address);
        var words = { start: @json($say('say_start')), stop: @json($say('say_stop')), runs: @json($say('say_runs')), ready: @json($say('say_ready')), allow: @json($say('say_allow')), quiet: @json($say('say_quiet')), play: @json($say('say_play')), pause: @json($say('say_pause')), comes: @json($say('say_comes')), works: @json($say('say_works')), again: @json($say('voice_again')), copied: @json($say('copied')) };
        var stream = null, recorder = null, room = null, ear = null, pieces = [], levels = [], loudest = 0, isLoud = false, began = 0, length = 0, timer = 0, asked = 0, sound = null, player = null, isBusy = false;

        // Out of a chat app: Android and newer iPhones have an address for "in the real browser". Everybody else copies the link.
        var agent = navigator.userAgent, bare = link.replace(/^https?:\/\//, '');
        if (/Android/.test(agent)) { out.href = 'intent://' + bare + '#Intent;scheme=' + location.protocol.replace(':', '') + ';action=android.intent.action.VIEW;end'; out.removeAttribute('target'); }
        if (/iPhone|iPad|iPod/.test(agent)) { out.href = 'x-safari-' + link; out.removeAttribute('target'); }
        copy.hidden = !(navigator.clipboard && navigator.clipboard.writeText);
        copy.addEventListener('click', function () { navigator.clipboard.writeText(link).then(function () { copy.textContent = words.copied; }, function () {}); });

        if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.MediaRecorder || !window.fetch || !window.crypto || !crypto.subtle) { return; }
        cannot.hidden = true;
        can.hidden = false;

        function say(text) { by('voice-note').textContent = text; by('voice-note').hidden = text === ''; if (text !== '') { by('voice-note').scrollIntoView({ block: 'center' }); } }
        function tell(text) { by('tell').textContent = text; }
        function clock(seconds) { var s = Math.floor(seconds); by('time').textContent = Math.floor(s / 60) + ':' + ('0' + s % 60).slice(-2); }
        function draw(shown, past) {
            for (var i = 0; i < bars.length; i++) {
                bars[i].style.transform = 'scaleY(' + Math.max(0.08, shown[i] || 0) + ')';
                bars[i].className = past > i / bars.length ? 'past' : '';
            }
        }
        function squeezed() {
            var all = [];
            for (var i = 0; i < bars.length; i++) {
                var from = Math.floor(i * levels.length / bars.length), to = Math.max(from + 1, Math.floor((i + 1) * levels.length / bars.length));
                all.push(Math.max.apply(null, levels.slice(from, to).concat(0)));
            }
            return all;
        }
        function show(what) {
            by('take').hidden = what === 'ready';
            by('ready').hidden = play.hidden = what !== 'ready';
            by('wave').hidden = what === 'start';
            by('mic-start').hidden = what === 'runs';
            by('mic-stop').hidden = what !== 'runs';
            by('mic-says').textContent = what === 'runs' ? words.stop : words.start;
            mic.className = what === 'runs' ? 'mic on' : 'mic';
        }
        function letGo() {
            clearInterval(timer);
            if (stream) { stream.getTracks().forEach(function (track) { track.stop(); }); }
            if (room) { room.close().catch(function () {}); }
            stream = room = ear = null;
        }
        function forget() {
            if (player) { player.pause(); URL.revokeObjectURL(player.src); }
            player = sound = null;
            by('play-start').hidden = false;
            by('play-stop').hidden = true;
        }
        function no() {
            asked++;
            letGo();
            recorder = null;
            mic.disabled = false;
            can.hidden = true;
            cannot.hidden = false;
        }
        function tick() {
            length = (performance.now() - began) / 1000;
            if (ear) {
                var bytes = new Uint8Array(ear.fftSize), sum = 0;
                ear.getByteTimeDomainData(bytes);
                for (var i = 0; i < bytes.length; i++) { sum += Math.pow((bytes[i] - 128) / 128, 2); }
                var level = Math.min(1, Math.sqrt(Math.sqrt(sum / bytes.length)) * 1.6);
                isLoud = isLoud || room.state === 'running';
                loudest = Math.max(loudest, level);
                levels.push(level);
            }
            clock(length);
            draw(levels.slice(-bars.length), 1);
            if (length >= most) { stop(); }
        }
        function start() {
            if (isBusy || recorder) { return; }
            var mine = ++asked, late = setTimeout(function () { if (mine === asked && !recorder) { cannot.hidden = false; } }, 8000);
            say('');
            forget();
            tell(words.allow);
            mic.disabled = true;
            Promise.resolve().then(function () {
                return navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } });
            }).then(function (now) {
                clearTimeout(late);
                if (mine !== asked) { now.getTracks().forEach(function (track) { track.stop(); }); return; }
                stream = now;
                var type = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/mp4'].filter(function (one) { return MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(one); })[0];
                recorder = new MediaRecorder(stream, type ? { mimeType: type, audioBitsPerSecond: 64000 } : {});
                pieces = [];
                levels = [];
                loudest = 0;
                isLoud = false;
                recorder.ondataavailable = function (event) { if (event.data && event.data.size) { pieces.push(event.data); } };
                recorder.onstop = done;
                recorder.onerror = no;
                // Another app takes the microphone, or it is pulled out: what was said until then is kept.
                stream.getAudioTracks().forEach(function (track) { track.onended = stop; });
                try {
                    room = new (window.AudioContext || window.webkitAudioContext)();
                    ear = room.createAnalyser();
                    ear.fftSize = 512;
                    room.createMediaStreamSource(stream).connect(ear);
                } catch (error) { ear = null; }
                recorder.start(1000);
                began = performance.now();
                timer = setInterval(tick, 100);
                mic.disabled = false;
                cannot.hidden = true;
                tell(words.runs);
                show('runs');
            }).catch(function () { clearTimeout(late); if (mine === asked) { no(); } });
        }
        function stop() {
            if (recorder && recorder.state !== 'inactive') { recorder.stop(); }
        }
        function done() {
            var type = recorder.mimeType || (pieces[0] && pieces[0].type) || 'audio/webm';
            letGo();
            recorder = null;
            sound = new Blob(pieces, { type: type });
            pieces = [];
            if (!sound.size) { sound = null; show('start'); tell(''); say(words.again); return; }
            show('ready');
            clock(length);
            draw(squeezed(), 0);
            tell(isLoud && loudest < 0.12 ? words.quiet : words.ready);
        }
        function listen() {
            if (!sound || isBusy) { return; }
            if (!player) {
                player = new Audio(URL.createObjectURL(sound));
                player.ontimeupdate = function () { clock(player.currentTime); draw(squeezed(), player.currentTime / Math.max(length, 0.1)); };
                player.onplay = player.onpause = player.onended = function () {
                    var runs = !player.paused && !player.ended;
                    by('play-start').hidden = runs;
                    by('play-stop').hidden = !runs;
                    play.setAttribute('aria-label', runs ? words.pause : words.play);
                    if (player.ended) { clock(length); draw(squeezed(), 0); }
                };
            }
            if (player.paused) { player.play().catch(function () {}); } else { player.pause(); }
        }
        function wait(ms) { return new Promise(function (go) { setTimeout(go, ms); }); }
        // A no of the server is said once. Without an answer it is tried again: the same sound twice is one sound there.
        function send(bytes, headers, tries) {
            return fetch(to, { method: 'POST', body: bytes, headers: headers, credentials: 'same-origin' }).then(function (answer) {
                return answer.status === 422 || answer.ok ? answer.json() : Promise.reject(new Error());
            }).then(function (answer) {
                return answer.note ? Promise.reject(answer) : answer;
            }).catch(function (error) {
                return error.say || tries < 1 ? Promise.reject(error) : wait(1500 * (4 - tries)).then(function () { return send(bytes, headers, tries - 1); });
            });
        }
        function hold(isOn) { isBusy = isOn; use.disabled = again.disabled = play.disabled = isOn; use.style.opacity = isOn ? '.55' : ''; }
        function bring() {
            if (!sound || isBusy) { return; }
            if (player) { player.pause(); }
            hold(true);
            say('');
            tell(words.comes);
            new Response(sound).arrayBuffer().then(function (bytes) {
                return crypto.subtle.digest('SHA-256', bytes).then(function (sum) {
                    var hash = Array.prototype.map.call(new Uint8Array(sum), function (one) { return ('0' + one.toString(16)).slice(-2); }).join('');
                    return send(bytes, { 'Content-Type': 'application/octet-stream', 'Upload-Code': form.elements.code.value, 'Upload-Page': form.elements.fingerprint.value, 'Upload-Chunk-Sha256': hash }, 3);
                });
            }).then(function (kept) {
                tell(words.works);
                form.elements['do'].value = 'hear:' + kept.id;
                form.submit();
            }).catch(function (error) {
                hold(false);
                tell(words.ready);
                say(error && error.say ? error.say : words.again);
                if (error && error.note === 'voice_write') { forget(); can.hidden = true; }
            });
        }
        mic.addEventListener('click', function () { if (recorder) { stop(); } else { start(); } });
        play.addEventListener('click', listen);
        again.addEventListener('click', function () { if (!isBusy) { forget(); show('start'); tell(''); start(); } });
        use.addEventListener('click', bring);
        addEventListener('pagehide', function () { asked++; if (recorder) { recorder.onstop = null; stop(); recorder = null; show('start'); tell(''); } letGo(); });
        addEventListener('pageshow', function (event) { if (event.persisted) { hold(false); mic.disabled = false; } });
    })();
</script>
