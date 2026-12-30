import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const root = new URL('../..', import.meta.url).pathname;
// A closed phone menu is a fixed panel parked beside the viewport. The editor
// canvas keeps fixed boxes in flow, where the panel took header space and
// covered the header icons.
const document = (drawerCss) => `<!doctype html><html><head><style>
body{margin:0}.bar{height:60px}.bar a{display:inline-block}.bar img{display:block;width:20px;height:20px}
.drawer{position:fixed;top:0;height:100vh;z-index:1000;background:#eee}${drawerCss}
.drawer.is-open{left:0;transform:none}
</style></head><body><header class="top"><nav class="drawer" id="menu"><ul><li><a href="/a">Alpha</a></li><li><a href="/b">Beta</a></li></ul><p>Drawer note</p></nav><div class="bar"><a href="/account"><img src="https://fixture.test/i.svg" alt="Account"></a></div></header><main><h1>Title</h1></main></body></html>`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const compile = (html) => JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8', maxBuffer: 1 << 28 }));
const parked = {
    'left:100%': '.drawer{left:100%;width:100%}',
    'right:-300px': '.drawer{right:-300px;width:300px}',
    'left with translateX(-100%)': '.drawer{left:0;width:80%;transform:translateX(-100%)}',
    'right with translate3d(100%)': '.drawer{right:0;width:80%;transform:translate3d(100%,0,0)}',
    'phone only': '.drawer{left:100%;width:100%}@media(min-width:768px){.drawer{display:none}}',
};
const shown = {
    'sidebar on desktop': '.drawer{left:-300px;width:300px}@media(min-width:768px){.drawer{left:0}}',
    'static on desktop': '.drawer{left:100%;width:100%}@media(min-width:768px){.drawer{position:static}}',
    'fixed bar': '.drawer{left:0;width:100%;height:50px}',
    'centered panel': '.drawer{left:100%;width:300px;transform:translateX(-100%)}',
};
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1200, height: 800 } });
    await page.route('**/*', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20"/>' }));
    const canvas = async (css) => {
        const result = compile(document(css));
        const sheets = (target) => result.assets.filter(asset => asset.kind === 'css' && target(asset)).map(asset => asset.content).join('\n');
        assert.equal(sheets(asset => asset.stylesheet_target !== 'editor').includes('.is-selected,:has'), false, 'the front end keeps the authored drawer');
        // Core's canvas default for every block, at its own specificity.
        const core = '.block-editor-block-list__layout .block-editor-block-list__block{position:relative}';
        await page.setContent(`<style>${core}${sheets(() => true)}</style><div class="editor-styles-wrapper block-editor-block-list__layout">${result.serialized_blocks}</div>`);
        await page.evaluate(() => document.querySelectorAll('[class*="wp-block-"]').forEach(node => node.classList.add('block-editor-block-list__block')));
        return page.locator('.drawer');
    };
    const display = (locator) => locator.evaluate(node => getComputedStyle(node).display);
    for (const [name, css] of Object.entries(parked)) {
        const drawer = await canvas(css);
        assert.equal(await drawer.count(), 1, `${name}: the drawer's blocks are kept`);
        assert.equal(await display(drawer), 'none', `${name}: a parked drawer has no box in the canvas at rest`);
        await page.locator('figure.wp-block-image img, .bar img').first().click({ trial: true, timeout: 10000 });
        // The author hides the phone drawer on wide screens, selected or not.
        if (name === 'phone only') await page.setViewportSize({ width: 390, height: 800 });
        await drawer.evaluate(node => node.classList.add('is-selected'));
        assert.notEqual(await display(drawer), 'none', `${name}: selecting the drawer shows it`);
        await drawer.evaluate(node => { node.classList.remove('is-selected'); node.querySelector('p').classList.add('is-selected'); });
        assert.notEqual(await display(drawer), 'none', `${name}: selecting a block inside the drawer shows it`);
        await page.setViewportSize({ width: 1200, height: 800 });
    }
    for (const [name, css] of Object.entries(shown)) {
        assert.notEqual(await display(await canvas(css)), 'none', `${name}: a panel the visitor sees stays in the canvas`);
    }
    console.log('editor off-canvas drawer passed');
} finally {
    await browser.close();
}
