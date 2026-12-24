// A line break only one device shows carries a device class
// (`<br class="data-blocks-engine-capture-mobile-only">`). Core RichText keeps
// no attribute on a line break: the editor loaded it as a bare break, so the
// desktop canvas showed the mobile break too and each such paragraph gained a
// line, and a save dropped the class from the post. The device condition now
// rides a RichText format element around the break, which RichText keeps.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
const html = '<style>'
    + '@media(min-width:768px){.data-blocks-engine-capture-mobile-only{display:none!important}}'
    + '@media(max-width:767px){.data-blocks-engine-capture-desktop-only{display:none!important}}'
    + 'body{margin:0}p{margin:0;font:20px/30px sans-serif;white-space:nowrap}'
    + '</style>'
    + '<main><p>Visit the studio,<br class="data-blocks-engine-capture-mobile-only"> any weekday.</p>'
    + '<p>Bring a friend<br class="data-blocks-engine-capture-desktop-only"> along.</p></main>';
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8' }));
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
const markup = result.serialized_blocks;

// Core RichText loads a line break without its attributes and keeps the
// attributes of a format element (its value round-trips unchanged).
const richText = () => document.querySelectorAll('p').forEach((p) => {
    p.setAttribute('contenteditable', 'true');
    p.querySelectorAll('br').forEach((br) => {
        const bare = document.createElement('br');
        bare.setAttribute('data-rich-text-line-break', 'true');
        br.replaceWith(bare);
    });
});
const heights = () => [...document.querySelectorAll('p')].map(p => p.getBoundingClientRect().height);
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    for (const [width, expected] of [[1440, [30, 60]], [390, [60, 30]]]) {
        await page.setViewportSize({ width, height: 900 });
        await page.setContent(`<style>${css}</style>${markup}`);
        assert.deepEqual(await page.evaluate(heights), expected, `${width}px: the front end shows only the device's own break`);
        await page.setContent(`<style>${css}</style><div class="editor-styles-wrapper">${markup}</div>`);
        await page.evaluate(richText);
        assert.deepEqual(await page.evaluate(heights), expected, `${width}px: the editor shows only the device's own break`);
    }
    console.log('device line break editor layout passed');
} finally {
    await browser.close();
}
