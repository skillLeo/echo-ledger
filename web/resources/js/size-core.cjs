// Every size the console says in the page (an upload's progress, a request link's files), as the server's
// App\Support\Formats::size and the apps say them (tests/Fixtures/sizes.json): "0.6 MB", "31.5 MB", "1.8 GB", "2 GB".
// 1024-based, MB under 1 GB, else GB, one decimal rounded half up without a trailing .0; anything above 0 bytes is at
// least 0.1 MB. Plain functions with no browser in them, so a test runs them under Node (tests/js/size-core.test.mjs);
// pages use them through window.ElSizeCore.
(function (root, factory) {
    const core = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = core;
    } else {
        root.ElSizeCore = core;
    }
})(typeof self !== 'undefined' ? self : this, function () {
    const MB = 1024 * 1024;
    const GB = 1024 * MB;

    /** [n] with one decimal, rounded half up, without a trailing ".0" ("1.8", "2", "31.5"). */
    function tenths(n) {
        const t = Math.floor(n * 10 + 0.5 + 1e-9);
        return t % 10 === 0 ? String(t / 10) : (t / 10).toFixed(1);
    }

    function size(bytes) {
        const b = Math.max(0, Number.isFinite(bytes) ? bytes : 0);
        const mb = Math.floor((b / MB) * 10 + 0.5 + 1e-9) / 10;
        if (b > 0 && mb === 0) return '0.1 MB';
        return b < GB && mb < 1024 ? tenths(b / MB) + ' MB' : tenths(b / GB) + ' GB';
    }

    return { size };
});
