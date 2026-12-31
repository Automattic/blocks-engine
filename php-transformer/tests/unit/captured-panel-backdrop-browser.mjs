import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');

// A press on the page around an opened panel lands on the layer the source laid
// over the page: it closes the panel and does not follow what lies behind.
const autoload = fileURLToPath(new URL('../../vendor/autoload.php', import.meta.url));
const script = execFileSync('php', ['-r', `require ${JSON.stringify(autoload)}; echo Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\PanelClassToggleRuntime::script();`], {encoding: 'utf8'});
const toggle = JSON.stringify({panel: 'actions', closed: ['rest'], open: [], display: 'block'}).replaceAll('"', '&quot;');
const html = (layer) => `<!doctype html><style>
:where(.blocks-engine-empty-visual-group){pointer-events:none!important}
body{margin:0}main a{display:block;height:300px}
.bar{position:fixed;right:20px;bottom:20px;width:50px;height:50px}.bar button{position:relative;width:50px;height:50px}
${layer}.bar.rest .veil{opacity:0}#actions{position:absolute;bottom:60px;right:0;display:none}
</style><main><a href="#behind">Behind</a></main><div class="bar rest"><div class="veil blocks-engine-empty-visual-group"></div>
<button aria-label="Quick actions" data-blocks-engine-panel-class-toggle="${toggle}"><span class="dot blocks-engine-empty-visual-group"></span></button><div id="actions"><a href="#call">Call</a></div></div><script>${script}</script>`;
const browser = await chromium.launch({headless: true, executablePath: process.env.CHROMIUM_PATH});
try {
    const page = await browser.newPage({viewport: {width: 390, height: 700}});
    const state = () => page.evaluate(() => [document.querySelector('.bar button').getAttribute('aria-expanded'), location.hash]);
    const press = () => page.mouse.click(100, 100);
    await page.setContent(html('.veil{position:fixed;inset:0;background:#fff;opacity:.9;z-index:-1}'));
    await page.click('.bar button');
    assert.deepEqual(await state(), ['true', '']);
    await press();
    assert.deepEqual(await state(), ['false', ''], 'The press closes the panel only.');
    await press();
    assert.deepEqual(await state(), ['false', '#behind'], 'The page answers again once the panel is closed.');
    await page.click('.bar button');
    await page.click('#actions a');
    assert.deepEqual(await state(), ['true', '#call'], 'The panel itself still answers.');

    // A painted layer that leaves the page uncovered keeps letting presses through.
    await page.goto('about:blank');
    await page.setContent(html('.veil{position:fixed;left:0;bottom:0;width:100%;height:80px;background:#fff;opacity:.9;z-index:-1}'));
    await page.click('.bar button');
    await press();
    assert.deepEqual(await state(), ['true', '#behind']);
} finally {
    await browser.close();
}
console.log('Captured panel backdrop browser test passed.');
