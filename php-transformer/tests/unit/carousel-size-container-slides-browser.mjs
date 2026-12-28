import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
// A slideshow whose photos are cropped in units of the slide they fill, as a
// focal-point crop is captured. The slide has to stay the images' container.
const photo = fill => `data:image/svg+xml,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="1280" height="853"><rect width="1280" height="853" fill="${fill}"/></svg>`)}`;
const slides = ['#468', '#846'].map((fill, index) => `<div class="slide fill${index ? '' : ' active'}" data-crop="" style="opacity:${index ? 0 : 1};z-index:${index ? 1 : 2};overflow:hidden"><img class="thumb" data-crop="1280x853" src="${photo(fill)}" alt="Photo ${index + 1}" style="position:relative;width:100%;height:100.1%"></div>`).join('');
const html = '<style>body{margin:0}.box{position:relative;width:700px}.stack{position:relative;height:300px}.fill{position:absolute;top:0;left:0;width:100%;height:100%}'
    + '.fill[data-crop=""]{container-type:size}.fill>img[data-crop]{max-width:none!important}'
    + '.fill>img[data-crop="1280x853"]{width:max(100cqw,150.059cqh)!important;height:max(100cqh,66.6406cqw)!important;top:calc(.2*(100cqh - max(100cqh,66.6406cqw)))!important}'
    + '.arrow{position:absolute;top:45%;z-index:999}.previous{left:0}.next{right:0}</style>'
    + `<main><div class="box gallery-slideshow"><div class="stack gallery">${slides}</div><a class="arrow previous" role="button" tabindex="0" aria-label="Previous Slide"></a><a class="arrow next" role="button" tabindex="0" aria-label="Next Slide"></a></div><p>After</p></main>`;
const result = JSON.parse(execFileSync('php', ['-r', php, root, html], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
const css = [...result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content),
    ...(result.source_reports.generated_blocks ?? []).flatMap(block => Object.entries(block.assets ?? {}).filter(([name]) => name.endsWith('.css')).map(([, content]) => content))].join('\n');
assert.match(result.serialized_blocks, /authored-carousel--slideshow/);
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1000, height: 800 } });
    const images = () => page.evaluate(async () => {
        await Promise.all([...document.images].map(img => img.decode()));
        return [...document.images].map(img => {
            const { x, y, width, height } = img.getBoundingClientRect();
            return { box: [x, y, width, height].map(Math.round), shown: img.checkVisibility({ opacityProperty: true, visibilityProperty: true }) };
        });
    });
    await page.setContent(`<!doctype html>${html}`);
    const source = await images();
    await page.setContent(`<!doctype html><style>body{margin:0}${css}</style>${result.serialized_blocks}`);
    const copy = await images();
    assert.deepEqual(copy, source, 'every photo keeps the crop of the slide it fills');
    await page.evaluate(() => {
        const [first, second] = document.querySelector('.blocks-engine-authored-carousel__track').children;
        first.classList.remove('blocks-engine-authored-carousel__slide--active');
        second.classList.add('blocks-engine-authored-carousel__slide--active');
    });
    await page.waitForTimeout(500);
    const next = await images();
    assert.deepEqual(next.map(image => image.shown), [false, true], 'the next photo takes the first one\'s place');
    assert.deepEqual(next[1].box, source[0].box, 'and its crop');
} finally {
    await browser.close();
}
console.log('carousel-size-container-slides-browser: OK');
