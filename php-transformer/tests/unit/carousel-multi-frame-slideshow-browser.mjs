import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
// A review-card slider captured as three frames per view: the emitted runtime
// must page three visible cards, never hide every frame, and each projected
// card keeps the source card's styling (classes and author custom properties)
// without the slider runtime's inline paging geometry.
const php = 'require $argv[1]."/vendor/autoload.php"; $files = require $argv[1]."/tests/fixtures/multi-frame-slideshow.php";'
    + ' $projection = (new Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\CapturedDialogProjector())->project($files);'
    + ' echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($projection["files"][0]["content"])->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', php, root], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
assert.match(result.serialized_blocks, /"capturedViews":\[\{"width":1440,"framesPerView":3\}\]/);
// Lazy avatars the capture recorded no media for still resolve by their own
// data-src, so every card keeps its portable avatar and none is dropped.
for (const name of ['ada', 'ben', 'cleo', 'dirk', 'eva', 'finn']) {
    assert.match(result.serialized_blocks, new RegExp(`src="(?:\\.\\./)*website/assets/avatar-${name}\\.png"`), `${name}'s card keeps its portable avatar`);
}
assert.doesNotMatch(result.serialized_blocks, /example\.org|data:image\/svg/, 'no source or placeholder avatar URL survives');
const carousel = result.source_reports.generated_blocks.find(block => /authored-carousel$/.test(block.block_json?.name ?? ''));
assert.ok(carousel, 'the slider compiles to an authored carousel');
const css = [...result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content),
    ...Object.entries(carousel.assets ?? {}).filter(([name]) => name.endsWith('.css')).map(([, content]) => content)].join('\n');
// Exercise the emitted runtime with its Interactivity API scope supplied by a
// small adapter, so this regression needs no running WordPress server.
const view = carousel.view_js.replace(/^import .*?;\s*/, '');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    // Reduced motion drops the fade, so each state is measured settled.
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.setContent(`<!doctype html><style>body{margin:0}${css}</style>${result.serialized_blocks}`);
    await page.evaluate(script => {
        const element = document.querySelector('.blocks-engine-authored-carousel');
        window.carouselContext = JSON.parse(element.dataset.wpContext);
        const adapter = `const store = (_, value) => { window.carouselRuntime = value; };
            const getContext = () => window.carouselContext;
            const getElement = () => ({ ref: document.querySelector('.blocks-engine-authored-carousel') });
            const withScope = callback => callback;`;
        Function(adapter + script)();
        window.carouselRuntime.callbacks.init();
    }, view);
    const state = () => page.evaluate(() => {
        const element = document.querySelector('.blocks-engine-authored-carousel');
        const slides = [...element.querySelector('.blocks-engine-authored-carousel__track').children];
        return {
            height: Math.round(element.getBoundingClientRect().height),
            count: slides.length,
            active: slides.flatMap((slide, index) => slide.classList.contains('blocks-engine-authored-carousel__slide--active') ? [index] : []),
            painted: slides.flatMap((slide, index) => {
                const box = slide.getBoundingClientRect();
                return box.width > 0 && box.height > 0 && 'visible' === getComputedStyle(slide).visibility ? [index] : [];
            }),
            cards: slides.map(slide => {
                const box = slide.querySelector('.review-box');
                const text = slide.querySelector('.review-text');
                const style = box && getComputedStyle(box);
                return box && text ? { background: style.backgroundColor, padding: style.paddingTop, rating: style.borderLeftWidth,
                    textHeight: Math.round(text.getBoundingClientRect().height), x: Math.round(slide.getBoundingClientRect().x) } : null;
            }),
        };
    });
    const initial = await state();
    console.log(JSON.stringify({ initial }));
    assert.equal(initial.count, 6, 'every review card is a slide');
    assert.deepEqual(initial.active, [0, 1, 2], 'the first view activates three frames');
    assert.deepEqual(initial.painted, [0, 1, 2], 'the three active frames paint');
    assert.ok(initial.height > 40, `the carousel keeps the cards' height: ${initial.height}`);
    initial.cards.forEach((card, index) => {
        assert.ok(card, `card ${index} keeps its source box and text classes`);
        assert.equal(card.background, 'rgb(244, 244, 244)', `card ${index} keeps the source card background`);
        assert.equal(card.padding, '24px', `card ${index} keeps the source card padding`);
        assert.equal(card.rating, `${5 - index % 2}px`, `card ${index} keeps its --rating custom property`);
    });
    for (const index of initial.active) {
        assert.ok(initial.cards[index].textHeight <= 72, `card ${index} text keeps the source 3-line clamp: ${initial.cards[index].textHeight}px`);
    }
    const xs = initial.active.map(index => initial.cards[index].x);
    assert.ok(xs.every((x, i) => x >= 0 && (0 === i || x > xs[i - 1])), `the visible cards sit in order inside the carousel, not at the captured offsets: ${xs}`);
    await page.evaluate(() => window.carouselRuntime.actions.next());
    const next = await state();
    assert.deepEqual(next.active, [1, 2, 3], 'next pages one frame');
    assert.deepEqual(next.painted, [1, 2, 3]);
    await page.evaluate(() => window.carouselRuntime.actions.previous());
    assert.deepEqual((await state()).painted, [0, 1, 2], 'previous pages back');
} finally {
    await browser.close();
}
