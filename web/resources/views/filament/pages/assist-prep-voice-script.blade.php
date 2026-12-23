{{--
    Get ready's microphone (PARITY row 89, ca_prep_v2): elPrepVoice records a voice note for a box, or a quick question's
    spoken answer, in the browser. It starts only on a click; while it records the row shows Cancel, the time with the
    longest the plan takes (it stops and sends by itself there, as the apps do) and Stop (Done for an answer). The audio
    lives only in memory until it is sent through Livewire's upload (this session, with its CSRF token) to the property
    config.target; nothing is kept in the browser (no storage of any kind), and the microphone is let go as soon as it
    stops. The server hears it as it hears the apps' (AssistPrepWork::addVoice / voiceWords): its type from its bytes,
    its length decoded there, its limits and minutes. This page alone may use the microphone (SecurityHeaders::
    MICROPHONE_ROUTES). One recording at a time on the page ($store.elVoice.on).
--}}
<script>
    (() => {
        if (window.elPrepVoiceScript) return;
        window.elPrepVoiceScript = true;
        // What MediaRecorder makes, in the order the server is asked to hear them: webm/opus (Chrome, Firefox, Edge),
        // mp4/aac (Safari), ogg/opus.
        const TYPES = ['audio/webm;codecs=opus', 'audio/mp4', 'audio/ogg;codecs=opus', 'audio/webm'];
        const extension = (type) => (type.includes('mp4') ? 'm4a' : type.includes('ogg') ? 'ogg' : 'webm');
        const clock = (s) => Math.floor(s / 60) + ':' + String(Math.floor(s % 60)).padStart(2, '0');
        const register = () => {
            window.Alpine.store('elVoice', { on: false });
            window.Alpine.data('elPrepVoice', (config) => ({
                // idle → starting (the browser asks for the microphone) → recording → sending → idle
                state: 'idle',
                seconds: 0,
                level: 0,
                error: '',
                max: config.max,
                get recording() { return this.state === 'recording' || this.state === 'sending'; },
                clock,
                timerLabel() { return config.words.timer.replace(':time', clock(this.seconds)); },
                async start() {
                    const store = window.Alpine.store('elVoice');
                    if (this.state !== 'idle' || store.on) return;
                    this.error = '';
                    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || typeof window.MediaRecorder === 'undefined') {
                        this.error = config.words.cannot;
                        return;
                    }
                    store.on = true;
                    this.state = 'starting';
                    try {
                        this.stream = await navigator.mediaDevices.getUserMedia({ audio: true });
                    } catch (e) {
                        this.state = 'idle';
                        store.on = false;
                        this.error = e && (e.name === 'NotAllowedError' || e.name === 'SecurityError') ? config.words.blocked : config.words.noMic;
                        return;
                    }
                    // The page went, or Cancel was pressed, while the browser asked: nothing records.
                    if (this.state !== 'starting') {
                        this.release();
                        return;
                    }
                    const type = TYPES.find((t) => window.MediaRecorder.isTypeSupported && window.MediaRecorder.isTypeSupported(t)) || '';
                    try {
                        this.recorder = new window.MediaRecorder(this.stream, type ? { mimeType: type } : undefined);
                    } catch (e) {
                        this.release();
                        this.state = 'idle';
                        this.error = config.words.cannot;
                        return;
                    }
                    this.chunks = [];
                    this.recorder.ondataavailable = (e) => { if (e.data && e.data.size) this.chunks.push(e.data); };
                    this.recorder.start(1000);
                    this.began = performance.now();
                    this.seconds = 0;
                    this.state = 'recording';
                    this.meter();
                    // At the plan's longest it stops and is sent by itself, as in the apps.
                    this.ticker = setInterval(() => {
                        this.seconds = Math.min(this.max, (performance.now() - this.began) / 1000);
                        if (this.seconds >= this.max) this.stop();
                    }, 250);
                    this.$nextTick(() => this.$refs.stop && this.$refs.stop.focus());
                },
                // The microphone's level, five bars, from an analyser on the same stream (nothing is recorded by it).
                meter() {
                    try {
                        const Context = window.AudioContext || window.webkitAudioContext;
                        this.context = new Context();
                        const analyser = this.context.createAnalyser();
                        analyser.fftSize = 512;
                        this.context.createMediaStreamSource(this.stream).connect(analyser);
                        const data = new Uint8Array(analyser.fftSize);
                        const step = () => {
                            if (this.state !== 'recording') return;
                            analyser.getByteTimeDomainData(data);
                            let sum = 0;
                            for (const v of data) sum += ((v - 128) / 128) ** 2;
                            this.level = Math.min(5, Math.round(Math.sqrt(sum / data.length) * 20));
                            this.frame = requestAnimationFrame(step);
                        };
                        step();
                    } catch (e) {
                        this.level = 0;
                    }
                },
                cancel() {
                    if (this.state === 'sending') return;
                    this.release();
                    this.state = 'idle';
                    this.$nextTick(() => this.$refs.mic && this.$refs.mic.focus());
                },
                stop() {
                    if (this.state !== 'recording' || !this.recorder) return;
                    this.state = 'sending';
                    clearInterval(this.ticker);
                    const recorder = this.recorder;
                    const type = (recorder.mimeType || 'audio/webm').split(';')[0];
                    recorder.onstop = () => {
                        const file = new File(this.chunks, 'voice-note.' + extension(type), { type });
                        this.chunks = [];
                        this.release(false);
                        const finish = () => {
                            this.state = 'idle';
                            this.seconds = 0;
                            window.Alpine.store('elVoice').on = false;
                        };
                        this.$wire.upload(config.target, file, finish, finish);
                    };
                    recorder.stop();
                },
                // Lets go of the microphone, the meter and anything recorded; [free] also frees the page's one recording.
                release(free = true) {
                    clearInterval(this.ticker);
                    if (this.frame) cancelAnimationFrame(this.frame);
                    if (this.recorder && this.recorder.state !== 'inactive') {
                        this.recorder.onstop = null;
                        try { this.recorder.stop(); } catch (e) { /* already stopped */ }
                    }
                    this.recorder = null;
                    this.chunks = [];
                    if (this.stream) this.stream.getTracks().forEach((t) => t.stop());
                    this.stream = null;
                    if (this.context) this.context.close().catch(() => {});
                    this.context = null;
                    this.level = 0;
                    if (free) window.Alpine.store('elVoice').on = false;
                },
                destroy() {
                    if (this.state !== 'idle') this.release();
                    this.state = 'idle';
                },
            }));
        };
        if (window.Alpine) register(); else document.addEventListener('alpine:init', register);
    })();
</script>
