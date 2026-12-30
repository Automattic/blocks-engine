import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const blockLibrary = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const transform = `require 'vendor/autoload.php'; $r = (new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN), array())->toArray(); $css = ''; foreach ($r['assets'] ?? array() as $a) { if ('css' === ($a['kind'] ?? '')) { $css .= "\\n" . $a['content']; } } $blockCss = ''; $script = ''; foreach ($r['source_reports']['generated_blocks'] ?? array() as $g) { foreach ($g['assets'] ?? array() as $n => $c) { if (str_ends_with((string) $n, '.css')) { $blockCss .= "\\n" . $c; } } $script .= $g['view_js'] ?? ''; } echo json_encode(array('blocks' => $r['serialized_blocks'], 'css' => $css, 'blockCss' => $blockCss, 'script' => $script));`;

// The capture measured this track at three widths. Its page has no slider
// script, so a rule per width shifts the slides to the one the source opens on.
// The block's script scrolls the track there: the two must not add up.
const views = [{width: 1000, framesPerView: 3, start: 0}, {width: 700, framesPerView: 2, start: 1}, {width: 1, framesPerView: 1, start: 1}];
const slides = [1, 2, 3, 4, 5, 6].map(n => `<div class="card" aria-hidden="${n > 3}" style="width:300px"><a href="/story-${n}"><img src="https://example.test/${n}.png" alt="Story ${n}"></a><p>Story ${n}</p></div>`).join('');
const source = `<style>body{margin:0}.carousel,.window,.track{position:relative;display:block}.window{overflow:hidden}.carousel{max-width:900px}.track{width:5400px}.card{float:left;box-sizing:border-box;padding-left:10px;padding-right:10px}.card img{display:block;width:100%;height:100px}
@media (max-width:999px){.card{translate:-100% 0}}</style>
<div class="carousel" role="region" aria-label="Stories"><button class="carousel-prev" aria-label="Previous">Prev</button><div class="window"><div class="track" data-blocks-engine-capture-carousel-views='${JSON.stringify(views)}'>${slides}</div></div><button class="carousel-next" aria-label="Next">Next</button></div>`;
const result = JSON.parse(execFileSync('php', ['-r', transform], {input: source, encoding: 'utf8'}));
assert.ok(result.script, 'the carousel has a view script');
// The parts of the Interactivity API the script's start needs.
const runtime = `const root = document.querySelector('[data-wp-init]'); const context = JSON.parse(root.dataset.wpContext);
const getContext = () => context, getElement = () => ({ref: root}), withScope = callback => callback; let registered;
const store = (name, definition) => (registered = definition);
${result.script.replace(/^import .*$/m, '')}
registered.callbacks.init();`;

const onView = page => page.evaluate(() => {
    const box = document.querySelector('.blocks-engine-authored-carousel__viewport').getBoundingClientRect();
    return [...document.images].filter(image => { const {left, right} = image.getBoundingClientRect(); return right > left && left >= box.left - 2 && right <= box.right + 2; }).map(image => image.alt);
});
const browser = await chromium.launch({headless: true});
try {
    for (const [width, expected] of [[1440, ['Story 1', 'Story 2', 'Story 3']], [768, ['Story 2', 'Story 3']], [390, ['Story 2']]]) {
        const page = await browser.newPage({viewport: {width, height: 600}});
        await page.route('https://example.test/**', route => route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="800"/>'}));
        await page.setContent(`<style>${blockLibrary}</style><style>${result.blockCss}</style><style>${result.css}</style>${result.blocks}`);
        assert.deepEqual(await onView(page), expected, `${width}px: the static page shows the captured view`);
        await page.addScriptTag({content: `{${runtime}}`});
        const actual = await onView(page);
        console.log(JSON.stringify({width, expected, actual}));
        assert.deepEqual(actual, expected, `${width}px: the running carousel opens on the captured view`);
        await page.close();
    }

    // The source raises the middle slide of three from 1000px up and no slide
    // below. The capture scopes the class to those widths and names it on the
    // view. Without the names, the block goes by what a class is called.
    const raised = (states, name) => source.replace('</style>', `.card p{margin:0;height:20px;scale:.75}@media (min-width:1000px){.card.${name} p{scale:1.2}}</style>`)
        .replace(JSON.stringify(views), JSON.stringify(views.map((view, index) => ({...view, ...(states ? {states: index ? [] : [name]} : {})}))))
        .replace(/class="card"(?=[^>]*><a href="\/story-2")/, `class="card ${name}"`);
    const scales = page => page.evaluate(() => [...document.querySelectorAll('.card p')].map(text => Number(getComputedStyle(text).scale)));
    const at = (...positions) => [1, 2, 3, 4, 5, 6].map(n => positions.includes(n) ? 1.2 : 0.75);
    for (const [label, states, name, afterNext] of [['named by the capture', true, 'at-wide-is-raised', 3], ['older capture, telling name', false, 'is-center', 3], ['older capture, other name', false, 'is-raised', 2]]) {
        const built = JSON.parse(execFileSync('php', ['-r', transform], {input: raised(states, name), encoding: 'utf8'}));
        for (const width of [1440, 768, 390]) {
            const page = await browser.newPage({viewport: {width, height: 600}});
            await page.setContent(`<style>${blockLibrary}</style><style>${built.blockCss}</style><style>${built.css}</style>${built.blocks}`);
            const wide = 1440 === width;
            assert.deepEqual(await scales(page), at(...(wide ? [2] : [])), `${label}, ${width}px: the static page`);
            await page.addScriptTag({content: `{${runtime.replace(result.script.replace(/^import .*$/m, ''), () => built.script.replace(/^import .*$/m, ''))} window.carousel = registered.actions;}`});
            assert.deepEqual(await scales(page), at(...(wide ? [2] : [])), `${label}, ${width}px: at rest`);
            await page.evaluate(() => window.carousel.next());
            const next = await scales(page);
            console.log(JSON.stringify({label, width, next}));
            assert.deepEqual(next, at(...(wide ? [afterNext] : [])), `${label}, ${width}px: after Next`);
            // The state belongs to the width, also when the window is resized.
            await page.setViewportSize({width: wide ? 390 : 1440, height: 600});
            await page.waitForTimeout(100);
            assert.equal((await scales(page)).filter(scale => 1.2 === scale).length, wide ? 0 : 1, `${label}, ${width}px: after a resize`);
            await page.close();
        }
    }
} finally {
    await browser.close();
}
console.log('Captured track views in a browser passed');
