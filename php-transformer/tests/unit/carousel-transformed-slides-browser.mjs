import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const blockLibrary = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
// Author CSS assets plus the generated blocks' own style.css, as WordPress enqueues both.
const transform = `require 'vendor/autoload.php'; $r = (new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN), array())->toArray(); $css = ''; foreach ($r['assets'] ?? array() as $a) { if ('css' === ($a['kind'] ?? '')) { $css .= "\\n" . $a['content']; } } $blockCss = ''; foreach ($r['source_reports']['generated_blocks'] ?? array() as $g) { foreach ($g['assets'] ?? array() as $n => $c) { if (str_ends_with((string) $n, '.css')) { $blockCss .= "\\n" . $c; } } } echo json_encode(array('blocks' => $r['serialized_blocks'], 'css' => $css, 'blockCss' => $blockCss));`;

// A slider shrinks every slide with a transform, and its window gets a
// compositing transform. Both rules are written with whitespace before the
// declaration block. The carousel owns track motion, so the engine keeps
// these transforms off its track: that must still target the slide and the
// window themselves, not every element inside them.
const slide = n => `<div role="listitem" class="story"${n > 1 ? ' aria-hidden="true"' : ''}><a href="/story-${n}/"><img src="https://example.test/${n}.jpg" alt="Story ${n}"><div class="story-title">Story ${n} headline</div></a></div>`;
const source = `<!doctype html><html><head><style>
body{margin:0}
.reel{position:relative;display:block;width:900px}
.reel-window{position:relative;display:block;overflow:hidden}
.reel-track{position:relative;display:block}
.reel-track:after{display:table;content:'';clear:both}
.reel .reel-window
{
    transform: translate3d(0, 0, 0);
}
.story{float:left;width:300px}
.story {
  transform: scale(0.75);
}
.story img{display:block;width:100%;height:200px}
</style></head><body><div role="list" class="reel slider"><button class="reel-prev" aria-label="Previous" type="button">Previous</button><div class="reel-window"><div class="reel-track">${[1, 2, 3].map(slide).join('')}</div></div><button class="reel-next" aria-label="Next" type="button">Next</button></div></body></html>`;

// The drawn size of each slide image over its laid-out size: the slide's
// transform scales the first, never the second.
const measure = page => page.evaluate(() => [...document.images].filter(image => /^Story /.test(image.alt)).map(image => {
    const {width, height} = image.getBoundingClientRect();
    return [width / image.offsetWidth, height / image.offsetHeight].map(scale => Math.round(scale * 100) / 100);
}));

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
    console.log(JSON.stringify({expected, actual}));
    assert.ok(result.blocks.includes('authored-carousel'), 'the slider stays a carousel');
    assert.deepEqual(expected, [[0.75, 0.75], [0.75, 0.75], [0.75, 0.75]], 'the source draws each slide at three quarters of its box');
    assert.deepEqual(actual, expected, 'each slide image keeps the source slide scale');
    assert.doesNotMatch(result.css, /\s:not\(\.blocks-engine-authored-carousel__track\)/, 'the track guard stays on the authored element, not a descendant combinator');
    await page.close();
} finally {
    await browser.close();
}
