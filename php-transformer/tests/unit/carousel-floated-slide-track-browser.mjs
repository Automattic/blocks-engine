import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const blockLibrary = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
// Author CSS assets plus the generated blocks' own style.css, as WordPress enqueues both.
const transform = `require 'vendor/autoload.php'; $r = (new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN), array())->toArray(); $css = ''; foreach ($r['assets'] ?? array() as $a) { if ('css' === ($a['kind'] ?? '')) { $css .= "\\n" . $a['content']; } } $blockCss = ''; $script = ''; foreach ($r['source_reports']['generated_blocks'] ?? array() as $g) { foreach ($g['assets'] ?? array() as $n => $c) { if (str_ends_with((string) $n, '.css')) { $blockCss .= "\\n" . $c; } } $script .= $g['view_js'] ?? ''; } echo json_encode(array('blocks' => $r['serialized_blocks'], 'css' => $css, 'blockCss' => $blockCss, 'script' => $script));`;

// A script slider frozen at rest: its slides float left inside a track the
// script sized inline to hold all of them on one row, and the clipping
// window shows three. The track's own class keeps `display:block`, so only
// that runtime width lines the floats up; the rebuilt track does not carry
// it, and the floats must not wrap into a stacked grid of every slide.
const slide = (n, attributes = '') => `<div role="listitem" class="story" aria-hidden="${n <= 3 ? 'false' : 'true'}"${attributes}><a href="/story-${n}/" class="story-link"><img src="https://example.test/${n}.jpg" alt="Story ${n}"><div class="story-title">Story ${n} headline</div></a></div>`;
const slider = (css, track, slides) => `<!doctype html><html><head><style>
body{margin:0}
.reel{position:relative;display:block;width:900px}
.reel-window{position:relative;display:block;overflow:hidden}
.reel-track{position:relative;display:block}
.story img{display:block;width:100%;height:200px}
${css}
</style></head><body><div role="list" class="reel slider"><button class="reel-prev" aria-label="Previous" type="button">Previous</button><div class="reel-window"><div class="reel-track"${track}>${slides.join('')}</div></div><button class="reel-next" aria-label="Next" type="button">Next</button></div></body></html>`;
const cases = {
    'inline runtime track width': {edgeToEdge: false, source: slider('.story{float:left;width:300px}', ' style="width:1800px;transform:translate3d(0px,0px,0px)"', [1, 2, 3, 4, 5, 6].map(n => slide(n)))},
    // The capture froze the runtime geometry: the track's width is an
    // important rule addressed to an attribute only the track has, and every
    // slide keeps the width the script measured inline. The slides' own rule
    // only adds gutters, so the source slides sit edge to edge. The rebuilt
    // track is a grid that owns these sizes: the track fills its window, the
    // columns leave no gap the slides do not have, and each slide fills its
    // column. The window then shows three slides as the source did, not one
    // wide column or a fourth slide peeking in at the edge.
    'runtime widths frozen into rules': {edgeToEdge: true, source: slider('.story{float:left;box-sizing:border-box;padding-left:10px;padding-right:10px}\n[data-frozen-width="track"]{width:5400px!important}', ' data-frozen-width="track" style="transform:translate3d(0px,0px,0px)"', [1, 2, 3, 4, 5, 6].map(n => slide(n, ' style="width:300px"')))},
};

const measure = page => page.evaluate(() => {
    // The painted part of a box: its rect clipped by every clipping ancestor and the viewport.
    const visible = element => {
        let {left, top, right, bottom} = element.getBoundingClientRect();
        for (let node = element.parentElement; node; node = node.parentElement) {
            if ('visible' === getComputedStyle(node).overflowX) continue;
            const clip = node.getBoundingClientRect();
            left = Math.max(left, clip.left); right = Math.min(right, clip.right);
            top = Math.max(top, clip.top); bottom = Math.min(bottom, clip.bottom);
        }
        left = Math.max(left, 0); right = Math.min(right, innerWidth);
        return right - left > 4 && bottom - top > 4;
    };
    const images = [...document.images].filter(image => /^Story /.test(image.alt));
    return {
        slides: images.length,
        visibleSlides: images.filter(visible).map(image => image.alt),
        rows: new Set(images.map(image => Math.round(image.getBoundingClientRect().top))).size,
        widths: images.map(image => Math.round(image.closest('[role="listitem"], .blocks-engine-authored-carousel__track > *').getBoundingClientRect().width)),
        height: Math.round(document.documentElement.scrollHeight),
    };
});

const browser = await chromium.launch({headless: true});
try {
    for (const [name, {edgeToEdge, source}] of Object.entries(cases)) {
        const result = JSON.parse(execFileSync('php', ['-r', transform], {input: source, encoding: 'utf8'}));
        const page = await browser.newPage({viewport: {width: 1440, height: 200}});
        await page.route('https://example.test/**', route => route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="800"/>'}));
        await page.setContent(source);
        const expected = await measure(page);
        // WordPress prints core and block styles before the theme's generated CSS.
        await page.setContent(`<style>body{margin:0}${blockLibrary}</style><style>${result.blockCss}</style><style>${result.css}</style>${result.blocks}`);
        const actual = await measure(page);
        console.log(JSON.stringify({name, expected, actual}));
        assert.ok(result.blocks.includes('authored-carousel'), `${name}: the slider stays a carousel`);
        assert.equal(expected.rows, 1, `${name}: the source shows its slides on one row`);
        assert.equal(actual.slides, expected.slides, `${name}: every slide is kept`);
        assert.equal(actual.rows, 1, `${name}: the floated slides stay on one track row`);
        assert.deepEqual(actual.visibleSlides, expected.visibleSlides, `${name}: the window shows the slides the source showed`);
        assert.ok(actual.widths.every(width => width === actual.widths[0] && width <= 900 / expected.visibleSlides.length), `${name}: every slide fits its column: ${actual.widths}`);
        if (edgeToEdge) {
            // Slides that carry their own gutters sit edge to edge, as in the source.
            assert.deepEqual(actual.widths, expected.widths, `${name}: each slide keeps the source slide width`);
        }
        assert.ok(actual.height < expected.height * 1.5, `${name}: the page keeps the source height (${actual.height}px vs ${expected.height}px)`);
        await page.close();
    }

    // Slides with more or less text, scaled about their centre, the centred one
    // larger. Floats are as tall as their content, and a percentage height has
    // no basis in the track; flex items and authored heights are equal.
    const heights = [20, 80, 50, 30, 60, 40];
    const scaled = (css, track = '') => slider(`.story{float:left;width:300px;height:100%;transform:scale(.75)}.story.is-center{transform:scale(1.2)}.story-title{overflow:hidden}${css}`, ` style="width:1800px${track}"`, heights.map((height, index) => `<div role="listitem" class="story${index < 3 ? ' is-active' : ''}${1 === index ? ' is-current is-center' : ''}" aria-hidden="${index >= 3}"><a href="/story-${index + 1}/"><img src="https://example.test/${index + 1}.jpg" alt="Story ${index + 1}"></a><div class="story-title" style="height:${height}px">Story ${index + 1} headline</div></div>`));
    const boxes = page => page.evaluate(() => [...document.images].filter(image => /^Story /.test(image.alt)).map(image => {
        const box = image.closest('.story').getBoundingClientRect();
        return [box.top, box.height].map(Math.round);
    }));
    for (const [name, source] of Object.entries({
        'content heights': scaled(''),
        'flex track': scaled('.story{height:auto}', ';display:flex'),
        'authored slide height': scaled('.story{height:320px}'),
        'authored track height': scaled('.reel-track{height:340px}'),
    })) {
        const result = JSON.parse(execFileSync('php', ['-r', transform], {input: source, encoding: 'utf8'}));
        const page = await browser.newPage({viewport: {width: 1440, height: 600}});
        await page.route('https://example.test/**', route => route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="800"/>'}));
        await page.setContent(source);
        const expected = await boxes(page);
        await page.setContent(`<style>body{margin:0}${blockLibrary}</style><style>${result.blockCss}</style><style>${result.css}</style>${result.blocks}`);
        const actual = await boxes(page);
        console.log(JSON.stringify({name, expected, actual}));
        assert.deepEqual(actual, expected, `${name}: every slide keeps its box`);
        if ('content heights' === name) {
            // Paging moves the state classes to the slides now in those places,
            // around the end and back to where they were saved.
            const marked = () => page.evaluate(() => ['is-active', 'is-current', 'is-center'].map(state => [...document.querySelectorAll('.story')].flatMap((slide, index) => slide.classList.contains(state) ? [index + 1] : [])));
            assert.ok(result.script, 'the carousel has a view script');
            await page.addScriptTag({content: `{const root = document.querySelector('[data-wp-init]'); const context = JSON.parse(root.dataset.wpContext);
const getContext = () => context, getElement = () => ({ref: root}), withScope = callback => callback; let registered;
const store = (name, definition) => (registered = definition);
${result.script.replace(/^import .*$/m, '')}
registered.callbacks.init(); window.carousel = registered.actions;}`});
            assert.deepEqual(await marked(), [[1, 2, 3], [2], [2]], 'the opening window keeps its classes');
            await page.evaluate(() => window.carousel.next());
            assert.deepEqual(await marked(), [[2, 3, 4], [3], [3]], 'Next moves them to the new window');
            await page.evaluate(() => { window.carousel.previous(); window.carousel.previous(); });
            assert.deepEqual(await marked(), [[4, 5, 6], [5], [5]], 'Previous wraps to the last window');
            await page.evaluate(() => window.carousel.next());
            assert.deepEqual(await marked(), [[1, 2, 3], [2], [2]], 'and back to the first');
        }
        await page.close();
    }
} finally {
    await browser.close();
}
