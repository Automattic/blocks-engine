import { launchHeadlessChrome } from '../Support/headless-chrome.mjs';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const blockLibrary = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./fixed-background-image.php', import.meta.url)), '--browser'], { encoding: 'utf8' }));
const browser = await launchHeadlessChrome(chromium);
try {
    const page = await browser.newPage();
    // Every row and column of this photo has its own colour, so any change
    // of crop, scale or scroll behaviour changes the pixels.
    const photo = '<svg xmlns="http://www.w3.org/2000/svg" width="1000" height="1000"><defs><linearGradient id="a" x2="0" y2="1"><stop stop-color="red"/><stop offset="1" stop-color="blue"/></linearGradient><linearGradient id="b"><stop stop-color="lime" stop-opacity="0"/><stop offset="1" stop-color="lime" stop-opacity=".6"/></linearGradient></defs><rect width="1000" height="1000" fill="url(#a)"/><rect width="1000" height="1000" fill="url(#b)"/></svg>';
    await page.route('**/photo.png', route => route.fulfill({ contentType: 'image/svg+xml', body: photo }));
    // Compare the photos alone, before and after scrolling.
    const paint = async html => {
        await page.setContent(html, { waitUntil: 'load' });
        await page.addStyleTag({ content: 'html{height:3000px}' });
        const shots = {};
        for (const scroll of [0, 150]) {
            assert.equal(await page.evaluate(y => { window.scrollTo(0, y); return window.scrollY; }, scroll), scroll);
            shots[scroll] = await page.screenshot({ clip: { x: 0, y: 0, width: page.viewportSize().width, height: 500 } });
        }
        return shots;
    };
    const difference = (a, b) => page.evaluate(async ([left, right]) => {
        const pixels = async data => {
            const image = new Image();
            image.src = 'data:image/png;base64,' + data;
            await image.decode();
            const canvas = new OffscreenCanvas(image.width, image.height).getContext('2d');
            canvas.drawImage(image, 0, 0);
            return canvas.getImageData(0, 0, image.width, image.height).data;
        };
        const [x, y] = [await pixels(left), await pixels(right)];
        let changed = 0;
        for (let i = 0; i < x.length; i += 4) {
            if (Math.max(Math.abs(x[i] - y[i]), Math.abs(x[i + 1] - y[i + 1]), Math.abs(x[i + 2] - y[i + 2])) > 2) ++changed;
        }
        return changed;
    }, [a.toString('base64'), b.toString('base64')]);
    for (const [name, { source, native }] of Object.entries(fixture)) {
        for (const [width, height] of [[1440, 1000], [768, 1024], [390, 844]]) {
            await page.setViewportSize({ width, height });
            const expected = await paint(source);
            const actual = await paint(`<!doctype html><style>${blockLibrary}</style>${native}`);
            for (const scroll of [0, 150]) {
                assert.equal(await difference(expected[scroll], actual[scroll]), 0, `${name} at ${width}px, scrolled ${scroll}px`);
            }
        }
    }
} finally {
    await browser.close();
}
console.log('Fixed background image browser contract passed.');
