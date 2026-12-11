import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const root = new URL('../..', import.meta.url).pathname;
const html = `<style>@media(min-width:1024px){.data-blocks-engine-capture-mobile-only{display:none!important}}@media(max-width:1023px){.data-blocks-engine-capture-desktop-only{display:none!important}}.grid{display:grid;grid-template-rows:60px 30px}.grid>*{grid-area:1/1}.clip{position:relative;height:30px;overflow:clip}.media{position:absolute;inset:0}.stack{position:relative;height:60px;aspect-ratio:4/3}.host{display:block;position:absolute;inset:0;width:80px;height:60px}.host img{position:absolute;width:100%;height:100%}</style><main><div class="grid"><div class="clip"><div class="media"><div class="stack"><div class="host data-blocks-engine-capture-desktop-only"><img src="/desktop.svg" width="80" height="60" alt="Desktop"></div><div class="host data-blocks-engine-capture-mobile-only"><img src="/mobile.svg" width="80" height="60" alt="Mobile"></div></div></div></div><h2>Following content</h2></div></main>`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8' }));
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
const layeredDocument = `<style>
@media(min-width:700px){.data-blocks-engine-capture-mobile-document{display:none!important}}
@media(max-width:699px){.data-blocks-engine-capture-desktop-document{display:none!important}}
.hero{position:relative;min-height:200px}
.backdrop{position:absolute;inset:0;overflow:hidden}
.fixed-backdrop{--image-position:fixed;position:var(--image-position);width:100%;height:100%;top:0;z-index:-1}
.media{position:relative;height:100%}
.media img{position:absolute;top:0;width:100%;height:100%;object-fit:cover}
.foreground{position:relative;min-height:200px;background:#f5f5f5}
</style><main>${['desktop', 'mobile'].map(device => `<div class="data-blocks-engine-capture-${device}-document" data-blocks-engine-capture-device-document="${device}" data-blocks-engine-capture-document-scope><div class="fixed-backdrop"><div class="backdrop"><div class="media"><img src="/wide-${device}.svg" width="80" height="60" alt="${device} background"></div></div></div><section class="hero"><div class="backdrop"><div class="tint"></div><div class="media"><img src="/${device}.svg" width="80" height="60" alt="${device} landscape"></div></div><div class="foreground"><h2>${device} trail guide</h2></div></section></div>`).join('')}</main>`;
const layered = JSON.parse(execFileSync('php', ['-r', code, root], { input: layeredDocument, encoding: 'utf8' }));
const layeredCss = layered.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    const markup = result.serialized_blocks.replaceAll('src="/', 'src="https://fixture.test/');
    await page.route('**/*', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="60"><rect width="80" height="60"/></svg>' }));
    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });
        await page.setContent(`<style>${css}</style>${markup}`);
        assert.deepEqual(await page.locator('img').evaluateAll(nodes => nodes.map(node => !node.getClientRects().length)),
            width === 1440 ? [false, true] : [true, false], 'front-end device visibility is unchanged');
        await page.setContent(`<style>${css}</style><div class="editor-styles-wrapper">${markup}</div>`);
        const figures = page.locator('figure.wp-block-image');
        assert.equal(await figures.count(), 2);
        for (let i = 0; i < 2; i++) await figures.nth(i).click({ timeout: 2000 });
        await page.locator('h2').click({ timeout: 2000 });
        const imageBottom = await figures.evaluateAll(nodes => Math.max(...nodes.map(node => node.getBoundingClientRect().bottom)));
        const headingTop = await page.locator('h2').evaluate(node => node.getBoundingClientRect().top);
        assert.ok(headingTop >= imageBottom, 'captured grid tracks expand around both editable variants');
    }
    const layeredMarkup = layered.serialized_blocks.replaceAll('src="/', 'src="https://fixture.test/');
    for (const width of [1280, 390]) {
        await page.setViewportSize({ width, height: 900 });
        await page.setContent(`<style>${layeredCss}</style>${layeredMarkup}`);
        const current = width === 1280 ? 'desktop' : 'mobile';
        const other = width === 1280 ? 'mobile' : 'desktop';
        assert.equal(await page.getByAltText(`${current} landscape`).isVisible(), true);
        assert.equal(await page.getByAltText(`${other} landscape`).isVisible(), false);
        assert.equal(await page.locator('.hero .backdrop').filter({ visible: true }).evaluate(el => getComputedStyle(el).position), 'absolute');
        assert.equal(await page.locator('.fixed-backdrop').filter({ visible: true }).evaluate(el => getComputedStyle(el).position), 'fixed');

        await page.setContent(`<style>${layeredCss}</style><div class="editor-styles-wrapper">${layeredMarkup}</div>`);
        assert.equal(await page.getByAltText(`${other} landscape`).isVisible(), false, 'the editor preserves the current device document gate');
        assert.equal(await page.getByRole('heading', { name: `${other} trail guide` }).isVisible(), false);
        await page.locator('figure.wp-block-image').filter({ has: page.getByAltText(`${current} background`) }).click({ timeout: 2000 });
        await page.locator('figure.wp-block-image').filter({ has: page.getByAltText(`${current} landscape`) }).click({ timeout: 2000 });
        await page.getByRole('heading', { name: `${current} trail guide` }).click({ timeout: 2000 });
    }
    console.log('device image editor selection passed');
} finally {
    await browser.close();
}
