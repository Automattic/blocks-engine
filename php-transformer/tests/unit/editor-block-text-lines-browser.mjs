// In editable text, an inline wrapper around a block line can get an empty line
// above and below it. The editor makes such a wrapper a block, which keeps every
// size. A wrapper after text stays inline, or the text would lose its line.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const root = new URL('../..', import.meta.url).pathname;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const line = (text, style = '') => `<span style="display:block;${style}">${text}</span>`;
const compile = body => JSON.parse(execFileSync('php', ['-r', code, root], { input: `<style>h2{margin:0;font:20px/30px sans-serif}</style><main>${body}</main>`, encoding: 'utf8' }));
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    const read = async (result, editor) => {
        const css = result.assets.filter(asset => asset.kind === 'css' && (editor || asset.stylesheet_target !== 'editor')).map(asset => asset.content).join('\n');
        await page.setContent(`<style>${css}</style><div class="${editor ? 'editor-styles-wrapper' : ''}">${editor ? result.serialized_blocks.replaceAll('<h2', '<h2 contenteditable="true"') : result.serialized_blocks}</div>`);
        return page.evaluate(() => ({
            boxes: [...document.querySelectorAll('h2,mark[style*="display:block"]')].map(node => { const { x, y, width, height } = node.getBoundingClientRect(); return [x, y, width, height]; }),
            wrapper: getComputedStyle(document.querySelector('.wrap') ?? document.body).display,
        }));
    };
    const lines = `${line('First line', 'margin:0 40px 10px')}${line('Second line', 'width:90px')}`;
    for (const [name, body, wrapper] of [
        ['lines in a wrapper', `<h2><strong class="wrap">${lines}</strong></h2>`, 'block'],
        ['lines without a wrapper', `<h2>${lines}</h2>`, 'block'],
        ['a wrapper after text', `<h2>Our <strong class="wrap">own ${line('garden')}</strong></h2>`, 'inline'],
    ]) for (const width of [900, 260]) {
        await page.setViewportSize({ width, height: 600 });
        const result = compile(body), published = await read(result, false), edited = await read(result, true);
        if (wrapper === 'block') assert.deepEqual(edited.boxes, published.boxes, `${name} keeps its boxes at ${width}`);
        assert.equal(edited.wrapper, wrapper, `${name} at ${width}`);
    }
    const trailing = compile('<h2>When to come<br><br></h2>');
    const published = await read(trailing, false);
    assert.equal(published.boxes[0][3], 60, 'the page still shows one blank line');
    // Model the padding break RichText adds to its editable heading.
    const edited = await read({ ...trailing, serialized_blocks: trailing.serialized_blocks.replace('</h2>', '<br></h2>') }, true);
    assert.equal(edited.boxes[0][3], published.boxes[0][3], 'trailing breaks must not make the editor heading taller');
    console.log('editor block text lines passed');
} finally {
    await browser.close();
}
