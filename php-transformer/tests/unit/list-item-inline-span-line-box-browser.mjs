import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
// A bare span beside block siblings shares the list item's line, whose height
// the item's own font and line height set. Its text and every sibling below
// must land where the source puts them, for a smaller and a larger span.
const base = '*{box-sizing:border-box}body{margin:0;font-family:Arial,sans-serif;font-size:16.32px;line-height:1.65}p,h3{margin:0}.stages{margin:0;padding:0;list-style:none}';
const cases = {
    smaller: ['.stages span{font-size:.78rem}', '<span>01</span>'],
    larger: ['.stages span{font-size:32px}', '<span>01</span>'],
    'larger, fixed line height': ['.stages{line-height:20px}.stages span{font-size:32px}', '<span>01</span>'],
    'own line height': ['.stages span{font-size:12px;line-height:1}', '<span>01</span>'],
    'two on a line': ['.stages span{font-size:12px}', '<span>01</span> <span>02</span>'],
};
const measure = () => {
    const list = document.querySelector('.stages').getBoundingClientRect();
    const texts = [];
    const walker = document.createTreeWalker(document.querySelector('.stages'), NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        if (!node.data.trim()) continue;
        const range = document.createRange();
        range.selectNodeContents(node);
        const rect = range.getBoundingClientRect();
        texts.push([node.data.trim(), Math.round((rect.x - list.x) * 10) / 10, Math.round((rect.y - list.y) * 10) / 10]);
    }
    return { heights: [...document.querySelectorAll('.stages li')].map(item => Math.round(item.getBoundingClientRect().height * 10) / 10), texts };
};
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    for (const [name, [css, lead]] of Object.entries(cases)) {
        const html = `<style>${base}${css}</style><ol class="stages">${`<li>${lead}<h3>Choose a route</h3><p>Mark every stop.</p></li>`.repeat(2)}</ol>`;
        const result = JSON.parse(execFileSync('php', ['-r', php, root, html], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
        const styles = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
        for (const width of [390, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            await page.setContent(`<!doctype html>${html}`);
            const source = await page.evaluate(measure);
            await page.setContent(`<!doctype html><style>${styles}</style>${result.serialized_blocks}`);
            const candidate = await page.evaluate(measure);
            console.log(JSON.stringify({ name, width, source: source.heights, candidate: candidate.heights }));
            assert.deepEqual(candidate, source, `${name} at ${width}px`);
        }
    }
} finally {
    await browser.close();
}
