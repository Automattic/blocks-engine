import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const blockLibrary = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const transform = `require 'vendor/autoload.php'; $r = (new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN), array())->toArray(); $css = ''; foreach ($r['assets'] ?? array() as $a) { if ('css' === ($a['kind'] ?? '')) { $css .= "\\n" . $a['content']; } } echo json_encode(array('blocks' => $r['serialized_blocks'], 'css' => $css));`;
const text = '<div class="text"><h2>Title</h2><p>Some words that wrap in the column.</p></div>';
const media = '<div class="media"><img src="https://example.test/a.svg" alt=""></div>';
const browser = await chromium.launch({headless: true});
try {
    // The text starts and ends where it does in the source: core's own 8%
    // content padding never adds to the padding the source column has.
    for (const [name, css, row, dir] of [
        ['media right', '', text + media, 'ltr'],
        ['media left', '', media + text, 'ltr'],
        ['own padding', '.text{padding:10px 20px}', media + text, 'ltr'],
        ['own padding by child rule', '.row>.text{padding:10px 20px}', media + text, 'ltr'],
        ['right to left', '.text{padding:10px 20px 10px 40px}', text + media, 'rtl'],
    ]) {
        const source = `<!doctype html><html dir="${dir}"><head><style>body{margin:0}h2,p{margin:0}img{width:100%}.row{display:grid;grid-template-columns:1fr 1fr;width:800px}${css}</style></head><body><section><div class="row">${row}</div></section></body></html>`;
        const result = JSON.parse(execFileSync('php', ['-r', transform], {input: source, encoding: 'utf8'}));
        const page = await browser.newPage({viewport: {width: 1000, height: 800}});
        await page.route('https://example.test/**', route => route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>'}));
        const measure = () => page.evaluate(() => {
            const {x, width} = document.querySelector('p').getBoundingClientRect();
            return {x, width};
        });
        await page.setContent(source);
        const expected = await measure();
        // WordPress prints block styles before the theme's CSS, and the editor
        // scopes the theme's CSS to its canvas wrapper.
        for (const [context, themeCss] of [['front end', result.css], ['editor', `.editor-styles-wrapper{${result.css}}`]]) {
            await page.setContent(`<!doctype html><html dir="${dir}"><style>body{margin:0}${blockLibrary}</style><style>${themeCss}</style><body${'editor' === context ? ' class="editor-styles-wrapper"' : ''}>${result.blocks}</body></html>`);
            assert.deepEqual(await measure(), expected, `${name}, ${context}: the text keeps its source place and width`);
        }
        await page.close();
    }
} finally {
    await browser.close();
}
console.log('media-text source padding browser ok');
