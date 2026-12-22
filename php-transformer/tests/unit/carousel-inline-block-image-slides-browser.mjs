import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const blockLibrary = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
// Author CSS assets plus the generated blocks' own style.css, as WordPress enqueues both.
const transform = `require 'vendor/autoload.php'; $r = (new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN), array())->toArray(); $css = ''; foreach ($r['assets'] ?? array() as $a) { if ('css' === ($a['kind'] ?? '')) { $css .= "\\n" . $a['content']; } } $blockCss = ''; foreach ($r['source_reports']['generated_blocks'] ?? array() as $g) { foreach ($g['assets'] ?? array() as $n => $c) { if (str_ends_with((string) $n, '.css')) { $blockCss .= "\\n" . $c; } } } echo json_encode(array('blocks' => $r['serialized_blocks'], 'css' => $css, 'blockCss' => $blockCss, 'view' => $r['source_reports']['generated_blocks'][0]['view_js'] ?? ''));`;

// An inline-block slider: a block-level mask that keeps its slides on one
// line (white-space:nowrap) and clips them, holding full-width inline-block
// slides that each wrap one image. The slider pages by translating every slide.
// The capture parked it on the third slide, so each slide carries the same
// pixel offset, measured at the capture width: it is paging state, and the
// carousel opens on the first slide at any width. The mask is the clipping box
// and becomes the track, so the runtime must page that box. The
// track keeps the mask's block flow, so each slide must keep its inline-block
// box: flattened to a bare block-level figure, the slides stack.
const slides = [1, 2, 3, 4, 5, 6].map(n => `<div class="slide" role="group" aria-label="${n} of 6" style="transform:translateX(-1200px);opacity:1"${3 === n ? '' : ' aria-hidden="true"'}><img class="photo" src="https://example.test/${n}.jpg" alt="Photo ${n}"></div>`).join('');
const source = `<!doctype html><html><head><style>
body{margin:0}
.slider{position:relative;width:600px;max-width:100%;text-align:center}
.slider-mask{z-index:1;white-space:nowrap;height:100%;display:block;position:relative;overflow:hidden}
.slide{vertical-align:top;white-space:normal;width:100%;height:100%;display:inline-block;position:relative}
.photo{width:100%}
.prev,.next{position:absolute;top:0;bottom:0;width:60px;z-index:3}.prev{left:0}.next{right:0}
</style></head><body><main><div class="slider" role="region" aria-label="carousel">
<div class="slider-mask">${slides}</div>
<div class="prev" role="button" aria-label="previous slide">&lsaquo;</div><div class="next" role="button" aria-label="next slide">&rsaquo;</div>
</div><p class="after">After the slider</p></main></body></html>`;

const measure = page => page.evaluate(async () => {
    await Promise.all([...document.images].map(image => image.decode().catch(() => {})));
    const images = [...document.images].filter(image => /^Photo /.test(image.alt));
    return {
        slides: images.length,
        tops: images.map(image => Math.round(image.getBoundingClientRect().top)),
        first: (rect => `${Math.round(rect.width)}x${Math.round(rect.height)}@${Math.round(rect.left)}`)(images[0].getBoundingClientRect()),
        visible: images.filter(image => { const r = image.getBoundingClientRect(); return r.right > 4 && r.left < 596 && r.width > 4; }).length,
        after: Math.round(document.querySelector('p').getBoundingClientRect().top),
    };
});

// The slides on view as `alt@x:width`, relative to the slider.
const onView = page => page.evaluate(() => {
    const box = document.querySelector('.slider').getBoundingClientRect();
    return [...document.images].map(image => [image.alt, image.getBoundingClientRect()])
        .filter(([, rect]) => rect.right > box.left + 1 && rect.left < box.right - 1)
        .map(([alt, rect]) => `${alt}@${Math.round(rect.left - box.left)}:${Math.round(rect.width)}`);
});

// Just enough of the Interactivity API to run the emitted view module.
const runtime = view => `(() => {
const root = document.querySelector('[data-wp-interactive="blocks-engine/carousel"]'), context = JSON.parse(root.dataset.wpContext);
const getContext = () => context, getElement = () => ({ref: root}), withScope = callback => callback;
const store = (name, definition) => { definition.callbacks.init(); for (const control of root.querySelectorAll('[data-wp-on--click]')) control.addEventListener('click', definition.actions[control.getAttribute('data-wp-on--click').split('.')[1]]); };
${view.replace(/^import[^;]+;/m, '')}
})()`;

const browser = await chromium.launch({executablePath: process.env.CHROME_PATH, headless: true});
try {
    const result = JSON.parse(execFileSync('php', ['-r', transform], {input: source, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024}));
    const page = await browser.newPage({viewport: {width: 1440, height: 900}});
    await page.route('https://example.test/**', route => route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="600" height="400"/>'}));
    await page.setContent(source);
    const expected = await measure(page);
    // WordPress prints core and block styles before the theme's generated CSS.
    await page.setContent(`<style>body{margin:0}${blockLibrary}</style><style>${result.blockCss}</style><style>${result.css}</style>${result.blocks}`);
    const actual = await measure(page);
    console.log(JSON.stringify({expected, actual}));
    assert.ok(result.blocks.includes('authored-carousel'), 'the slider projects to the authored carousel');
    assert.equal(actual.slides, expected.slides, 'every slide is kept');
    assert.ok(actual.tops.every(top => top === actual.tops[0]), `the slides share one row instead of stacking: ${JSON.stringify(actual.tops)}`);
    assert.equal(expected.first, '600x400@-1200', 'the capture parked the source two slides in');
    assert.equal(actual.first, '600x400@0', 'the first slide keeps its full-width source box and opens the carousel');
    assert.equal(actual.visible, expected.visible, 'the mask shows one slide at a time');
    assert.ok(Math.abs(actual.after - expected.after) <= 8, `the slider stays one slide row tall: ${JSON.stringify({expected, actual})}`);
    await page.emulateMedia({reducedMotion: 'reduce'});
    await page.addScriptTag({content: runtime(result.view)});
    for (const [width, slide] of [[1440, 600], [768, 600], [390, 390]]) {
        await page.setViewportSize({width, height: 900});
        const paged = [await onView(page)];
        for (const direction of ['next', 'next', 'previous', 'previous']) {
            await page.click(`[data-carousel-${direction}]`);
            paged.push(await onView(page));
        }
        assert.deepEqual(paged, [1, 2, 3, 2, 1].map(n => [`Photo ${n}@0:${slide}`]), `one whole slide is on view at ${width}px, and the controls page it`);
    }
    await page.close();
} finally {
    await browser.close();
}
