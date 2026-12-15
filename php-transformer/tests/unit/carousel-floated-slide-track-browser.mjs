import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const blockLibrary = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
// Author CSS assets plus the generated blocks' own style.css, as WordPress enqueues both.
const transform = `require 'vendor/autoload.php'; $r = (new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN), array())->toArray(); $css = ''; foreach ($r['assets'] ?? array() as $a) { if ('css' === ($a['kind'] ?? '')) { $css .= "\\n" . $a['content']; } } $blockCss = ''; foreach ($r['source_reports']['generated_blocks'] ?? array() as $g) { foreach ($g['assets'] ?? array() as $n => $c) { if (str_ends_with((string) $n, '.css')) { $blockCss .= "\\n" . $c; } } } echo json_encode(array('blocks' => $r['serialized_blocks'], 'css' => $css, 'blockCss' => $blockCss));`;

// A script slider frozen at rest: its slides float left inside a track the
// script sized inline to hold all of them on one row, and the clipping
// window shows three. The track's own class keeps `display:block`, so only
// that runtime width lines the floats up; the rebuilt track does not carry
// it, and the floats must not wrap into a stacked grid of every slide.
const slide = n => `<div role="listitem" class="story" aria-hidden="${n <= 3 ? 'false' : 'true'}"><a href="/story-${n}/" class="story-link"><img src="https://example.test/${n}.jpg" alt="Story ${n}"><div class="story-title">Story ${n} headline</div></a></div>`;
const source = `<!doctype html><html><head><style>
body{margin:0}
.reel{position:relative;display:block;width:900px}
.reel-window{position:relative;display:block;overflow:hidden}
.reel-track{position:relative;display:block}
.story{float:left;width:300px}
.story img{display:block;width:100%;height:200px}
</style></head><body><div role="list" class="reel slider"><button class="reel-prev" aria-label="Previous" type="button">Previous</button><div class="reel-window"><div class="reel-track" style="width:1800px;transform:translate3d(0px,0px,0px)">${[1, 2, 3, 4, 5, 6].map(slide).join('')}</div></div><button class="reel-next" aria-label="Next" type="button">Next</button></div></body></html>`;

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
        height: Math.round(document.documentElement.scrollHeight),
    };
});

const browser = await chromium.launch({headless: true});
try {
    const result = JSON.parse(execFileSync('php', ['-r', transform], {input: source, encoding: 'utf8'}));
    const page = await browser.newPage({viewport: {width: 1440, height: 200}});
    await page.route('https://example.test/**', route => route.fulfill({contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="800"/>'}));
    await page.setContent(source);
    const expected = await measure(page);
    // WordPress prints core and block styles before the theme's generated CSS.
    await page.setContent(`<style>body{margin:0}${blockLibrary}</style><style>${result.blockCss}</style><style>${result.css}</style>${result.blocks}`);
    const actual = await measure(page);
    console.log(JSON.stringify({expected, actual}));
    assert.ok(result.blocks.includes('authored-carousel'), 'the slider stays a carousel');
    assert.equal(expected.rows, 1, 'the source shows its slides on one row');
    assert.equal(actual.slides, expected.slides, 'every slide is kept');
    assert.equal(actual.rows, 1, 'the floated slides stay on one track row');
    assert.deepEqual(actual.visibleSlides, expected.visibleSlides, 'the window shows the slides the source showed');
    assert.ok(actual.height < expected.height * 1.5, `the page keeps the source height (${actual.height}px vs ${expected.height}px)`);
    await page.close();
} finally {
    await browser.close();
}
