// A text-only <span id> becomes the paragraph's own anchor: the paragraph is
// the span and carries its classes. The boxless inline layout carrier resets
// padding and border with !important, so on this paragraph they erased the
// span's own pill padding and border. Its background then hugged the text and
// the pill disappeared. A span lowered onto the paragraph keeps its own box.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
const source = '<style>*{margin:0;padding:0;box-sizing:border-box}.row{display:flex;align-items:center;justify-content:space-between;width:320px;font:12px/16px sans-serif}'
    + '.pill{background:rgb(4 120 87);color:#fff;padding:4px 10px;border:1px solid rgb(52 211 153);border-radius:9999px}</style>'
    + '<main><div class="row"><span class="title">Overview</span><span id="term" class="pill">Term 1</span></div></main>';
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: source, encoding: 'utf8' }));
const css = result.assets.filter(asset => asset.kind === 'css' && asset.stylesheet_target !== 'editor').map(asset => asset.content).join('\n');
assert.match(result.serialized_blocks, /<p id="term" class="blocks-engine-inline-layout-carrier blocks-engine-addressable-inline-text pill">/, 'the span id moves onto its paragraph');

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 390, height: 600 } });
    const pill = () => page.locator('#term').evaluate((node) => {
        const style = getComputedStyle(node);
        const rect = node.getBoundingClientRect();
        return { width: rect.width, height: rect.height, padding: style.padding, border: style.borderTopWidth, background: style.backgroundColor };
    });
    await page.setContent(source);
    const expected = await pill();
    await page.setContent(`<style>${css}</style>${result.serialized_blocks}`);
    const imported = await pill();
    console.log(JSON.stringify({ source: expected, imported }));
    assert.equal(expected.padding, '4px 10px');
    assert.deepEqual(imported, expected, 'the paragraph keeps the span\'s padded, bordered pill');
    console.log('addressable inline carrier box browser passed');
} finally {
    await browser.close();
}
