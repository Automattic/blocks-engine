import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const blockLibrary = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const transform = `require 'vendor/autoload.php'; $r = (new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN), array())->toArray(); $css = ''; foreach ($r['assets'] ?? array() as $a) { if ('css' === ($a['kind'] ?? '')) { $css .= "\\n" . $a['content']; } } echo json_encode(array('blocks' => $r['serialized_blocks'], 'css' => $css));`;

// A background-image card sized by a fixed `height` that a media query
// changes must keep the author's height at every breakpoint: the cover may
// not freeze the base height as an inline min-height.
const source = `<!doctype html><html><head><style>body{margin:0}.cards{display:grid;grid-template-columns:1fr 1fr;gap:16px}.card{height:400px;background-image:url(https://example.test/card.jpg);background-size:cover;display:flex;flex-direction:column;justify-content:flex-end}@media (max-width:767px){.cards{grid-template-columns:1fr}.card{height:300px}}</style></head><body><div class="cards"><div class="card"><h3>First person</h3></div><div class="card"><h3>Second person</h3></div></div></body></html>`;
const result = JSON.parse(execFileSync('php', ['-r', transform], {input: source, encoding: 'utf8'}));
assert.ok(result.blocks.includes('<!-- wp:cover'), 'the card becomes a cover');

const browser = await chromium.launch({headless: true});
try {
    for (const width of [390, 768, 1440]) {
        const page = await browser.newPage({viewport: {width, height: 900}});
        await page.route('https://example.test/**', route => route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>'}));
        const measure = () => page.evaluate(() => [...document.querySelectorAll('.card')].map(card => Math.round(card.getBoundingClientRect().height)));
        await page.setContent(source);
        const expected = await measure();
        // WordPress prints block styles before the theme's generated CSS.
        await page.setContent(`<style>body{margin:0}${blockLibrary}</style><style>${result.css}</style>${result.blocks}`);
        const actual = await measure();
        console.log(JSON.stringify({width, expected, actual}));
        assert.deepEqual(actual, expected, `cards keep the source height at ${width}px`);
        await page.close();
    }
} finally {
    await browser.close();
}
