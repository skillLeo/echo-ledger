// The message box on a request link's page: Tiptap (the engine of Filament's rich editor) with only what the server
// keeps (docs/API.md "Request messages"): headings, bold, italic, underline, strike, small and large text, six safe
// colours, lists, quotes, links and simple tables. Pasting from Word, Google Docs, email or the web keeps those and
// drops the rest; pictures pasted here become attachments instead. The limit is counted as the server counts.
import { Editor, Extension, Mark } from '@tiptap/core';
import { Plugin } from '@tiptap/pm/state';
import { DOMSerializer, Slice } from '@tiptap/pm/model';
import Document from '@tiptap/extension-document';
import Paragraph from '@tiptap/extension-paragraph';
import Text from '@tiptap/extension-text';
import Bold from '@tiptap/extension-bold';
import Italic from '@tiptap/extension-italic';
import Underline from '@tiptap/extension-underline';
import Strike from '@tiptap/extension-strike';
import Heading from '@tiptap/extension-heading';
import Blockquote from '@tiptap/extension-blockquote';
import Link from '@tiptap/extension-link';
import HardBreak from '@tiptap/extension-hard-break';
import { BulletList, ListItem, ListKeymap, OrderedList } from '@tiptap/extension-list';
import { TableKit } from '@tiptap/extension-table';
import { Placeholder, UndoRedo } from '@tiptap/extensions';
import { COLORS, colorOf, countSaid, countState, countedText, length, markerKind, msoLevel, sizeOf } from './message-core.js';

const inHeading = (el) => !!el.closest?.('h1, h2, h3, h4, h5, h6');

/** Small and large text: <span data-size>, read from a paste's font sizes too. */
const TextSize = Mark.create({
    name: 'textSize',
    addAttributes: () => ({ size: { default: null, renderHTML: (a) => (a.size ? { 'data-size': a.size } : {}) } }),
    parseHTML: () => [
        { tag: 'span[data-size]', consuming: false, getAttrs: (el) => (['small', 'large'].includes(el.dataset.size) ? { size: el.dataset.size } : false) },
        { style: 'font-size', consuming: false, getAttrs: (value) => { const size = sizeOf(value); return size ? { size } : false; } },
        { tag: 'small', attrs: { size: 'small' } },
        { tag: 'big', attrs: { size: 'large' } },
    ],
    renderHTML: ({ HTMLAttributes }) => ['span', HTMLAttributes, 0],
});

/** The six safe colours: <span data-color>, read from a paste's colours by the nearest one. */
const TextColor = Mark.create({
    name: 'textColor',
    addAttributes: () => ({ color: { default: null, renderHTML: (a) => (a.color ? { 'data-color': a.color } : {}) } }),
    parseHTML: () => [
        { tag: 'span[data-color]', consuming: false, getAttrs: (el) => (COLORS.includes(el.dataset.color) ? { color: el.dataset.color } : false) },
        { style: 'color', consuming: false, getAttrs: (value) => { const color = colorOf(value); return color ? { color } : false; } },
        { tag: 'font[color]', consuming: false, getAttrs: (el) => { const color = colorOf(el.getAttribute('color')); return color ? { color } : false; } },
    ],
    renderHTML: ({ HTMLAttributes }) => ['span', HTMLAttributes, 0],
});

/** Every block reads right to left or left to right by its own first letters (Urdu, Arabic and English mixed). */
const Direction = Extension.create({
    name: 'direction',
    addGlobalAttributes: () => [{
        types: ['paragraph', 'heading', 'listItem', 'blockquote', 'tableCell', 'tableHeader'],
        attributes: { dir: { default: 'auto', parseHTML: () => 'auto', renderHTML: () => ({ dir: 'auto' }) } },
    }],
});

/** Word's own headings h1 to h6 as the message's two (h2, h3). */
const Headings = Heading.extend({
    parseHTML: () => [['h1', 2], ['h2', 2], ['h3', 3], ['h4', 3], ['h5', 3], ['h6', 3]].map(([tag, level]) => ({ tag, attrs: { level } })),
}).configure({ levels: [2, 3] });

/**
 * Word (desktop) pastes its lists as paragraphs with an mso-list style and the bullet or number written in: they become
 * real lists, nested by their level, without the written markers.
 */
export function wordLists(html) {
    if (!/mso-list/i.test(html)) return html;
    const page = new DOMParser().parseFromString(html, 'text/html');
    const marker = (p) => {
        let text = '';
        const ignored = p.querySelectorAll('[style*="mso-list:Ignore" i], [style*="mso-list: Ignore" i]');
        ignored.forEach((el) => { text += el.textContent; el.remove(); });
        // Older Word writes the marker between <!--[if !supportLists]--> and <!--[endif]-->.
        const walker = page.createTreeWalker(p, NodeFilter.SHOW_COMMENT);
        const starts = [];
        while (walker.nextNode()) if (/\[if !supportLists\]/i.test(walker.currentNode.data)) starts.push(walker.currentNode);
        starts.forEach((start) => {
            let node = start.nextSibling;
            while (node && !(node.nodeType === Node.COMMENT_NODE && /\[endif\]/i.test(node.data))) {
                const next = node.nextSibling;
                text += node.textContent;
                node.remove();
                node = next;
            }
        });
        return text;
    };
    const paragraphs = Array.from(page.body.querySelectorAll('p')).filter((p) => msoLevel(p.getAttribute('style')) > 0);
    let stack = [];
    paragraphs.forEach((p) => {
        const level = msoLevel(p.getAttribute('style'));
        const kind = markerKind(marker(p)) === 'ordered' ? 'ol' : 'ul';
        // A list goes on while its paragraphs follow each other; anything between starts a new one.
        if (!stack.length || p.previousElementSibling !== stack[0]) stack = [];
        while (stack.length > level) stack.pop();
        while (stack.length < level) {
            const list = page.createElement(kind);
            if (stack.length === 0) p.before(list);
            else (stack[stack.length - 1].lastElementChild ?? stack[stack.length - 1]).appendChild(list);
            stack.push(list);
        }
        const item = page.createElement('li');
        item.append(...p.childNodes);
        stack[stack.length - 1].appendChild(item);
        p.remove();
    });
    return page.body.innerHTML;
}

export function messageEditor(root, { words, limit, draftKey, onChange, onPictures }) {
    const box = root.querySelector('.rq-editor');
    const mount = root.querySelector('.rq-text');
    const counter = root.querySelector('.rq-count');
    const draftSaid = root.querySelector('.rq-draft');
    const said = root.querySelector('.rq-message-said');
    const linkBar = root.querySelector('.rq-linkbar');
    const linkInput = linkBar.querySelector('input');
    const number = (n) => n.toLocaleString('en-US');
    const count = (doc) => length(countedText(doc.toJSON()));
    let saveTimer = null;
    let lastState = 'ok';

    const fits = (doc) => count(doc) <= limit;

    // The limit: typing stops there (deleting always works), and a paste is cut to what still fits.
    const Limit = Extension.create({
        name: 'limit',
        addProseMirrorPlugins: () => [new Plugin({
            filterTransaction: (tr, state) => !tr.docChanged || fits(tr.doc) || count(tr.doc) <= count(state.doc),
            props: {
                handlePaste(view, event, slice) {
                    const pictures = Array.from(event.clipboardData?.files ?? []).filter((file) => file.type.startsWith('image/'));
                    const html = event.clipboardData?.getData('text/html') ?? '';
                    // A picture alone (a screenshot) is an attachment; Word's picture of copied text, with its text, is not.
                    const words = html.replace(/<[^>]*>/g, '').replace(/&nbsp;|\s/g, '');
                    if (pictures.length && words === '') {
                        onPictures?.(pictures);
                        return true;
                    }
                    if (fits(view.state.tr.replaceSelection(slice).doc)) return false;
                    let low = 0;
                    let high = slice.content.size;
                    while (low < high) {
                        const mid = Math.ceil((low + high) / 2);
                        if (fits(view.state.tr.replaceSelection(new Slice(slice.content.cut(0, mid), slice.openStart, 0)).doc)) low = mid;
                        else high = mid - 1;
                    }
                    if (low > 0) view.dispatch(view.state.tr.replaceSelection(new Slice(slice.content.cut(0, low), slice.openStart, 0)).scrollIntoView());
                    show();
                    return true;
                },
                transformPastedHTML: (html) => wordLists(html),
            },
        })],
    });

    const editor = new Editor({
        element: mount,
        extensions: [
            Document, Paragraph, Text, Bold, Italic, Underline, Strike, Headings, Blockquote, HardBreak,
            BulletList, OrderedList, ListItem, ListKeymap, TextSize, TextColor, Direction, UndoRedo,
            TableKit.configure({ table: { resizable: false } }),
            Link.configure({ openOnClick: false, autolink: true, linkOnPaste: true, defaultProtocol: 'https', protocols: ['mailto'], isAllowedUri: (url) => /^(https?:|mailto:)/i.test(url), HTMLAttributes: { rel: 'noopener nofollow', target: '_blank' } }),
            Placeholder.configure({ placeholder: words.placeholder }),
            Limit,
        ],
        editorProps: { attributes: { class: 'rq-prose', role: 'textbox', 'aria-multiline': 'true', 'aria-labelledby': 'rq-message-title', 'aria-describedby': 'rq-count' } },
        onUpdate: () => { show(); queueSave(); onChange?.(); },
        onSelectionUpdate: () => mark(),
        onTransaction: () => mark(),
    });

    function show() {
        const n = count(editor.state.doc);
        counter.textContent = `${number(n)} / ${number(limit)}`;
        const state = countState(n, limit);
        counter.dataset.state = state;
        box.classList.toggle('full', n >= limit);
        // Read out only when the counter turns amber or full, not at every letter.
        if (state !== lastState && state !== 'ok') said.textContent = countSaid(words, n, limit, number);
        lastState = state;
    }

    // The toolbar shows what is on where the cursor is.
    function mark() {
        root.querySelectorAll('[data-format]').forEach((button) => {
            const [name, value] = button.dataset.format.split(':');
            const attrs = name === 'heading' ? { level: Number(value) } : name === 'textSize' ? { size: value } : name === 'textColor' ? { color: value } : undefined;
            const on = value === 'none' ? !editor.isActive(name) : editor.isActive(name, attrs);
            button.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        root.querySelectorAll('[data-history]').forEach((button) => { button.disabled = !editor.can()[button.dataset.history](); });
    }

    const run = {
        bold: () => editor.chain().focus().toggleBold().run(),
        italic: () => editor.chain().focus().toggleItalic().run(),
        underline: () => editor.chain().focus().toggleUnderline().run(),
        strike: () => editor.chain().focus().toggleStrike().run(),
        'heading:2': () => editor.chain().focus().toggleHeading({ level: 2 }).run(),
        'heading:3': () => editor.chain().focus().toggleHeading({ level: 3 }).run(),
        'paragraph:none': () => editor.chain().focus().setParagraph().run(),
        bulletList: () => editor.chain().focus().toggleBulletList().run(),
        orderedList: () => editor.chain().focus().toggleOrderedList().run(),
        blockquote: () => editor.chain().focus().toggleBlockquote().run(),
        undo: () => editor.chain().focus().undo().run(),
        redo: () => editor.chain().focus().redo().run(),
    };
    root.querySelectorAll('[data-format], [data-history]').forEach((button) => {
        button.addEventListener('mousedown', (e) => e.preventDefault());
        button.addEventListener('click', () => {
            const key = button.dataset.format ?? button.dataset.history;
            const [name, value] = key.split(':');
            if (run[key]) run[key]();
            else if (name === 'textSize') editor.chain().focus().unsetMark('textSize').setMark('textSize', value === 'normal' ? null : { size: value }).run();
            else if (name === 'textColor') editor.chain().focus().unsetMark('textColor').setMark('textColor', value === 'none' ? null : { color: value }).run();
            else if (name === 'link') openLink();
            button.closest('details')?.removeAttribute('open');
        });
    });

    // The Style, Size and Colour menus: one open at a time, closed by a click elsewhere or Escape.
    const picks = Array.from(root.querySelectorAll('.rq-pick'));
    document.addEventListener('click', (e) => picks.forEach((pick) => !pick.contains(e.target) && pick.removeAttribute('open')));
    picks.forEach((pick) => {
        pick.addEventListener('toggle', () => pick.open && picks.forEach((other) => other !== pick && other.removeAttribute('open')));
        pick.addEventListener('keydown', (e) => {
            if (e.key !== 'Escape' || !pick.open) return;
            pick.removeAttribute('open');
            pick.querySelector('summary').focus();
        });
    });

    // A link: the address goes in a small bar under the toolbar (Ctrl or Cmd+K opens it too).
    function openLink() {
        linkInput.value = editor.getAttributes('link').href ?? '';
        linkBar.hidden = false;
        linkInput.focus();
        linkInput.select();
    }
    function closeLink() {
        linkBar.hidden = true;
        editor.commands.focus();
    }
    linkBar.addEventListener('submit', (e) => {
        e.preventDefault();
        let href = linkInput.value.trim();
        if (href && !/^(https?:|mailto:)/i.test(href)) href = (/^[^\s@]+@[^\s@]+$/.test(href) ? 'mailto:' : 'https://') + href;
        if (!href) editor.chain().focus().extendMarkRange('link').unsetLink().run();
        else if (editor.state.selection.empty && !editor.isActive('link')) editor.chain().focus().insertContent({ type: 'text', text: href.replace(/^mailto:/, ''), marks: [{ type: 'link', attrs: { href } }] }).run();
        else editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
        closeLink();
    });
    linkBar.querySelector('[data-link="remove"]').addEventListener('click', () => { linkInput.value = ''; linkBar.requestSubmit(); });
    linkBar.addEventListener('keydown', (e) => e.key === 'Escape' && closeLink());
    mount.addEventListener('keydown', (e) => {
        if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
            e.preventDefault();
            openLink();
        }
    });

    // The draft stays in this browser every few seconds, and goes once the message is sent.
    function queueSave() {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(save, 2000);
    }
    function save() {
        try {
            if (editor.isEmpty) localStorage.removeItem(draftKey);
            else localStorage.setItem(draftKey, JSON.stringify({ html: editor.getHTML(), at: Date.now() }));
            draftSaid.textContent = editor.isEmpty ? '' : words.draftSaved;
        } catch {
            // Private windows and full storage keep no draft; the message itself is unaffected.
        }
    }
    try {
        const draft = JSON.parse(localStorage.getItem(draftKey) ?? 'null');
        if (draft?.html && Date.now() - draft.at < 7 * 24 * 3600 * 1000) {
            editor.commands.setContent(draft.html, { emitUpdate: false });
            draftSaid.textContent = words.draftRestored;
        }
    } catch {
        // No draft to bring back.
    }
    show();
    mark();

    return {
        html: () => (editor.isEmpty ? '' : editor.getHTML()),
        fragment: () => DOMSerializer.fromSchema(editor.schema).serializeFragment(editor.state.doc.content),
        isEmpty: () => editor.isEmpty || countedText(editor.state.doc.toJSON()).trim() === '',
        setEditable: (on) => editor.setEditable(on),
        forget() {
            clearTimeout(saveTimer);
            try { localStorage.removeItem(draftKey); } catch { /* nothing kept */ }
        },
        clear() {
            this.forget();
            editor.commands.clearContent(true);
            draftSaid.textContent = '';
        },
    };
}
