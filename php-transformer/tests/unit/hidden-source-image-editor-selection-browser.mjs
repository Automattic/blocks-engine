import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const root = new URL('../..', import.meta.url).pathname;
// An entrance-animation runtime reveals this source card, but never runs in
// Gutenberg. Its linked SVG is lowered to a native, independently editable image.
const html = `<style>#card:not([data-enter]){visibility:hidden;transform:none!important}.icon{display:none;width:16px;height:16px}.icon svg{display:block;width:16px;height:16px}</style><main><a id="card" href="/about"><span>Read more</span><div class="icon"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16"><path d="M0 8h16"/></svg></div></a></main>`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8' }));
const imageFree = JSON.parse(execFileSync('php', ['-r', code, root], { input: '<main><p>Ordinary text</p></main>', encoding: 'utf8' }));
assert.equal(imageFree.assets.some(asset => asset.source === 'editor-static-state'), false, 'image-free output must not allocate an image repair stylesheet');
const visibleImage = JSON.parse(execFileSync('php', ['-r', code, root], { input: '<main><img src="photo.svg" alt="Visible image"></main>', encoding: 'utf8' }));
assert.equal(visibleImage.assets.some(asset => asset.source === 'editor-static-state'), false, 'ordinary image output must preserve the compiled-site asset contract');
const imageRepair = result.assets.filter(asset => asset.kind === 'css' && asset.content.includes('figure.blocks-engine-synthetic-image-figure.wp-block-image{visibility:visible!important}'));
assert.equal(imageRepair.length, 1, 'image repair is emitted only when a native synthetic image survives compilation');
assert.equal(imageRepair[0].stylesheet_target, 'editor', 'image repair is not enqueued on the front end');
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    await page.route('**/*', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"/>' }));
    const markup = result.serialized_blocks.replaceAll('src="', 'src="https://fixture.test/');
    await page.setContent(`<style>${css}</style>${markup}`);
    const image = page.locator('figure.wp-block-image');
    assert.equal(await image.count(), 1, 'public transformer emits a native image');
    assert.equal(await image.evaluate(node => getComputedStyle(node).visibility), 'hidden', 'front-end pre-enter visibility is preserved');
    // Gutenberg substitutes client IDs for source anchors.
    const editorMarkup = markup.replace('id="card"', 'id="block-client-id"');
    await page.setContent(`<style>${css}</style><div class="editor-styles-wrapper">${editorMarkup}</div>`);
    assert.equal(await image.evaluate(node => getComputedStyle(node).visibility), 'visible', 'editor image must not inherit an unadvanced runtime state');
    assert.equal(await image.evaluate(node => node.getBoundingClientRect().width > 0), true, 'editor restores the hidden image carrier box');
    await image.click({ timeout: 2000 });

    // A focus-only control over a photo clips its icon away several boxes up;
    // a clipped panel holding text beside its image is a closed state.
    const svg = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><path d="M0 8h24"/></svg>';
    const clippedHtml = `<style>.stage{position:relative;width:300px;height:200px}.stage img{display:block;width:300px;height:200px}.zoom,.panel{position:absolute;left:20px;clip-path:inset(100% 100% 100% 100%)}.zoom{top:20px}.panel{top:90px}.zoom:focus,.panel:focus{clip-path:none}.icon svg{display:block;width:24px;height:24px}</style><main><div class="stage"><img src="photo.svg" alt="Photo"><div class="zoom" tabindex="0"><div class="skin"><div class="icon">${svg}</div></div></div><div class="panel" tabindex="0"><p>Panel text</p><div class="icon">${svg}</div></div></div></main>`;
    const clipped = JSON.parse(execFileSync('php', ['-r', code, root], { input: clippedHtml, encoding: 'utf8' }));
    const sheets = target => clipped.assets.filter(asset => asset.kind === 'css' && (target === 'editor' || asset.stylesheet_target !== 'editor')).map(asset => asset.content).join('\n');
    const clippedMarkup = clipped.serialized_blocks.replaceAll('src="', 'src="https://fixture.test/');
    const clip = selector => page.locator(selector).evaluate(node => getComputedStyle(node).clipPath);
    await page.setContent(`<style>${sheets('front')}</style>${clippedMarkup}`);
    assert.equal(await clip('.zoom'), 'inset(100%)', 'the front end keeps the control clipped until focus');
    await page.setContent(`<style>${sheets('editor')}</style><div class="editor-styles-wrapper">${clippedMarkup}</div>`);
    // Gutenberg marks every block wrapper in the canvas.
    await page.evaluate(() => document.querySelectorAll('.editor-styles-wrapper [class*="wp-block-"], .editor-styles-wrapper p').forEach(node => node.classList.add('block-editor-block-list__block')));
    await page.locator('.zoom figure.wp-block-image').click({ timeout: 2000 });
    assert.equal(await clip('.panel'), 'inset(100%)', 'a clipped panel with other content stays closed in the editor');
    console.log('hidden source image editor selection passed');
} finally {
    await browser.close();
}
