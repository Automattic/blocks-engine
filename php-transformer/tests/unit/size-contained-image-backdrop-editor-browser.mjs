import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

// A hero whose photo is an image-only backdrop layer behind a content card.
// The backdrop's inner media box is a size container (`container-type:size`):
// its block size ignores its content. Taken into editor flow, that box must
// still grow around the photo, or the photo overflows a zero-height box and
// the card stacked after it covers the photo's center, so the owner cannot
// select or replace it.
const root = new URL('../..', import.meta.url).pathname;
const html = `<style>
@media(min-width:700px){.data-blocks-engine-capture-mobile-document{display:none!important}}
@media(max-width:699px){.data-blocks-engine-capture-desktop-document{display:none!important}}
.hero{position:relative;display:grid;grid-template-rows:1fr;grid-template-columns:minmax(0,1fr)}
.backdrop{position:absolute;inset:0;display:grid;grid-template-rows:1fr;grid-template-columns:1fr;overflow:clip}
.media{grid-area:1/1/2/2;position:relative;width:100%;height:100%;overflow:clip;container-type:size}
.media img{width:100%;height:100%;object-fit:cover}
.content{position:relative;pointer-events:none;display:grid;min-height:600px}
.card{pointer-events:auto;align-self:center;justify-self:center;width:60%;padding:120px 40px;background:#e3f1d9}
</style><main>${['desktop', 'mobile'].map(device => `<div class="data-blocks-engine-capture-${device}-document" data-blocks-engine-capture-device-document="${device}" data-blocks-engine-capture-document-scope><section class="hero"><div class="backdrop"><div class="media"><img src="/${device}.svg" width="1600" height="900" alt="${device} photo"></div></div><div class="content"><div class="card"><h2>${device} welcome</h2><p>${device} introduction text for the visit.</p></div></div></section></div>`).join('')}</main>`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8' }));
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
const markup = result.serialized_blocks.replaceAll('src="/', 'src="https://fixture.test/');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    await page.route('**/*', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900"><rect width="1600" height="900"/></svg>' }));
    for (const width of [1280, 390]) {
        const current = width === 1280 ? 'desktop' : 'mobile';
        await page.setViewportSize({ width, height: 900 });

        // Published page: the card still paints over the photo's center.
        await page.setContent(`<style>${css}</style>${markup}`);
        const photo = page.getByAltText(`${current} photo`);
        const card = page.getByRole('heading', { name: `${current} welcome` });
        const front = await photo.boundingBox();
        assert.ok(front && front.height > 0, 'the published photo fills the hero');
        const covering = await page.evaluate(({ x, y }) => document.elementFromPoint(x, y)?.closest('h2, p, .wp-block-group')?.textContent ?? '', { x: front.x + front.width / 2, y: front.y + front.height / 2 });
        assert.match(covering, new RegExp(`${current} (welcome|introduction)`), 'front-end layering is unchanged: the card covers the photo');

        // Editor canvas: the photo block is clickable and the card stays editable.
        await page.setContent(`<style>${css}</style><div class="editor-styles-wrapper">${markup}</div>`);
        const figure = page.locator('figure.wp-block-image').filter({ has: page.getByAltText(`${current} photo`) });
        const box = await figure.boundingBox();
        assert.ok(box && box.height > 0, 'the editor photo block has a box');
        await figure.click({ timeout: 2000 });
        const host = await figure.evaluate(node => node.parentElement.getBoundingClientRect().height);
        assert.ok(host >= box.height - 1, `the size-contained media box grows around the photo in the editor (${host} < ${box.height})`);
        await card.click({ timeout: 2000 });
    }
    console.log('size-contained image backdrop editor selection passed');
} finally {
    await browser.close();
}
