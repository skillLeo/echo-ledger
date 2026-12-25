// What a request link's files page (share/request.blade.php, while request_messages is off) says about a file the
// server refused or could not finish: always the page's own words, in the visitor's language, never the server's (they
// are English, and an address the server does not know answers with the framework's text), as the message page does
// (resources/js/request/message-core.js stoppedWords). Plain functions with no browser in them, so a test runs them
// under Node (tests/js/request-files-core.test.mjs); the page uses them through window.ElRequestFilesCore.
(function (root, factory) {
    const core = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = core;
    } else {
        root.ElRequestFilesCore = core;
    }
})(typeof self !== 'undefined' ? self : this, function () {
    /** [text] with its :placeholders filled; in a right-to-left page each value is isolated, as the server's words are. */
    function fill(text, values, rtl = false) {
        return Object.entries(values).reduce((out, [k, v]) => out.replaceAll(':' + k, rtl ? '\u2068' + v + '\u2069' : String(v)), String(text));
    }

    /**
     * The page's words for an answer that was not the one hoped for. [res] is { status, json } (status 0: no answer);
     * [words] the page's words; [file].audio whether the file is a sound or video file; [config] the page's settings
     * (maxBytes, maxDocumentBytes, documents); [size] says a number of bytes as the apps do. A known refusal has its
     * own words; else the status decides.
     */
    function refusal(res, words, { audio = true, config = {}, size = String, rtl = false } = {}) {
        const json = (res && res.json) || {};
        const status = Number((res && res.status) || 0);
        const known = {
            offline: words.offline,
            storage_full: words.storageFull,
            not_found: words.gone,
            too_many_files: words.tooMany,
            unsupported_type: (config.documents || []).length ? words.notTaken : words.onlySound,
            too_large: audio ? fill(words.tooLarge, { size: size(config.maxBytes) }, rtl) : fill(words.documentTooLarge, { size: size(config.maxDocumentBytes) }, rtl),
            upload_complete: words.alreadySent,
            upload_finished: words.failed,
            upload_incomplete: words.serverTrouble,
            verification_failed: words.damaged,
        };
        if (Object.prototype.hasOwnProperty.call(known, json.code ?? '')) return known[json.code];
        if (status === 0) return words.offline;
        if (status === 404 || status === 410) return words.gone;
        if (status === 409) return words.alreadySent;
        if (status === 429) return words.rateLimited;
        return status >= 500 ? words.serverTrouble : words.failed;
    }

    return { fill, refusal };
});
