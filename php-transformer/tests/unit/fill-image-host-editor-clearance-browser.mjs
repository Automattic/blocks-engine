import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const root = new URL('../..', import.meta.url).pathname;
// A fixed-height hero: an absolutely placed cover image, a shade, and a
// full-height foreground. The editor puts the cover image in flow so it can be
// selected; the hero must then grow around its foreground, or that foreground
// spills over the next section and covers its images.
const html = `<style>.hero{position:relative;height:80vh;min-height:480px}.cover{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}.shade{position:absolute;inset:0;background:#0006}.content{position:relative;z-index:10;display:flex;height:100%;flex-direction:column;align-items:center;justify-content:center}.grid{display:grid;grid-template-columns:repeat(3,1fr);gap:24px}.grid img{width:100%;aspect-ratio:1/1;object-fit:cover}</style><main><section class="hero"><img class="cover" src="/hero.svg" alt="Hero"><div class="shade"></div><div class="content"><h1>Little Fern Cafe</h1><p>Your slow, green corner of Fitzroy.</p></div></section><section class="favourites"><h2>Local favourites</h2><div class="grid"><img src="/a.svg" alt="A"><img src="/b.svg" alt="B"><img src="/c.svg" alt="C"></div></section></main>`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-d', 'error_reporting=E_ALL&~E_DEPRECATED', '-r', code, root], { input: html, encoding: 'utf8' }));
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
const markup = result.serialized_blocks.replaceAll('src="/', 'src="https://fixture.test/');
const box = node => { const { top, bottom, height } = node.getBoundingClientRect(); return { top, bottom, height }; };
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    await page.route('**/*', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="320" height="180"><rect width="320" height="180"/></svg>' }));
    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });
        await page.setContent(`<style>${css}</style>${markup}`);
        await page.locator('img').evaluateAll(images => Promise.all(images.map(image => image.decode())));
        assert.equal(await page.locator('.hero > figure').evaluate(node => getComputedStyle(node).position), 'absolute',
            'front-end cover image keeps its source layer');
        assert.equal(await page.locator('.hero').evaluate(node => node.getBoundingClientRect().height), 720,
            'front-end hero keeps its fixed height');
        await page.setContent(`<style>${css}</style><div class="editor-styles-wrapper">${markup}</div>`);
        await page.locator('img').evaluateAll(images => Promise.all(images.map(image => image.decode())));
        const hero = await page.locator('.hero').evaluate(box);
        const content = await page.locator('.content').evaluate(box);
        const favourites = await page.locator('.favourites').evaluate(box);
        assert.ok(content.bottom <= hero.bottom + 0.5, `editor hero contains its foreground (${content.bottom} > ${hero.bottom}) at ${width}`);
        assert.ok(favourites.top >= content.bottom - 0.5, `following section starts below the hero foreground at ${width}`);
        const figures = page.locator('.favourites figure.wp-block-image');
        assert.equal(await figures.count(), 3);
        for (let i = 0; i < 3; i++) {
            await figures.nth(i).evaluate(node => node.addEventListener('click', () => { node.dataset.clicked = 'true'; }));
            await figures.nth(i).click({ timeout: 2000 });
            assert.equal(await figures.nth(i).getAttribute('data-clicked'), 'true', `following image ${i} receives its click at ${width}`);
        }
        const cover = page.locator('.hero > figure');
        await cover.evaluate(node => node.addEventListener('click', () => { node.dataset.clicked = 'true'; }));
        await cover.click({ timeout: 2000 });
        assert.equal(await cover.getAttribute('data-clicked'), 'true', `cover image stays selectable at ${width}`);
        await page.locator('h1').click({ timeout: 2000 });
    }
    console.log('fill image host editor clearance passed');
} finally {
    await browser.close();
}
