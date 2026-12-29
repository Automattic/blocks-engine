import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

// A portrait floated beside a biography. The float paints over the paragraphs'
// boxes, whose lines wrap around it. Gutenberg positions every canvas block,
// which put those boxes over the image and gave them all of its clicks.
const root = new URL('../..', import.meta.url).pathname;
const styles = `<style>body{margin:0}.bio{max-width:940px}.bio p{margin:0;font:20px/30px sans-serif}
.portrait{width:400px;height:300px;position:static}.right{float:right}.left{float:left}
.badged{position:relative}.badge{position:absolute;right:20px;top:20px;width:80px;height:40px}
@media(max-width:600px){.portrait{float:none;width:100%}}</style>`;
const text = '<p>First paragraph. ' + 'Words that wrap beside the portrait. '.repeat(14) + '</p><p>Second paragraph. ' + 'More words that wrap. '.repeat(14) + '</p>';
const portrait = side => `<img class="portrait ${side}" src="/portrait.svg" alt="Portrait" width="400" height="300">`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const convert = body => {
    const result = JSON.parse(execFileSync('php', ['-d', 'error_reporting=E_ALL&~E_DEPRECATED', '-r', code, root], { input: `${styles}<main>${body}</main>`, encoding: 'utf8' }));
    return { markup: result.serialized_blocks, css: result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n') };
};
// Core's own rule for a canvas block.
const editorBlocks = '.editor-styles-wrapper :is(figure,div,section,main,p){position:relative}';
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    await page.route('**/*', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300"><rect width="400" height="300"/></svg>' }));
    const show = async (css, markup) => {
        await page.setContent(`<base href="https://fixture.test/"><style>${css}</style>${markup}`);
        await page.locator('img').evaluateAll(images => Promise.all(images.map(image => image.decode())));
    };
    const box = () => page.locator('figure.wp-block-image').evaluate(node => { const { x, y, width, height } = node.getBoundingClientRect(); return [x, y, width, height]; });
    for (const side of ['right', 'left']) {
        const { markup, css } = convert(`<div class="bio">${portrait(side)}${text}</div>`);
        for (const width of [1440, 390]) {
            await page.setViewportSize({ width, height: 900 });
            await show(css, markup);
            const front = await box();
            assert.equal(await page.locator('figure.wp-block-image').evaluate(node => getComputedStyle(node).zIndex), 'auto', `${side} float keeps its published stacking at ${width}`);

            await show(css + editorBlocks, `<div class="editor-styles-wrapper">${markup}</div>`);
            assert.deepEqual(await box(), front, `${side} float keeps its place in the editor at ${width}`);
            const covered = await page.locator('figure.wp-block-image').evaluate(node => {
                const r = node.getBoundingClientRect();
                return [0.1, 0.5, 0.9].flatMap(x => [0.1, 0.5, 0.9].map(y => [x, y])).filter(([x, y]) => !node.contains(document.elementFromPoint(r.left + r.width * x, r.top + r.height * y)));
            });
            assert.deepEqual(covered, [], `${side} float receives clicks over its whole box in the editor at ${width}`);
            await page.getByText('First paragraph.').click({ position: { x: side === 'left' && width > 600 ? 420 : 20, y: 10 }, timeout: 2000 });
        }
    }
    // The link around an image can be what floats, beside bare text, and a
    // wrapper that holds only the float leaves the text after it beside it.
    await page.setViewportSize({ width: 1440, height: 900 });
    const linked = '<a href="/portrait.svg" style="float:right;margin-left:1em"><img src="/portrait.svg" alt="" width="400" height="300"></a>';
    const words = 'Words that wrap beside the portrait. '.repeat(40);
    const nested = convert(`<div class="bio"><div class="separator">${linked}</div>${words}<br><br>${linked}${words}<br></div>`);
    await show(nested.css + editorBlocks, `<div class="editor-styles-wrapper">${nested.markup}</div>`);
    const uncovered = await page.locator('figure.wp-block-image').evaluateAll(nodes => nodes.map(node => {
        const r = node.getBoundingClientRect();
        return [0.1, 0.5, 0.9].flatMap(x => [0.1, 0.5, 0.9].map(y => [x, y])).filter(([x, y]) => node.contains(document.elementFromPoint(r.left + r.width * x, r.top + r.height * y))).length;
    }));
    assert.deepEqual(uncovered, [9, 9], 'floated links receive clicks over their whole image in the editor');
    // A layer the author put over the float keeps its own clicks.
    await page.setViewportSize({ width: 1440, height: 900 });
    const { markup, css } = convert(`<div class="bio badged">${portrait('right')}<p>Beside the portrait.</p><p class="badge">New</p></div>`);
    await show(css + editorBlocks + '.editor-styles-wrapper .badge{position:absolute}', `<div class="editor-styles-wrapper">${markup}</div>`);
    await page.getByText('New', { exact: true }).click({ timeout: 2000 });
    console.log('floated image editor selection passed');
} finally {
    await browser.close();
}
