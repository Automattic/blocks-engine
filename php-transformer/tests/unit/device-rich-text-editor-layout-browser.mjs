// A device run inside a paragraph's rich text (a span holding one device's
// wording) is not a device island: the paragraph is selectable either way.
// The editor exposes captured device islands as blocks so each stays
// editable, but exposing a run inside rich text turned it into a block line,
// grew the paragraph past its source box, and laid it over the next
// absolutely positioned layer, which then took the owner's click. The group
// holding the paragraph was also forced out of its absolute position.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const root = new URL('../..', import.meta.url).pathname;
const html = `<!DOCTYPE html><html><head><style>
@media(min-width:768px){.data-blocks-engine-capture-mobile-only{display:none!important}}
@media(max-width:767px){.data-blocks-engine-capture-desktop-only{display:none!important}}
body{margin:0}
.stage{position:relative;width:600px;height:160px}
.layer{position:absolute;left:0;width:600px}
.intro{top:0}
.detail{top:40px}
.stage p{margin:0;font:20px/30px sans-serif;white-space:nowrap}
</style></head><body><main><div class="stage"><div class="layer intro"><p>Visit the studio <span class="data-blocks-engine-capture-desktop-only">on any weekday morning.</span><span class="data-blocks-engine-capture-mobile-only">on weekdays.</span></p></div><div class="layer detail"><p>Bring a friend along.</p></div></div></main></body></html>`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
const markup = result.serialized_blocks;
assert.match(markup, /<mark[^>]*data-blocks-engine-capture-mobile-only/, 'the device run stays inside the paragraph rich text');

// The editor renders each RichText as a contenteditable element.
const editor = `<style>${css}</style><div class="editor-styles-wrapper">${markup}</div><script>document.querySelectorAll('.editor-styles-wrapper p').forEach(p => p.setAttribute('contenteditable', 'true'))</script>`;
const measure = () => [...document.querySelectorAll('p')].map((p) => {
    const box = p.getBoundingClientRect();
    const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
    const layer = p.parentElement;
    return { text: p.textContent, top: box.top, height: box.height, hit: !!hit && p.contains(hit), layer: getComputedStyle(layer).position, mobile: [...p.querySelectorAll('.data-blocks-engine-capture-mobile-only')].map(run => getComputedStyle(run).display) };
});
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.setContent(`<style>${css}</style>${markup}`);
    const front = await page.evaluate(measure);
    await page.setContent(editor);
    const canvas = await page.evaluate(measure);
    assert.equal(canvas.length, 2);
    for (let i = 0; i < 2; i++) {
        assert.equal(canvas[i].height, front[i].height, `"${canvas[i].text}" keeps its front-end line count in the editor`);
        assert.equal(canvas[i].top, front[i].top, `"${canvas[i].text}" keeps its front-end position in the editor`);
        assert.equal(canvas[i].layer, front[i].layer, 'the layer holding the paragraph keeps its position scheme');
        assert.ok(canvas[i].hit, `a click on "${canvas[i].text}" reaches its paragraph in the editor`);
    }
    assert.deepEqual(canvas[0].mobile, ['none'], 'the other device wording stays hidden inside the rich text, as on the front end');
    console.log('device rich text editor layout passed');
} finally {
    await browser.close();
}
