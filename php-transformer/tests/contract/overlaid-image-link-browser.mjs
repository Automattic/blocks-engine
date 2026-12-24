// Issue #8983: an image that takes the empty link stretched over it keeps its
// geometry and the link's whole area on the front end, and can be clicked in
// the editor.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { launchHeadlessChrome } from '../Support/headless-chrome.mjs';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const root = process.env.TRANSFORMER_ROOT || new URL('../..', import.meta.url).pathname;
const source = readFileSync(new URL('../fixtures/overlaid-image-link.html', import.meta.url), 'utf8');
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: source, encoding: 'utf8' }));
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const core = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const cases = ['Inline', 'Fill', 'Row', 'Capped', 'Middle', 'Layer'];
const browser = await launchHeadlessChrome(chromium);
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1400 } });
    const measured = {};
    for (const mode of ['source', 'frontend', 'editor']) {
        // The editor renders a linked image's anchor inline and click-through and gives each block root its list class.
        const markup = mode === 'editor'
            ? result.serialized_blocks.replaceAll('<a ', '<a style="pointer-events:none;display:inline" ').replaceAll('class="wp-block-', 'tabindex="0" class="block-editor-block-list__block wp-block-').replaceAll('<p class="', '<p tabindex="0" contenteditable="true" class="block-editor-block-list__block ')
            : result.serialized_blocks;
        await page.setContent(mode === 'source' ? source : `<!doctype html><style>${core}${css}</style><body class="${mode === 'editor' ? 'editor-styles-wrapper' : ''}">${markup}</body>`);
        measured[mode] = await page.evaluate(names => names.map(name => {
            const image = document.querySelector(`img[alt="${name}"]`);
            const area = image.closest('.box').getBoundingClientRect();
            const { x, y, width, height } = image.getBoundingClientRect();
            const hit = (left, top) => document.elementFromPoint(left, top);
            const link = document.querySelector(`a[href$="/${name.toLowerCase()}"]`);
            link.focus();
            return {
                box: [x - area.x, y - area.y, width, height, area.width, area.height],
                corners: [[2, 2], [area.width - 2, 2], [2, area.height - 2], [area.width - 2, area.height - 2]]
                    .map(([dx, dy]) => hit(area.x + dx, area.y + dy)?.closest('a')?.getAttribute('href') ?? null),
                beside: hit(area.right + 20, area.y + area.height / 2)?.closest('a')?.getAttribute('href') ?? null,
                focusable: document.activeElement === link,
                block: hit(x + width / 2, y + height / 2)?.closest('.block-editor-block-list__block')?.tagName ?? null,
            };
        }), cases);
        if (mode === 'editor') continue;
        // The hover tint paints over the image, as the source link's did.
        for (const [i, name] of cases.entries()) {
            const { x, y, width, height } = await page.locator(`img[alt="${name}"]`).boundingBox();
            await page.mouse.move(x + 5, y + 5);
            const shot = await page.screenshot({ clip: { x: Math.ceil(x), y: Math.ceil(y), width: Math.floor(width) - 1, height: Math.floor(height) - 1 } });
            measured[mode][i].hover = await page.evaluate(async bytes => {
                const bitmap = await createImageBitmap(new Blob([new Uint8Array(bytes)]));
                const context = new OffscreenCanvas(bitmap.width, bitmap.height).getContext('2d');
                context.drawImage(bitmap, 0, 0);
                return [...context.getImageData(bitmap.width >> 1, bitmap.height >> 1, 1, 1).data];
            }, [...shot]);
        }
    }
    console.log(JSON.stringify(measured));
    cases.forEach((name, i) => {
        const expected = measured.source[i];
        measured.frontend[i].box.forEach((value, axis) => assert.ok(Math.abs(value - expected.box[axis]) < 1, `${name}: front-end geometry ${measured.frontend[i].box} matches source ${expected.box}`));
        assert.deepEqual(measured.frontend[i].corners, expected.corners, `${name}: the whole source area still links`);
        assert.equal(measured.frontend[i].beside, expected.beside, `${name}: nothing beside that area links`);
        assert.deepEqual(measured.frontend[i].hover, expected.hover, `${name}: the hover tint still paints over the image`);
        assert.ok(measured.frontend[i].focusable, `${name}: the link takes keyboard focus`);
        assert.equal(measured.editor[i].block, 'FIGURE', `${name}: an editor click reaches the image block`);
    });
    console.log('Overlaid image link geometry, link area and editor selection passed.');
} finally {
    await browser.close();
}
