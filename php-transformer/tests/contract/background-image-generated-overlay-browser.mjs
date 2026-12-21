import { launchHeadlessChrome } from '../Support/headless-chrome.mjs';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';

// A background image paints beneath its element's own ::before and ::after.
// When the image is lowered to a child core/image, a positioned ::before wash
// over it must still paint above it, not under it.
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const root = new URL('../..', import.meta.url).pathname;
const green = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAQAAAAECAIAAAAmkwkpAAAAD0lEQVR4nGNgaGBAIOI4ANA0CAF5jtVRAAAAAElFTkSuQmCC', 'base64');
const css = 'body{margin:0}.hero{position:relative;height:300px}.fill{position:absolute;inset:0;background-size:cover}'
    + '.fill:before{content:"";position:absolute;inset:0;display:none}.hero .fill:before{background-color:#fff;display:block}section .fill:before{opacity:.5}';
const source = `<!doctype html><html><head><style>${css}</style></head><body><main><section class="hero"><div class="fill" style="background-image:url(green.png)"></div></section></main></body></html>`;
const result = JSON.parse(execFileSync('php', ['-r', `require $argv[1].'/vendor/autoload.php'; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactCompiler())->compile(['files'=>[['path'=>'index.html','kind'=>'html','content'=>stream_get_contents(STDIN)],['path'=>'green.png','kind'=>'image','content'=>base64_decode($argv[2])]]])->toArray());`, root, green.toString('base64')], { input: source, encoding: 'utf8', maxBuffer: 1 << 26 }));
const compiledCss = result.assets.filter(asset => asset.path.endsWith('.css')).map(asset => asset.content).join('\n');
assert.match(result.serialized_blocks, /<figure class="wp-block-image blocks-engine-background-image /, 'the background is lowered to an editable image');

const browser = await launchHeadlessChrome(chromium);
try {
    const page = await browser.newPage({ viewport: { width: 600, height: 400 } });
    await page.route('http://fixture.test/**', route => route.fulfill({ body: green, contentType: 'image/png' }));
    const pixel = async markup => {
        await page.setContent(`<base href="http://fixture.test/">${markup}`, { waitUntil: 'load' });
        const shot = await page.screenshot({ clip: { x: 300, y: 150, width: 1, height: 1 } });
        return page.evaluate(async data => {
            const image = new Image();
            image.src = `data:image/png;base64,${data}`;
            await image.decode();
            const canvas = document.createElement('canvas');
            canvas.width = canvas.height = 1;
            const context = canvas.getContext('2d');
            context.drawImage(image, 0, 0);
            return [...context.getImageData(0, 0, 1, 1).data].slice(0, 3);
        }, shot.toString('base64'));
    };
    const expected = await pixel(source);
    assert.deepEqual(expected, [128, 192, 128], 'source paints the white wash over the green background');
    const actual = await pixel(`<!doctype html><style>body{margin:0}${compiledCss}</style>${result.serialized_blocks}`);
    assert.deepEqual(actual, expected, 'the lowered background image must paint beneath the host\'s ::before overlay');
    console.log('Background image generated overlay browser contract passed.');
} finally {
    await browser.close();
}
