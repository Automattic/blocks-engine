import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const blockLibrary = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
// Author CSS assets plus the generated blocks' own style.css, as WordPress enqueues both.
const transform = `require 'vendor/autoload.php'; $r = (new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN), array())->toArray(); $css = ''; foreach ($r['assets'] ?? array() as $a) { if ('css' === ($a['kind'] ?? '')) { $css .= "\\n" . $a['content']; } } $blockCss = ''; foreach ($r['source_reports']['generated_blocks'] ?? array() as $g) { foreach ($g['assets'] ?? array() as $n => $c) { if (str_ends_with((string) $n, '.css')) { $blockCss .= "\\n" . $c; } } } echo json_encode(array('blocks' => $r['serialized_blocks'], 'css' => $css, 'blockCss' => $blockCss));`;

// A looping script slider frozen at rest pads its six stories with copies:
// the last two before the originals and all six after them, each copy
// marked by one shared class. The track is translated past the two leading
// copies, so the window shows the first three originals. The copies are not
// slides: the carousel keeps six, starting at the first original. The track
// clears its floats with generated boxes, which must not take grid slots
// ahead of the first slide once the track is a grid. The runtime left two
// originals with an inline width that is a share of its 4200px track
// (300/4200): the rebuilt grid has no such track, so those slides must not
// shrink to that share of a grid column.
const share = n => (4 === n || 6 === n ? ' style="width:7.14%"' : '');
const slide = (n, copy, exposed) => `<div role="listitem" class="story${copy ? ' story-copy' : ''}" aria-hidden="${exposed ? 'false' : 'true'}"${copy ? '' : share(n)}><a href="/story-${n}/" class="story-link"><img src="https://example.test/${n}.jpg" alt="Story ${n}"><div class="story-title">Story ${n} headline</div></a></div>`;
const slides = [
    ...[5, 6].map(n => slide(n, true, false)),
    ...[1, 2, 3, 4, 5, 6].map(n => slide(n, false, n <= 3)),
    ...[1, 2, 3, 4, 5, 6].map(n => slide(n, true, false)),
];
const source = `<!doctype html><html><head><style>
body{margin:0}
.reel{position:relative;display:block;width:900px}
.reel-window{position:relative;display:block;overflow:hidden}
.reel-track{position:relative;display:block}
.reel-track:before,.reel-track:after{display:table;content:''}
.reel-track:after{clear:both}
.story{float:left;width:300px}
.story img{display:block;width:100%;height:200px}
</style></head><body><div role="list" class="reel slider"><button class="reel-prev" aria-label="Previous" type="button">Previous</button><div class="reel-window"><div class="reel-track" style="width:4200px;transform:translate3d(-600px,0px,0px)">${slides.join('')}</div></div><button class="reel-next" aria-label="Next" type="button">Next</button></div></body></html>`;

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
        stories: images.map(image => image.alt),
        visibleSlides: images.filter(visible).map(image => image.alt),
        widths: images.map(image => Math.round(image.getBoundingClientRect().width)),
    };
});

const browser = await chromium.launch({headless: true});
try {
    const result = JSON.parse(execFileSync('php', ['-r', transform], {input: source, encoding: 'utf8'}));
    const page = await browser.newPage({viewport: {width: 1440, height: 400}});
    await page.route('https://example.test/**', route => route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="800"/>'}));
    await page.setContent(source);
    const expected = await measure(page);
    // WordPress prints core and block styles before the theme's generated CSS.
    await page.setContent(`<style>body{margin:0}${blockLibrary}</style><style>${result.blockCss}</style><style>${result.css}</style>${result.blocks}`);
    const actual = await measure(page);
    const attributes = JSON.parse(result.blocks.match(/<!-- wp:[^ ]+\/authored-carousel (\{.*?\}) -->/)?.[1] ?? '{}');
    console.log(JSON.stringify({expected, actual, slideCount: attributes.slideCount, initialSlide: attributes.initialSlide}));
    assert.ok(result.blocks.includes('authored-carousel'), 'the slider stays a carousel');
    assert.deepEqual(expected.visibleSlides, ['Story 1', 'Story 2', 'Story 3'], 'the source window shows the first three originals');
    assert.equal(attributes.slideCount, 6, 'the loop copies are not slides');
    assert.deepEqual(actual.stories, ['Story 1', 'Story 2', 'Story 3', 'Story 4', 'Story 5', 'Story 6'], 'each story is one slide, in source order');
    assert.equal(attributes.initialSlide, 0, 'the carousel starts at the first original');
    assert.deepEqual(actual.visibleSlides, expected.visibleSlides, 'the window shows the slides the source showed');
    assert.ok(actual.widths.every(width => width === actual.widths[0] && width > 100), `every story keeps the slide width, not a share of the source track: ${actual.widths}`);
    await page.close();

    // A centred looping window: the slider shows three stories with the
    // current one in the middle, so at rest the window opens on the copy of
    // the last story, then the first and second originals. The current
    // story is enlarged and its neighbours shrunk by transforms. The
    // carousel must rest on the same window: the last story, then the first
    // two, at the source's positions and sizes.
    const centred = (n, copy, exposed) => slide(n, copy, exposed).replace('class="story', `class="story${!copy && 1 === n ? ' story-current' : ''}`);
    const centredSlides = [
        ...[5, 6].map(n => centred(n, true, 6 === n)),
        ...[1, 2, 3, 4, 5, 6].map(n => centred(n, false, n <= 2)),
        ...[1, 2, 3, 4, 5, 6].map(n => centred(n, true, false)),
    ];
    const centredSource = source
        .replace('.story img{', '.story{box-sizing:border-box;padding-left:10px;padding-right:10px;transform:scale(.75)}.story-current{transform:scale(1.2)}.story img{')
        .replace('translate3d(-600px,0px,0px)', 'translate3d(-300px,0px,0px)')
        .replace(slides.join(''), centredSlides.join(''));
    // Image boxes relative to the slider window, for the images painted in it.
    const geometry = page => page.evaluate(() => {
        const frame = document.querySelector('.reel-window, .blocks-engine-authored-carousel__viewport').getBoundingClientRect();
        return [...document.images].filter(image => /^Story /.test(image.alt)).map(image => {
            const rect = image.getBoundingClientRect();
            return {alt: image.alt, x: Math.round(rect.x - frame.x), width: Math.round(rect.width), right: rect.right - frame.x};
        }).filter(image => image.right > 4 && image.x < frame.width - 4).map(({alt, x, width}) => ({alt, x, width}));
    });
    const centredResult = JSON.parse(execFileSync('php', ['-r', transform], {input: centredSource, encoding: 'utf8'}));
    const centredPage = await browser.newPage({viewport: {width: 1440, height: 400}});
    await centredPage.route('https://example.test/**', route => route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="800"/>'}));
    await centredPage.setContent(centredSource);
    const centredExpected = await measure(centredPage);
    const sourceGeometry = await geometry(centredPage);
    await centredPage.setContent(`<style>body{margin:0}${blockLibrary}</style><style>${centredResult.blockCss}</style><style>${centredResult.css}</style>${centredResult.blocks}`);
    const centredActual = await measure(centredPage);
    const copyGeometry = await geometry(centredPage);
    const centredAttributes = JSON.parse(centredResult.blocks.match(/<!-- wp:[^ ]+\/authored-carousel (\{.*?\}) -->/)?.[1] ?? '{}');
    console.log(JSON.stringify({centredExpected, centredActual, sourceGeometry, copyGeometry, slideCount: centredAttributes.slideCount, initialSlide: centredAttributes.initialSlide}));
    assert.deepEqual(centredExpected.visibleSlides, ['Story 6', 'Story 1', 'Story 2'], 'the centred source window opens on the copy of the last story');
    assert.equal(centredAttributes.slideCount, 6, 'the loop copies are not slides');
    assert.deepEqual(centredActual.visibleSlides, centredExpected.visibleSlides, 'the carousel rests on the source window');
    assert.equal(centredAttributes.initialSlide, 0, 'the carousel starts at the window it rests on');
    assert.deepEqual(copyGeometry, sourceGeometry, 'the window slides keep their source positions and sizes');
    await centredPage.close();
} finally {
    await browser.close();
}
