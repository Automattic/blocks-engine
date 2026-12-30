// A source layer whose author rule lets clicks through
// (`.veil{position:absolute;inset:0;pointer-events:none}`) stacks over the
// text before it. Core's canvas gives every block `pointer-events:auto` at
// (0,2,0), which beat the single-class author rule, so in the editor the
// layer caught every click on the text beneath it while the front end let
// them through. The canvas now keeps the layer click-through, and the
// editable content inside it (its own paragraph and RichText) still takes
// clicks, as core intends for inner blocks.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
const html = '<style>body{margin:0}'
    + '.stage{position:relative;width:600px;height:200px}'
    + '.text{position:absolute;top:0;left:0}'
    + '.text p{margin:0;font:20px/30px sans-serif}'
    + '.veil{position:absolute;inset:0;pointer-events:none}'
    + '.veil p{margin:150px 0 0 300px;font:20px/30px sans-serif}'
    + '</style>'
    + '<main><div class="stage"><div class="text"><p>Click this text</p></div><div class="veil"><div><p>Decoration caption</p></div></div></div></main>';
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8' }));
const assets = result.assets.filter(asset => asset.kind === 'css');
const editorCss = assets.filter(asset => asset.stylesheet_target !== 'frontend').map(asset => asset.content).join('\n');
const frontEndCss = assets.filter(asset => asset.stylesheet_target !== 'editor').map(asset => asset.content).join('\n');
// Core's canvas rule (content.min.css): every block takes pointer events.
const coreCss = '.block-editor-block-list__layout .block-editor-block-list__block{pointer-events:auto}';

const hits = () => [...document.querySelectorAll('p')].map((p) => {
    const box = p.getBoundingClientRect();
    const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
    return { text: p.textContent, hit: !!hit && p.contains(hit) };
});
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.setContent(`<style>${frontEndCss}</style>${result.serialized_blocks}`);
    assert.deepEqual(await page.evaluate(hits), [
        { text: 'Click this text', hit: true },
        { text: 'Decoration caption', hit: false },
    ], 'the front end lets clicks through the layer and its content');

    await page.setContent(`<style>${coreCss}</style><style>${editorCss}</style><div class="editor-styles-wrapper block-editor-block-list__layout">${result.serialized_blocks}</div>`);
    // Mirror the canvas: each block's root carries core's block class, and a
    // paragraph is a contenteditable RichText.
    await page.evaluate(() => {
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_COMMENT);
        while (walker.nextNode()) {
            const comment = walker.currentNode;
            if (/^ wp:/.test(comment.data) && comment.nextElementSibling) comment.nextElementSibling.classList.add('block-editor-block-list__block');
        }
        document.querySelectorAll('p').forEach(p => p.setAttribute('contenteditable', 'true'));
    });
    const veil = await page.evaluate(() => getComputedStyle(document.querySelector('.veil')).pointerEvents);
    assert.equal(veil, 'none', 'the click-through layer stays click-through in the editor');
    assert.deepEqual(await page.evaluate(hits), [
        { text: 'Click this text', hit: true },
        { text: 'Decoration caption', hit: true },
    ], 'a click on the text beneath the layer, and on the layer\'s own paragraph, reaches its paragraph in the editor');
    console.log('click-through layer editor selection passed');
} finally {
    await browser.close();
}
