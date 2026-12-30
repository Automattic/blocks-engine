import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
// A content-box row whose max-width is a custom property and whose padding
// comes from another rule. The source row is 900px of content plus 16px of
// padding on each side; core's `.wp-block-group{box-sizing:border-box}` must
// not fold that padding into the 900px.
const html = readFileSync(new URL('../fixtures/content-box-custom-property-size.html', import.meta.url), 'utf8');
const result = JSON.parse(execFileSync('php', ['-r', php, root, html], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const core = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 600 } });
    const measure = () => page.evaluate(() => {
        const text = label => {
            const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
            let node;
            while ((node = walker.nextNode()) && node.textContent.trim() !== label);
            const range = document.createRange();
            range.selectNodeContents(node);
            const r = range.getBoundingClientRect();
            return [Math.round(r.left), Math.round(r.right)];
        };
        return { brand: text('Brand')[0], action: text('Action')[1] };
    });
    await page.setContent(html);
    const source = await measure();
    await page.setContent(`<!doctype html><style>body{margin:0}\n${core}\n${css}</style>${result.serialized_blocks}`);
    const candidate = await measure();
    console.log(JSON.stringify({ source, candidate }));
    assert.deepEqual(candidate, source, 'the lowered row keeps the source content box');
} finally {
    await browser.close();
}
