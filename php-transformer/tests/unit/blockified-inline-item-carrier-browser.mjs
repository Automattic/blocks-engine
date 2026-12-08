import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
// An unclassed inline element that is a flex item is blockified by its
// parent: its own (smaller) font sets the item's line box. Lowered into a
// synthetic paragraph carrier, the carrier's inherited font must not add a
// taller strut line around it.
const css = 'body{margin:0;font:16px/1.6 sans-serif}'
    + '.f{display:flex;flex-direction:column;align-items:flex-start;gap:10px;width:600px}.f p{margin:0}.f small{font-size:.75rem}';
const html = '<!doctype html><html><head><link rel="stylesheet" href="s.css"></head><body><footer><div class="f"><p>Text</p>'
    + '<small>© 2026 · <a href="mailto:a@example.com">Write</a></small></div><div class="after">After</div></footer></body></html>';
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactCompiler())->compile(array("entrypoint" => "index.html", "files" => array("index.html" => $argv[2], "s.css" => $argv[3])))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', php, root, html, css], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
const generated = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const core = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 800, height: 600 } });
    const measure = () => page.evaluate(() => {
        const footer = document.querySelector('footer');
        const top = footer.getBoundingClientRect().top;
        const small = footer.querySelector('small').getBoundingClientRect();
        const after = [...footer.querySelectorAll('*')].find(el => el.textContent.trim() === 'After').getBoundingClientRect();
        return { smallTop: Math.round(small.top - top), smallHeight: Math.round(small.height), afterTop: Math.round(after.top - top) };
    });
    await page.setContent(html.replace('<link rel="stylesheet" href="s.css">', `<style>${css}</style>`));
    const source = await measure();
    await page.setContent(`<!doctype html><style>${core}\n${generated}</style><body>${result.serialized_blocks}</body>`);
    const candidate = await measure();
    console.log(JSON.stringify({ source, candidate }));
    assert.deepEqual(candidate, source, 'the blockified <small> keeps its own line box: same top, height, and following content offset');
} finally {
    await browser.close();
}
