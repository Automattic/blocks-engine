// Text whose source lines are blocks inside a heading keeps its height in the
// editor, which puts an invisible character at the ends of every format.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const root = new URL('../..', import.meta.url).pathname;
const html = `<style>h2,p{margin:0;font:20px/30px sans-serif}.line{display:block}.half{display:block;width:90px}</style><main>
<h2 class="one"><span><span class="line" style="display:block">Services for you</span></span></h2>
<h2 class="two"><span><span class="line" style="display:block">First line</span><span class="line" style="display:block">Second line</span></span></h2>
<h2 class="sized"><span><span class="half" style="display:block">Two words here</span></span></h2>
<p class="plain">Ask us <strong>anything</strong></p></main>`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8' }));
const css = editor => result.assets.filter(asset => asset.kind === 'css' && (editor || asset.stylesheet_target !== 'editor')).map(asset => asset.content).join('\n');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    for (const width of [1000, 220]) {
        await page.setViewportSize({ width, height: 600 });
        const heights = () => page.evaluate(() => ['.one', '.two', '.sized', '.plain'].map(name => document.querySelector(name).getBoundingClientRect().height));
        await page.setContent(`<style>${css(false)}</style>${result.serialized_blocks}`);
        const published = await heights();
        assert.deepEqual(published, [30, 60, 60, 30]);
        await page.setContent(`<style>${css(true)}</style><div class="editor-styles-wrapper">${result.serialized_blocks}</div>`);
        await page.evaluate(() => {
            for (const text of document.querySelectorAll('h2,p')) {
                text.style.whiteSpace = 'pre-wrap';
                for (const format of text.querySelectorAll('*')) { format.before('\uFEFF'); format.after('\uFEFF'); }
            }
        });
        assert.deepEqual(await heights(), published, `editor heights at ${width}`);
    }
    console.log('editor block text lines passed');
} finally {
    await browser.close();
}
