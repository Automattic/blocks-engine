// A list card whose whole box is one link (a direct-child image, a heading, a
// text-only summary div and a "Read more" row) lowers to a native group whose
// heading link is stretched over the card, not to a layout shell around the
// source anchor. The whole card must stay clickable and paint like the source,
// link colour and decoration included, at desktop and phone widths.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
const pixel = color => `data:image/svg+xml,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="16" height="9"><rect width="16" height="9" fill="${color}"/></svg>`)}`;
// The author's link rule styles the source card box and every other link,
// and the heading inside the card sets its own weight. The projected rule
// reaches the carrier link too, which must not restyle the heading text.
const style = 'body{margin:0;font:16px/1.4 Arial,sans-serif}a{font-weight:400;letter-spacing:.01em;text-transform:none}'
    + '.list{display:grid;grid-template-columns:repeat(3,1fr);gap:24px;padding:24px}'
    + '@media (max-width:600px){.list{grid-template-columns:1fr}}'
    + '.card{display:flex;flex-direction:column;color:#1a3d7c;text-decoration:none;background:#f4f4f4}'
    + '.card img.media{width:100%;aspect-ratio:16/9;object-fit:cover;display:block}'
    + '.card .body{padding:16px}.card h4{margin:0 0 8px;font-size:20px;font-weight:600;letter-spacing:.03em;text-transform:uppercase}'
    + '.more{display:flex;align-items:center;gap:6px;margin-top:12px;font-weight:700}.more img{width:12px;height:12px}';
const card = (slug, title, color) => `<div class="item"><a class="card" href="/news/${slug}/"><img class="media" src="${pixel(color)}" alt="">`
    + `<div class="body"><h4>${title}</h4><div>${title} summary line.</div><div class="more"><div>Read more</div><img src="${pixel('#000')}" alt=""></div></div></a></div>`;
const markup = `<main><div class="list">${card('alpha', 'Alpha', '#c33')}${card('beta', 'Beta', '#3c3')}${card('gamma', 'Gamma', '#33c')}</div><p><a href="/news/">All news</a></p></main>`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: `<style>${style}</style>${markup}`, encoding: 'utf8' }));
const frontEndCss = result.assets.filter(asset => asset.kind === 'css' && asset.stylesheet_target !== 'editor').map(asset => asset.content).join('\n');
assert.doesNotMatch(result.serialized_blocks, /wp:custom\/layout-shell/, 'the card lowers to core blocks');
assert.equal((result.serialized_blocks.match(/blocks-engine-stretched-link-carrier[^>]*><a href="\/news\/[a-z]+\/">/g) || []).length, 3, 'each card heading carries its destination');

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    for (const width of [1440, 390]) {
        const page = await browser.newPage({ viewport: { width, height: 1400 } });
        // Where a click on each region of each card lands, and how the title link paints.
        const probe = () => page.evaluate(() => [...document.querySelectorAll('.item')].map(item => {
            const box = item.getBoundingClientRect();
            const title = [...item.querySelectorAll('h4, h4 *')].pop();
            const points = { image: [0.5, 0.15], summary: [0.5, 0.75], more: [0.1, 0.92], corner: [0.98, 0.98] };
            const hits = Object.fromEntries(Object.entries(points).map(([name, [x, y]]) => [name, document.elementFromPoint(box.x + box.width * x, box.y + box.height * y)?.closest('a')?.getAttribute('href')]));
            const paint = getComputedStyle(title);
            return { box: [box.x, box.y, box.width, box.height], hits, color: paint.color, decoration: paint.textDecorationLine };
        }));
        const shot = () => page.locator('.list').screenshot();
        await page.setContent(`<style>${style}</style>${markup}`);
        const source = await probe();
        const sourcePaint = await shot();
        await page.setContent(`<style>${frontEndCss}</style>${result.serialized_blocks}`);
        const imported = await probe();
        const importPaint = await shot();
        assert.equal(imported.length, 3);
        imported.forEach((card, index) => {
            const href = `/news/${['alpha', 'beta', 'gamma'][index]}/`;
            for (const [region, hit] of Object.entries(card.hits)) assert.equal(hit, href, `${width}px card ${index} ${region} clicks through`);
            assert.deepEqual(card.hits, source[index].hits, `${width}px card ${index} hit regions match the source`);
            card.box.forEach((value, axis) => assert.ok(Math.abs(value - source[index].box[axis]) <= 1, `${width}px card ${index} box: ${card.box} vs ${source[index].box}`));
            assert.equal(card.color, source[index].color, `${width}px title link colour`);
            assert.equal(card.decoration, source[index].decoration, `${width}px title link decoration`);
        });
        assert.ok(sourcePaint.equals(importPaint), `${width}px list paints like the source`);
        await page.close();
    }
    console.log('stretched media card click browser: 1440/390 passed');
} finally {
    await browser.close();
}
