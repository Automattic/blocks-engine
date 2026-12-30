// A scroll-effect backdrop is often taller than its section and pulled up by a
// negative margin, clipped by its layer. The editor gives an image backdrop its
// own place in flow without clipping, so the margin must not carry it over the
// section before it, where its image would take every click. The image can carry
// such a margin too: when the section holds one image per device, the editor
// shows them all, and the margin would lay each one over the image before it.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const root = new URL('../..', import.meta.url).pathname;
const html = `<style>
@media(min-width:700px){.data-blocks-engine-capture-mobile-document{display:none!important}}
@media(max-width:699px){.data-blocks-engine-capture-desktop-document{display:none!important}}
.photo{margin:0}.photo img{display:block;width:320px;height:300px}
.band{position:relative;min-height:200px}
.backdrop{position:absolute;inset:0;overflow:clip}
.media{height:calc(100% + 200vh);margin-top:-100vh}
.media img{position:sticky;top:0;display:block;width:100%;height:100vh;object-fit:cover}
.tall{--section-height:2400px;min-height:var(--section-height)}
.tall .media img{margin-bottom:calc(100vh - max(100vh,var(--section-height)))}
.text{position:relative}
</style><main>${['desktop', 'mobile'].map(device => `<div class="data-blocks-engine-capture-${device}-document" data-blocks-engine-capture-device-document="${device}" data-blocks-engine-capture-document-scope><section class="intro"><figure class="photo"><img src="/first-${device}.svg" width="320" height="300" alt="${device} first photo"></figure></section><section class="band"><div class="backdrop"><div class="tint"></div><div class="media"><img src="/${device}.svg" width="80" height="60" alt="${device} backdrop"></div></div><div class="text"><h2>${device} trail guide</h2></div></section><section class="band tall"><div class="backdrop"><div class="tint"></div><div class="media"><img data-blocks-engine-capture-device-only="mobile" src="/tall-phone.svg" width="80" height="60" alt="${device} phone image"><img data-blocks-engine-capture-device-hide="mobile" src="/tall.svg" width="80" height="60" alt="${device} wide image"></div></div><div class="text"><h2>${device} opening hours</h2></div></section></div>`).join('')}</main>`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8' }));
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    const markup = result.serialized_blocks.replaceAll('src="/', 'src="https://fixture.test/');
    await page.route('**/*', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="60"><rect width="80" height="60"/></svg>' }));
    for (const width of [1280, 390]) {
        const current = width === 1280 ? 'desktop' : 'mobile';
        await page.setViewportSize({ width, height: 800 });
        await page.setContent(`<style>${css}</style>${markup}`);
        assert.equal(await page.locator('.media').filter({ has: page.getByAltText(`${current} backdrop`) }).evaluate(node => getComputedStyle(node).marginTop), '-800px', 'the front end keeps the scroll-effect margin');

        await page.setContent(`<style>${css}</style><div class="editor-styles-wrapper">${markup}</div>`);
        const image = name => page.locator('figure.wp-block-image').filter({ has: page.getByAltText(`${current} ${name}`) });
        await image('first photo').click({ timeout: 2000 });
        await image('backdrop').click({ timeout: 2000 });
        await page.getByRole('heading', { name: `${current} trail guide` }).click({ timeout: 2000 });
        for (const name of ['phone image', 'wide image']) await image(name).click({ timeout: 2000 });
        await page.getByRole('heading', { name: `${current} opening hours` }).click({ timeout: 2000 });
        const above = await image('backdrop').evaluate(node => node.closest('.band').getBoundingClientRect().top - node.getBoundingClientRect().top);
        assert.ok(above <= 0, `the backdrop starts inside its own section (${above}px above it)`);
    }
    console.log('image backdrop parallax margin passed');
} finally {
    await browser.close();
}
