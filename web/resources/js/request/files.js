// Screenshots and files on a request link's page: choose or drop files, paste a picture anywhere (Ctrl or Cmd+V), or
// "Take screenshot" on a computer (the browser asks which screen or window, one picture is taken and sharing stops at
// once). Each shows as a thumbnail or a file row with its size and a Remove button. Checked against the link as the
// server checks (types, sizes, number of files) before anything is sent.

import { fill as fillIn, shownName } from './message-core.js';

export function attachments(root, { words, config, count, onChange }) {
    const list = root.querySelector('.rq-files');
    const pick = root.querySelector('.rq-pick-files');
    const drop = root.querySelector('.rq-dropzone');
    const shoot = root.querySelector('[data-files="screenshot"]');
    const alert = root.querySelector('.rq-files-alert');
    const said = root.querySelector('.rq-files-said');
    const items = [];
    let shots = 0;

    const fill = (text, values) => fillIn(text, values, document.dir === 'rtl');
    const size = (bytes) => window.ElSizeCore.size(bytes);
    const say = (text) => { said.textContent = ''; said.textContent = text; };
    const ending = (name) => (name.includes('.') ? name.split('.').pop().toLowerCase() : '');

    // A computer's browser that can share a screen gets "Take screenshot"; phones cannot, so they never see it. Nor does
    // a page whose Permissions-Policy blocks sharing, where the browser can tell (Chrome and Edge; elsewhere the server's
    // policy must allow display-capture on this page, or the press reads as a cancel).
    const policy = document.permissionsPolicy || document.featurePolicy;
    const allowed = typeof policy?.allowsFeature === 'function' ? policy.allowsFeature('display-capture') : true;
    const canShoot = allowed && !!navigator.mediaDevices?.getDisplayMedia && window.matchMedia('(pointer: fine)').matches;
    shoot.hidden = !canShoot;

    function problemOf(file, kind) {
        const extension = ending(file.name);
        const sound = config.audio.includes(extension) || /^audio\//.test(file.type) || /^video\/(mp4|webm)$/.test(file.type);
        const picture = /^image\/(png|jpeg|webp)$/.test(file.type);
        if (!sound && !(kind === 'screenshot' && picture) && !config.documents.includes(extension)) return words.notTaken;
        if (file.size === 0) return words.empty;
        if (file.size > config.maxBytes) return fill(words.tooLarge, { size: size(config.maxBytes) });
        if (!sound && file.size > config.maxDocumentBytes) return fill(words.documentTooLarge, { size: size(config.maxDocumentBytes) });
        return '';
    }

    function add(files, kind) {
        alert.hidden = true;
        const problems = [];
        for (const original of Array.from(files || [])) {
            if (count() >= config.maxFiles) {
                problems.push(fill(words.tooMany, { count: config.maxFiles }));
                break;
            }
            let file = original;
            if (kind === 'screenshot') {
                shots += 1;
                const extension = { 'image/jpeg': 'jpg', 'image/webp': 'webp' }[file.type] ?? 'png';
                file = new File([file], `${fillIn(words.screenshotName, { n: shots })}.${extension}`, { type: file.type || 'image/png' });
            }
            const problem = problemOf(file, kind);
            if (problem) {
                problems.push(`${file.name}: ${problem}`);
                continue;
            }
            const item = { file, kind: kind === 'screenshot' ? 'screenshot' : 'file', url: /^image\//.test(file.type) ? URL.createObjectURL(file) : null };
            items.push(item);
            list.appendChild(row(item));
            say(fill(words.added, { name: file.name }));
        }
        if (problems.length) {
            alert.textContent = problems.join(' ');
            alert.hidden = false;
        }
        pick.value = '';
        onChange?.();
    }

    function row(item) {
        const li = document.createElement('li');
        li.className = 'rq-file' + (item.url ? ' rq-file-picture' : '');
        const thumb = document.createElement(item.url ? 'img' : 'span');
        thumb.className = 'rq-thumb';
        if (item.url) {
            thumb.src = item.url;
            thumb.alt = '';
        } else {
            thumb.textContent = (ending(item.file.name) || '?').slice(0, 4).toUpperCase();
            thumb.setAttribute('aria-hidden', 'true');
        }
        const text = document.createElement('span');
        text.className = 'rq-file-text';
        const name = document.createElement('span');
        name.className = 'rq-file-name';
        name.dir = 'auto';
        name.textContent = shownName(item.file.name);
        const meta = document.createElement('span');
        meta.className = 'rq-file-size';
        const bytes = document.createElement('bdi');
        bytes.dir = 'ltr';
        bytes.textContent = size(item.file.size);
        meta.appendChild(bytes);
        text.append(name, meta);
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'rq-icon rq-file-remove';
        remove.setAttribute('aria-label', fill(words.remove, { name: item.file.name }));
        remove.appendChild(root.querySelector('#rq-x').content.firstElementChild.cloneNode(true));
        remove.addEventListener('click', () => {
            items.splice(items.indexOf(item), 1);
            if (item.url) URL.revokeObjectURL(item.url);
            li.remove();
            say(fill(words.removed, { name: item.file.name }));
            (list.querySelector('.rq-file-remove') ?? pick.closest('label') ?? drop).focus?.();
            onChange?.();
        });
        li.append(thumb, text, remove);
        return li;
    }

    async function screenshot() {
        alert.hidden = true;
        let stream;
        try {
            stream = await navigator.mediaDevices.getDisplayMedia({ video: true, audio: false });
        } catch (error) {
            if (error?.name !== 'NotAllowedError' && error?.name !== 'AbortError') {
                alert.textContent = words.screenshotFailed;
                alert.hidden = false;
            }
            return;
        }
        try {
            const video = document.createElement('video');
            video.muted = true;
            video.playsInline = true;
            video.srcObject = stream;
            await video.play();
            await new Promise((resolve) => (video.requestVideoFrameCallback ? video.requestVideoFrameCallback(resolve) : setTimeout(resolve, 150)));
            const canvas = document.createElement('canvas');
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            canvas.getContext('2d').drawImage(video, 0, 0);
            stream.getTracks().forEach((track) => track.stop());
            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
            if (blob) add([new File([blob], 'screenshot.png', { type: 'image/png' })], 'screenshot');
        } catch {
            alert.textContent = words.screenshotFailed;
            alert.hidden = false;
        } finally {
            stream.getTracks().forEach((track) => track.stop());
        }
    }

    pick.addEventListener('change', () => add(pick.files, 'file'));
    shoot.addEventListener('click', screenshot);
    ['dragenter', 'dragover'].forEach((type) => drop.addEventListener(type, (e) => { e.preventDefault(); drop.classList.add('over'); }));
    ['dragleave', 'drop'].forEach((type) => drop.addEventListener(type, () => drop.classList.remove('over')));
    drop.addEventListener('drop', (e) => { e.preventDefault(); add(e.dataTransfer.files, 'file'); });
    // A picture pasted anywhere outside the message box and the fields (the message box sends its own here).
    document.addEventListener('paste', (e) => {
        if (e.target.closest?.('.rq-text, input, textarea') || root.querySelector('[data-step="compose"]')?.hidden) return;
        const pictures = Array.from(e.clipboardData?.files ?? []).filter((file) => file.type.startsWith('image/'));
        if (!pictures.length) return;
        e.preventDefault();
        add(pictures, 'screenshot');
    });

    return {
        add,
        /** The attachments, in order: { file, kind: 'screenshot' | 'file', url }. */
        items: () => items.slice(),
        clear() {
            items.splice(0).forEach((item) => item.url && URL.revokeObjectURL(item.url));
            list.replaceChildren();
            shots = 0;
        },
    };
}
