// A full-bleed background image whose author position is `!important`
// (`.photo{position:absolute!important}`) stayed absolute in the editor
// canvas: the editor copy of the author position kept the `!important`, so it
// beat the engine's in-flow rule for fill images. The foreground stacked above
// it covered the whole image, and a click at the image's centre selected the
// foreground heading, not the image block (#8701). The canvas now puts the
// figure in flow, as it does for a plain `position:absolute`, so both the
// image and the foreground take clicks. The front end keeps the layering.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
const html = '<style>'
    + 'body{margin:0;font:16px/1.5 sans-serif}'
    + '.cover{position:relative;isolation:isolate;min-height:600px;display:flex;flex-direction:column;overflow:hidden;padding:24px}'
    + '.photo{position:absolute!important;inset:0;width:100%;height:100%;object-fit:cover;z-index:0;pointer-events:none}'
    + '.bar,.hero{position:relative;z-index:3}'
    + '.hero{flex:1;display:grid;align-content:center}'
    + '.hero h1{font-size:120px;margin:0}'
    + '</style>'
    + '<main class="cover"><img class="photo" src="https://fixture.test/photo.svg" alt="" width="1600" height="900"><header class="bar"><p>Site name</p></header><section class="hero"><h1>Big heading</h1><p>Foreground text</p></section></main>';
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8' }));
const assets = result.assets.filter(asset => asset.kind === 'css');
const editorCss = assets.filter(asset => asset.stylesheet_target !== 'frontend').map(asset => asset.content).join('\n');
const frontEndCss = assets.filter(asset => asset.stylesheet_target !== 'editor').map(asset => asset.content).join('\n');
// The theme bootstrap keeps core/image media pointer-targetable in the canvas.
const imageInteractionCss = execFileSync('php', ['-r', 'require $argv[1]."/vendor/autoload.php"; echo Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\ThemeBootstrap::EDITOR_CORE_IMAGE_INTERACTION_CSS;', root], { encoding: 'utf8' });
const canvas = result.serialized_blocks.replace(/<figure class="wp-block-image/, '<figure class="block-editor-block-list__block wp-block-image');

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    await page.route('https://fixture.test/**', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900"><rect width="1600" height="900"/></svg>' }));
    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });
        // Front end: the image stays a layer behind the foreground.
        await page.setContent(`<style>${frontEndCss}</style>${result.serialized_blocks}`);
        assert.equal(await page.locator('figure').evaluate(node => getComputedStyle(node).position), 'absolute', `${width}px: the front end keeps the image layer`);

        await page.setContent(`<style>${editorCss}</style><style>${imageInteractionCss}</style><div class="editor-styles-wrapper">${canvas}</div>`);
        await page.locator('img').evaluate(image => image.decode());
        const figure = page.locator('figure');
        await figure.evaluate(node => node.addEventListener('click', () => { node.dataset.clicked = 'true'; }));
        await figure.click({ timeout: 2000 }).catch(() => {});
        assert.equal(await figure.getAttribute('data-clicked'), 'true', `${width}px: a click at the image's centre reaches the image block`);
        await page.locator('h1').click({ timeout: 2000 });
        await page.locator('.hero p').click({ timeout: 2000 });
    }
    console.log('important fill image editor selection passed');
} finally {
    await browser.close();
}
