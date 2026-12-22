import { launchHeadlessChrome } from '../Support/headless-chrome.mjs';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./background-image-rounded-host.php', import.meta.url)), '--browser'], { encoding: 'utf8' }));
const browser = await launchHeadlessChrome(chromium);
try {
    const page = await browser.newPage({ viewport: { width: 400, height: 400 } });
    // A solid red photo without a network dependency.
    await page.route('**/face.jpg', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="300" height="300"><rect width="300" height="300" fill="#f00"/></svg>' }));
    for (const role of ['source', 'native']) {
        await page.setContent('<base href="https://example.test/"><style>body{margin:0;background:#fff}</style>' + fixture[role].replace(/\{\{wordpress-site-plan:asset:[^}]+\}\}/g, 'face.jpg'));
        await page.locator('img').evaluateAll(images => Promise.all(images.map(image => image.decode())));
        await page.evaluate(() => document.fonts.ready);
        // The source box is `.avatar`; the native one is the image figure it became.
        const box = await page.locator('source' === role ? '.avatar' : 'figure.wp-block-image').boundingBox();
        assert.equal(Math.round(box.width), 200, `${role}: host width`);
        assert.equal(Math.round(box.height), 200, `${role}: host height`);
        const shot = await page.screenshot({ clip: { x: box.x, y: box.y, width: 200, height: 200 } });
        const pixels = await page.evaluate(async bytes => {
            const bitmap = await createImageBitmap(new Blob([new Uint8Array(bytes)], { type: 'image/png' }));
            const canvas = new OffscreenCanvas(bitmap.width, bitmap.height);
            const context = canvas.getContext('2d');
            context.drawImage(bitmap, 0, 0);
            const at = (x, y) => Array.from(context.getImageData(x, y, 1, 1).data.slice(0, 3));
            return { corner: at(8, 8), centre: at(100, 100) };
        }, [...shot]);
        assert.deepEqual(pixels.centre, [255, 0, 0], `${role}: the photo paints the centre`);
        assert.deepEqual(pixels.corner, [255, 255, 255], `${role}: the round host clips the photo's corner`);
    }
} finally {
    await browser.close();
}
console.log('Rounded background image host browser contract passed.');
