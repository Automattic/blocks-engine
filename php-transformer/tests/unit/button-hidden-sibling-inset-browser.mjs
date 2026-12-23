import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
// The label box carries part of the button's width. core/button drops that
// box, so the link's padding has to hold its margin even when a sibling that
// never displays sits beside it.
const html = `<!doctype html><style>body{margin:0;font-family:sans-serif}.btn{display:inline-flex;align-items:center;padding:8px 12px;font-size:16px;line-height:24px;`
    + `color:#000;background:#29b4cf;border-radius:4px;text-decoration:none}.label{margin:0 8px}.wide .label{margin:0 16px}.helper{display:none}`
    + `@media(max-width:600px){.wide .label{margin:0 4px}}</style>`
    + `<main><h2>Heritage</h2><p>Forty-five years.</p>`
    + `<section><a class="btn" href="/more/"><div class="helper"><div></div></div><div class="label">Read more</div></a></section>`
    + `<section><a class="btn wide" href="/all/"><div class="helper"><div></div></div><div class="label">See all</div></a></section></main>`;
const result = JSON.parse(execFileSync('php', ['-r', php, root, html], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
assert.equal(result.serialized_blocks.split('<!-- wp:button ').length - 1, 2, 'both controls stay core/button');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const core = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    // Each link's size and where its text starts inside it.
    const measure = () => page.evaluate(() => ['Read more', 'See all'].map(text => {
        const link = [...document.querySelectorAll('a')].find(a => a.textContent.trim() === text);
        const box = link.getBoundingClientRect();
        const walker = document.createTreeWalker(link, NodeFilter.SHOW_TEXT);
        while (walker.nextNode() && !walker.currentNode.data.trim());
        const range = document.createRange();
        range.selectNodeContents(walker.currentNode);
        return { width: Math.round(box.width), height: Math.round(box.height), textLeft: Math.round(range.getBoundingClientRect().left - box.left) };
    }));
    for (const width of [390, 768, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await page.setContent(html);
        const source = await measure();
        await page.setContent(`<!doctype html><style>body{margin:0;font-family:sans-serif}\n${core}\n${css}</style>${result.serialized_blocks}`);
        const candidate = await measure();
        console.log(JSON.stringify({ width, source, candidate }));
        assert.deepEqual(candidate, source, `the links keep their size and label position at ${width}px`);
    }
} finally {
    await browser.close();
}
