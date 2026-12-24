// A request link's page as a message (share/request-message.blade.php): wires its parts together.
import { messageEditor } from './editor.js';
import { attachments } from './files.js';
import { voiceNotes } from './voice.js';

const root = document.getElementById('request');
if (root) {
    const config = JSON.parse(root.dataset.config);
    const words = JSON.parse(root.dataset.words);
    const message = messageEditor(root, { words: words.message, limit: config.messageMaxChars ?? 20000, draftKey: 'el-request-draft:' + location.pathname, onPictures: (files) => files$.add(files, 'screenshot') });
    const voice = voiceNotes(root, { words: words.voice, maxSeconds: config.voiceMaxSeconds ?? 1800 });
    // While the server cannot measure voice notes it takes none, so the page offers none.
    if (config.voiceNotes === false) root.querySelector('.rq-voice-part').hidden = true;
    const files$ = attachments(root, { words: words.files, config, count: () => voice.notes().length + files$.items().length });

    // Leaving while a note records, or with something not sent, asks first.
    window.addEventListener('beforeunload', (event) => {
        if (voice.recording() || voice.notes().length || files$.items().length || !message.isEmpty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
}
