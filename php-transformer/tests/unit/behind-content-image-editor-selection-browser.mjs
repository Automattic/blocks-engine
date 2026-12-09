import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

// A page title with a decorative outline image the author stacked behind its
// text (`position:absolute;z-index:-1`). On the published page the title text
// paints over the image. In the editor the title's blocks cover the image's
// centre too, so a click on the image must still reach the image block, while
// the published layer and the title text stay as they were.
const root = new URL('../..', import.meta.url).pathname;
const styles = `<style>.title{position:relative;overflow:hidden;isolation:isolate;padding:120px 0 60px}.ghost{display:block;position:absolute;inset:auto -20% -10% auto;width:min(1500px,118vw);z-index:-1;opacity:.35}.wrap{max-width:1280px;margin:0 auto;padding-inline:4vw}.title h1{font-size:72px;line-height:1}.ghost path{animation:draw 1s both}@keyframes draw{from{stroke-dashoffset:20}to{stroke-dashoffset:0}}</style>`;
const foreground = '<div class="wrap"><p>About</p><h1>Studio portfolio</h1><p>Illustration and graphic design.</p></div>';
const image = '<img class="ghost" src="/ghost.svg" alt="Outline" width="890" height="390">';
const vector = '<svg class="ghost" aria-hidden="true" viewBox="0 0 890 390"><path d="M0 10H890V380H0Z" fill="none" stroke="purple"/></svg>';
const head = '<base href="https://fixture.test/">';
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
// Gutenberg positions every block root relative to itself.
const editorBlocks = '.editor-styles-wrapper :is(figure,div,section,main,p,h1,h2){position:relative}';
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    await page.route('**/*', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="890" height="390"><rect width="890" height="390"/></svg>' }));
    for (const [label, content] of [
        ['leading image', image + foreground],
        ['leading SVG', vector + foreground],
        ['trailing SVG', foreground + vector],
    ]) {
        const html = `${styles}<main><section class="title">${content}</section><section><h2>Recent work</h2></section></main>`;
        const result = JSON.parse(execFileSync('php', ['-d', 'error_reporting=E_ALL&~E_DEPRECATED', '-r', code, root], { input: html, encoding: 'utf8' }));
        const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
        const markup = result.serialized_blocks;
        if (label.endsWith('SVG')) {
            assert.ok(markup.includes('blocksEngineInlineSvg'), `${label} retains its inline artwork for the front end`);
        }
        for (const width of [1440, 390]) {
            await page.setViewportSize({ width, height: 900 });

            // Published page: the outline stays an out-of-flow layer under the title.
            await page.setContent(`${head}<style>${css}</style>${markup}`);
            await page.locator('img').evaluateAll(images => Promise.all(images.map(image => image.decode())));
            const layer = await page.locator('.title figure').evaluate(node => ({ position: getComputedStyle(node).position, zIndex: getComputedStyle(node).zIndex }));
            assert.deepEqual(layer, { position: 'absolute', zIndex: '-1' }, `${label} keeps its authored layer at ${width}`);

            // Editor canvas: the figure takes the click and the foreground stays editable.
            await page.setContent(`${head}<style>${css}${editorBlocks}</style><div class="editor-styles-wrapper">${markup}</div>`);
            await page.locator('img').evaluateAll(images => Promise.all(images.map(image => image.decode())));
            const figure = page.locator('.title figure.wp-block-image');
            await figure.evaluate(node => node.addEventListener('click', () => { node.dataset.clicked = 'true'; }));
            await figure.click({ timeout: 2000 });
            assert.equal(await figure.getAttribute('data-clicked'), 'true', `${label} receives its click in the editor at ${width}`);
            for (const text of ['Studio portfolio', 'Illustration and graphic design.', 'Recent work']) {
                await page.getByText(text).click({ timeout: 2000 });
            }
        }
    }
    console.log('behind-content image editor selection passed');
} finally {
    await browser.close();
}
