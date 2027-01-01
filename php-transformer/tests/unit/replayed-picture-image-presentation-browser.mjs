// An image whose devices load files of their own gets its <picture> back when
// the theme renders it. Nothing but the file may differ from the plain image.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const cases = JSON.parse(execFileSync('php', [new URL('replayed-picture-image-presentation.php', import.meta.url).pathname, '--fixture'], { encoding: 'utf8', maxBuffer: 1 << 26 }));
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
const failures = [];
try {
    for (const width of [1280, 500, 320]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        for (const [name, variants] of Object.entries(cases)) {
            const measured = {};
            for (const [variant, html] of Object.entries(variants)) {
                await page.setContent(html, { waitUntil: 'load' });
                const state = await page.evaluate(() => {
                    const image = document.querySelector('img'), { x, y, width, height } = image.getBoundingClientRect();
                    return { style: Object.fromEntries([...getComputedStyle(image)].map(property => [property, getComputedStyle(image).getPropertyValue(property)])), box: [x, y, width, height].map(Math.round).join(), inPicture: 'PICTURE' === image.parentNode.tagName, file: image.currentSrc.includes('lime') ? 'phone' : 'default' };
                });
                measured[variant] = state;
            }
            const { plain, offered } = measured;
            assert.ok(offered.inPicture && !plain.inPicture, `${name}: the theme puts the picture back`);
            assert.equal(offered.file, width <= 320 ? 'phone' : 'default', `${name} at ${width}: the device loads its file`);
            if (plain.box !== offered.box) failures.push(`${name} at ${width}: box ${plain.box} became ${offered.box}`);
            for (const property in plain.style) {
                if (plain.style[property] !== offered.style[property]) failures.push(`${name} at ${width}: ${property} ${plain.style[property]} became ${offered.style[property]}`);
            }
        }
        await page.close();
    }
} finally {
    await browser.close();
}
assert.deepEqual(failures, [], 'the picture changes only the file');
console.log(`Replayed picture: ${Object.keys(cases).length} image cases look like the plain image at every width.`);
