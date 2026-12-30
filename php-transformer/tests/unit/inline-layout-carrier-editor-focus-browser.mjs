// A leading inline element before a block lowers to a paragraph carrier that
// is `display:contents`, so its children lay out in the source's own box.
// In the editor that paragraph is the RichText root, and a boxless element
// cannot take focus. Pointer interaction must give it a box before the first
// click, or replacement text never reaches RichText (issue #5797).
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { launchHeadlessChrome } from '../Support/headless-chrome.mjs';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
const source = '<style>.label b{display:block;color:#346;font-weight:700}</style>'
    + '<main><div class="label"><b>Current issue</b><p>Spring edition</p></div></main>';
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: source, encoding: 'utf8' }));
const css = result.assets.filter(asset => asset.kind === 'css');
const editorCss = css.filter(asset => asset.stylesheet_target !== 'frontend').map(asset => asset.content).join('\n');
const frontEndCss = css.filter(asset => asset.stylesheet_target !== 'editor').map(asset => asset.content).join('\n');
assert.match(result.serialized_blocks, /<p class="blocks-engine-inline-layout-carrier"><b>/, 'the label lowers to an inline layout carrier');

const browser = await launchHeadlessChrome(chromium);
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const carrier = page.locator('p.blocks-engine-inline-layout-carrier');
    const display = () => carrier.evaluate(node => getComputedStyle(node).display);

    // Front end: the carrier stays boxless.
    await page.setContent(`<style>${frontEndCss}</style>${result.serialized_blocks}`);
    assert.equal(await display(), 'contents', 'the front-end carrier keeps the source layout');
    assert.equal(await carrier.locator('b').evaluate(node => getComputedStyle(node).display), 'block', 'the frontend keeps the authored label display');

    // Mirror core's RichText before a user has selected the block.
    await page.setContent(`<style>${editorCss}</style><div class="editor-styles-wrapper">${result.serialized_blocks}</div>`);
    await carrier.evaluate(node => {
        node.setAttribute('contenteditable', 'true');
        node.addEventListener('input', () => { node.dataset.editedText = node.textContent; });
    });
    assert.equal(await display(), 'contents', 'the resting editor keeps the front-end layout');
    await carrier.click({ timeout: 3000 });
    assert.equal(await carrier.evaluate(node => node === document.activeElement), true, 'the first click focuses RichText');
    // Gutenberg keeps the selected block when focus moves to editor chrome.
    await carrier.evaluate(node => { node.classList.add('is-selected'); node.blur(); });
    await page.mouse.move(0, 0);
    await carrier.fill('Updated issue label', { timeout: 3000 });
    assert.equal(await carrier.getAttribute('data-edited-text'), 'Updated issue label', 'the new text reaches the RichText input event');

    // Inline styles set by the block controls still get their own layout box.
    await carrier.evaluate(node => { node.style.paddingLeft = '8px'; });
    assert.equal(await display(), 'inline-block', 'block spacing keeps its box in the editor');
    console.log('inline layout carrier editor focus browser passed');
} finally {
    await browser.close();
}
