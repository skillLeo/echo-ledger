// Draws the pictures a chat app shows for the link of a page after a call: public/images/page-preview-{en,ar,ur}.png for a
// summary and page-preview-sign-{en,ar,ur}.png for an agreement to sign, 1200 x 630.
// Their words come from resources/views/madad/send/words.php and words-sign.php. Run it in web/ after those words or the look changed:
//   PLAYWRIGHT_MODULE=../desktop/node_modules/playwright-core/index.mjs node scripts/pagePreview.mjs
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { resolve } from 'node:path';

const { chromium } = await import(pathToFileURL(resolve(process.env.PLAYWRIGHT_MODULE ?? '../desktop/node_modules/playwright-core/index.mjs')).href);
const words = JSON.parse(execFileSync('php', ['-r', 'echo json_encode(array_merge_recursive(require "resources/views/madad/send/words.php", require "resources/views/madad/send/words-sign.php"));'], { encoding: 'utf8' }));
const face = (name, file, weight) => `@font-face { font-family: "${name}"; font-weight: ${weight}; src: url(data:font/${file.endsWith('ttf') ? 'ttf' : 'woff2'};base64,${readFileSync(file).toString('base64')}); }`;
const fonts = [face('Inter', 'resources/fonts/papers/Inter-SemiBold.ttf', 600), face('Plex', 'resources/fonts/papers/IBMPlexSansArabic-SemiBold.ttf', 600), face('Nastaliq', 'public/fonts/noto-nastaliq-urdu-arabic.woff2', '400 700')].join('\n');
const mark = [...readFileSync('public/mark.svg', 'utf8').matchAll(/<path[^>]*>/g)].map(([path]) => path.replaceAll('#fff', '#0C6B63')).join('');

const page = (language, isToSign) => {
    const say = isToSign ? Object.fromEntries(Object.entries(words[language]).map(([key, text]) => [key, words[language][`${key}_sign`] ?? text])) : words[language];
    return `<!doctype html><html lang="${language}" dir="${language === 'en' ? 'ltr' : 'rtl'}"><meta charset="utf-8"><style>${fonts}
        * { box-sizing: border-box; margin: 0; }
        body { display: flex; flex-direction: column; justify-content: space-between; width: 1200px; height: 630px; padding: 76px 84px; background: #0C6B63; color: #FFF; font: 600 48px/1.3 Inter, Plex, sans-serif; }
        [lang="ur"] body { padding: 44px 84px 68px; font-family: Nastaliq; line-height: 1.9; }
        .kind { display: flex; align-items: center; gap: 28px; }
        .kind svg { width: 96px; height: 96px; padding: 12px; border-radius: 24px; background: #FFF; }
        h1 { font-size: 112px; line-height: 1.2; font-weight: 600; letter-spacing: -.02em; }
        [lang="ar"] h1 { letter-spacing: 0; }
        [lang="ur"] h1 { font-size: 92px; line-height: 1.9; letter-spacing: 0; }
        .two { display: flex; gap: 24px; }
        .two span { display: grid; place-content: center; min-width: 170px; height: 100px; padding: 0 44px; border: 3px solid #FFFFFF99; border-radius: 28px; font-size: 44px; line-height: 1; }
        [lang="ur"] .two span { padding-bottom: 26px; font-size: 40px; }
        .two span:first-child { border-color: #FFF; background: #FFF; color: #0C6B63; }
        </style><body><div class="kind"><svg viewBox="0 0 64 64">${mark}</svg>${say.preview_kind}</div><h1>${say.preview_ask}</h1><div class="two"><span>${say.preview_yes}</span><span>${say.preview_change}</span></div></body></html>`;
};

const browser = await chromium.launch();
const tab = await browser.newPage({ viewport: { width: 1200, height: 630 }, deviceScaleFactor: 1 });
for (const language of ['en', 'ar', 'ur']) {
    for (const isToSign of [false, true]) {
        await tab.setContent(page(language, isToSign));
        await tab.evaluate(() => document.fonts.ready);
        await tab.screenshot({ path: `public/images/page-preview-${isToSign ? 'sign-' : ''}${language}.png` });
    }
}
await browser.close();
