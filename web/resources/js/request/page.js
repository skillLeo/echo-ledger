// A request link's page as a message (share/request-message.blade.php): wires its parts together.
import { messageEditor } from './editor.js';

const root = document.getElementById('request');
if (root) {
    const config = JSON.parse(root.dataset.config);
    const words = JSON.parse(root.dataset.words);
    const message = messageEditor(root, { words: words.message, limit: config.messageMaxChars ?? 20000, draftKey: 'el-request-draft:' + location.pathname });

    // Leaving with a message not sent asks first (its draft stays in this browser too).
    window.addEventListener('beforeunload', (event) => {
        if (!message.isEmpty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
}
