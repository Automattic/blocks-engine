import { launchHeadlessChrome } from '../Support/headless-chrome.mjs';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const blockLibrary = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./ratio-box-background-tile.php', import.meta.url)), '--browser'], { encoding: 'utf8' }));
const browser = await launchHeadlessChrome(chromium);
try {
    const page = await browser.newPage();
    // A 16:9 photo: its own ratio matches none of the boxes.
    await page.route('**/photo.png', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900"/>' }));
    const measure = () => page.evaluate(() => Object.fromEntries([...document.querySelectorAll('.square,.wide,.half,.linked,.framed,.captioned')].map(tile => {
        const size = element => { const box = element.getBoundingClientRect(); return [Math.round(box.width), Math.round(box.height)]; };
        const image = tile.querySelector('img');
        const link = tile.querySelector('a');
        const box = tile.getBoundingClientRect();
        const hit = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);
        return [['square', 'wide', 'half', 'linked', 'framed', 'captioned'].find(name => tile.classList.contains(name)), {
            tile: size(tile), paint: image ? size(image) : size(tile), link: link && size(link), href: hit?.closest('a')?.getAttribute('href') ?? null,
        }];
    })));
    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 2400 });
        await page.setContent('<base href="https://example.test/">' + fixture.source);
        const source = await measure();
        assert.deepEqual(source.square.tile, [280, 280]);
        assert.deepEqual(source.wide.tile, [280, 210]);
        // WordPress prints block styles before the theme's generated CSS.
        const styles = `<base href="https://example.test/"><style>${blockLibrary}</style>`;
        await page.setContent(styles + fixture.native);
        await page.locator('img').evaluateAll(images => Promise.all(images.map(image => image.decode())));
        assert.deepEqual(await measure(), source, `front end at ${width}px`);

        // The canvas writes these inline on an image without saved dimensions.
        await page.setContent(`${styles}<div class="editor-styles-wrapper">${fixture.native}</div>`);
        await page.locator('img').evaluateAll(images => Promise.all(images.map(image => {
            if (image.closest('figure')) image.style.height = 'auto';
            if (image.closest('a')) image.closest('a').style.display = 'inline';
            return image.decode();
        })));
        assert.deepEqual(await measure(), source, `editor canvas at ${width}px`);
    }
} finally {
    await browser.close();
}
console.log('Ratio box background tile browser contract passed.');
