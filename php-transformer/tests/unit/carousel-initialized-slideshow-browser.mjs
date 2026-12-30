import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
// The slider's own CSS hides its slides until the slider root carries a ready
// class. The rebuilt slideshow keeps the slides' classes, so its root must keep
// the root's classes too, or every slide stays display:none.
const php = 'require $argv[1]."/vendor/autoload.php"; $files = require $argv[1]."/tests/fixtures/initialized-slideshow.php";'
    + ' $projection = (new Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\CapturedDialogProjector())->project($files);'
    + ' echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($projection["files"][0]["content"])->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', php, root], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
const carousel = result.source_reports.generated_blocks.find(block => /authored-carousel$/.test(block.block_json?.name ?? ''));
assert.ok(carousel, 'the slider compiles to an authored carousel');
assert.equal(result.serialized_blocks.match(/<!-- wp:custom\/authored-carousel /g)?.length, 1, 'the slider is one carousel');
const css = [...result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content),
    ...Object.entries(carousel.assets ?? {}).filter(([name]) => name.endsWith('.css')).map(([, content]) => content)].join('\n');
// The emitted runtime runs with its Interactivity API scope supplied by a
// small adapter, so this regression needs no running WordPress server.
const view = carousel.view_js.replace(/^import .*?;\s*/, '');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    for (const { width, visible } of [{ width: 1440, visible: 2 }, { width: 390, visible: 1 }]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await page.setContent(`<!doctype html><style>${css}</style>${result.serialized_blocks}`);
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
            const box = element.getBoundingClientRect();
            return {
                x: Math.round(box.x), width: Math.round(box.width), height: Math.round(box.height),
                previous: element.querySelectorAll('[data-carousel-previous]').length,
                next: element.querySelectorAll('[data-carousel-next]').length,
                buttons: element.querySelectorAll('button').length,
                painted: [...element.querySelector('.blocks-engine-authored-carousel__track').children].flatMap((slide, index) => {
                    const slideBox = slide.getBoundingClientRect();
                    return slideBox.width > 0 && slideBox.height > 0 && 'visible' === getComputedStyle(slide).visibility ? [index] : [];
                }),
            };
        });
        const initial = await state();
        console.log(JSON.stringify({ viewport: width, ...initial }));
        const frames = first => Array.from({ length: visible }, (_, offset) => first + offset);
        assert.deepEqual(initial.painted, frames(0), `the first view paints at ${width}`);
        assert.ok(initial.height >= 200, `the carousel is as tall as its slides at ${width}: ${initial.height}`);
        assert.deepEqual([initial.x, initial.width], [0, width], 'the captured track offset and width stay out');
        assert.notEqual(initial.height, 317, 'the captured root height stays out');
        assert.deepEqual([initial.previous, initial.next, initial.buttons], [1, 1, 2], 'one pair of controls');
        await page.evaluate(() => window.carouselRuntime.actions.next());
        assert.deepEqual((await state()).painted, frames(1), `next pages one frame at ${width}`);
        await page.close();
    }
} finally {
    await browser.close();
}
