import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
// A separator icon between two items of a flex row. Its figure has no box on
// the page and one in the editor canvas, where the block has to be selectable.
// Its margin counts once in both, whether a class, an element selector or the
// icon's own style attribute sets it.
const box = 'margin:0 4px;width:24px;height:24px;flex-shrink:0;display:flex';
const icon = (attributes) => `<svg ${attributes} width="24" height="24" viewBox="0 0 24 24"><path d="M9 5l7 7-7 7z"/></svg>`;
const cases = {
    'class': [`.icon{${box}}`, icon('class="icon"')],
    'important': [`.icon{${box.replace('4px', '4px!important')}}`, icon('class="icon"')],
    'one side, by width': [`.icon{${box}}@media(min-width:600px){.icon{margin-left:9px}}`, icon('class="icon"')],
    'element': [`.row svg{${box}}`, icon('')],
    'class or element': [`.icon,.row svg{${box}}`, icon('')],
    'style attribute': ['', icon(`class="icon" style="${box}"`)],
};
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 800, height: 400 } });
    const failures = [];
    for (const [name, [css, separator]] of Object.entries(cases)) {
        const html = `<style>body{margin:0;font:16px/24px sans-serif}.row{display:flex;align-items:center;list-style:none;margin:0;padding:0}${css}</style><main><ol class="row"><li>Home</li>${separator}<li>All items</li></ol></main>`;
        const result = JSON.parse(execFileSync('php', ['-r', php, root, html], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
        const sheet = result.assets.filter((asset) => asset.kind === 'css').map((asset) => asset.content).join('\n');
        const measure = async (editor) => {
            await page.setContent(`<!doctype html><style>body{margin:0;font:16px/24px sans-serif}</style><style>${sheet}</style><body${editor ? ' class="editor-styles-wrapper"' : ''}>${result.serialized_blocks}`);
            return page.evaluate(() => ({
                icon: (({ x, width }) => [x, width])(document.querySelector('figure img').getBoundingClientRect()),
                after: document.querySelector('ol').lastElementChild.getBoundingClientRect().x,
                figure: getComputedStyle(document.querySelector('figure')).display,
            }));
        };
        const [front, canvas] = [await measure(false), await measure(true)];
        console.log(JSON.stringify({ name, front, canvas }));
        assert.equal(front.figure, 'contents');
        assert.equal(canvas.figure, 'block', 'the canvas needs a box to select');
        if (JSON.stringify([front.icon, front.after]) !== JSON.stringify([canvas.icon, canvas.after])) failures.push(name);
    }
    assert.deepEqual(failures, [], 'the icon and what follows it stand where the page has them');
} finally {
    await browser.close();
}
