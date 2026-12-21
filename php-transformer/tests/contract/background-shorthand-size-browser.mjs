import { launchHeadlessChrome } from '../Support/headless-chrome.mjs';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./background-shorthand-size.php', import.meta.url)), '--browser'], { encoding: 'utf8' }));
const browser = await launchHeadlessChrome(chromium);
try {
    const page = await browser.newPage();
    // A square photo in a 350x360 tile: its intrinsic ratio must not size the paint.
    await page.route('**/tile.jpg', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="1000" height="1000"/>' }));
    await page.setViewportSize({ width: 390, height: 900 });
    const boxes = {};
    for (const role of ['source', 'native']) {
        await page.setContent('<base href="https://example.test/">' + fixture[role].replace(/\{\{wordpress-site-plan:asset:[^}]+\}\}/g, 'media/tile.jpg').replace(/(src=")website\//g, '$1'));
        await page.locator('img').evaluateAll(images => Promise.all(images.map(image => image.decode())));
        boxes[role] = await page.evaluate(() => {
            const rect = element => { const box = element.getBoundingClientRect(); return { x: box.x, y: box.y, width: box.width, height: box.height }; };
            const tile = document.querySelector('.tile');
            const image = tile.querySelector('img');
            return { tile: rect(tile), paint: image ? rect(image) : rect(tile) };
        });
    }
    assert.deepEqual(boxes.source.paint, { x: 20, y: 0, width: 350, height: 360 });
    assert.deepEqual(boxes.native.tile, boxes.source.tile, 'the tile keeps its stylesheet box');
    assert.deepEqual(boxes.native.paint, boxes.source.paint, 'the photo paints the whole tile');
} finally {
    await browser.close();
}
console.log('Background shorthand size browser contract passed.');
