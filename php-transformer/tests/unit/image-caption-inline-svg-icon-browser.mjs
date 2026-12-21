// A core/image caption keeps its inline SVG icon and the flex layout its
// author rules give the icon and the label, at desktop and phone widths.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./image-caption-inline-svg-icon-fixture.php', import.meta.url))], {encoding: 'utf8', maxBuffer: 1 << 26}));
const core = process.env.BLOCK_LIBRARY_CSS
    ? readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8')
    : await (await fetch('https://unpkg.com/@wordpress/block-library/build-style/style.css')).text();
const browser = await chromium.launch({headless: true});
try {
    for (const width of [1440, 390]) {
        const page = await browser.newPage({viewport: {width, height: 900}});
        await page.route('https://picsum.photos/**', route => route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="500"/>'}));
        const measure = () => page.evaluate(() => {
            const caption = document.querySelector('figcaption');
            const origin = caption.getBoundingClientRect();
            const box = (element) => {
                const rect = element.getBoundingClientRect();
                return [Math.round(rect.left - origin.left), Math.round(rect.top - origin.top), Math.round(rect.width), Math.round(rect.height)];
            };
            const icon = caption.querySelector('svg, img');
            const small = caption.querySelector('small');
            return {
                caption: [Math.round(origin.width), Math.round(origin.height)],
                icon: icon ? box(icon) : null,
                label: box(caption.querySelector('span')),
                small: [...box(small), getComputedStyle(small).fontSize, getComputedStyle(small).display],
                text: caption.innerText,
            };
        });
        await page.setContent(fixture.source);
        const source = await measure();
        await page.setContent(`<!doctype html><style>${core}</style><style>${fixture.css}</style>${fixture.candidate}`);
        const candidate = await measure();
        console.log(JSON.stringify({width, source, candidate}));
        assert.deepEqual(candidate, source, `caption icon and label render as in the source at ${width}px`);
        await page.close();
    }
} finally {
    await browser.close();
}
