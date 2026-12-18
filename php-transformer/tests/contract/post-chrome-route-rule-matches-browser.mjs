import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { launchHeadlessChrome } from '../Support/headless-chrome.mjs';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./post-chrome-route-rule-matches.php', import.meta.url)), '--browser-fixture'], { encoding: 'utf8' }));
const browser = await launchHeadlessChrome(chromium);
try {
    const page = await browser.newPage();
    const outline = () => page.locator('.journal-note').evaluate(element => {
        const style = getComputedStyle(element);
        return [style.outlineStyle, style.outlineWidth, style.outlineColor];
    });
    // The note is a static saved block. Compare its saved HTML using the
    // planned route CSS against the original HTML using the authored CSS.
    for (const [path, route] of Object.entries(fixture.routes)) {
        await page.route('https://journal.test/extra.css', request => request.fulfill({ contentType: 'text/css', body: fixture.extra }));
        await page.setContent(route.source.replace('<head>', '<head><base href="https://journal.test/">'));
        const expected = await outline();
        assert.equal(expected[0], path === 'beta.html' ? 'solid' : 'none');
        await page.setContent(`<style>${route.css}</style>${fixture.markup}`);
        assert.deepEqual(await outline(), expected, path);
        await page.unroute('https://journal.test/extra.css');
    }
} finally {
    await browser.close();
}
console.log('post chrome route rule matches browser: passed');
