import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
// A BigCommerce Stencil category page: the logo link holds a relative
// container whose padding sizes the box, with the logo absolutely positioned
// inside; each product card stacks two absolutely positioned slider images.
// The global `img{display:inline-block;max-width:100%}` names positioned images
// alone, so it moves onto the figures of the card images. The logo's container,
// not its image, became a figure; that box must stay the container's block box.
// An inline-block figure shrinks to its out-of-flow content and collapses to 0.
// A shared header part lowered from another page carries none of this page's
// semantic markers, and its logo figure must keep that box all the same.
const svg = `data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="250" height="75"><rect width="250" height="75" fill="#123"/></svg>')}`;
const html = `<style>body{margin:0}img{display:inline-block;height:auto;max-width:100%;vertical-align:middle}`
    + `.header-logo{width:368px}.header-logo a{display:inline-block;width:100%;line-height:1}`
    + `.header-logo-image-container{position:relative}.header-logo-image-container:after{content:'';display:block;padding-bottom:100px}`
    + `.header-logo-image{position:absolute;top:0;bottom:0;left:0;right:0;margin:auto}`
    + `.card-img-container{position:relative;max-width:200px}.card-img-container:after{content:'';display:block;padding-bottom:100%}.card-image{position:absolute;top:0;bottom:0;left:0;right:0;margin:auto;width:100%}.card-image.last{opacity:0}</style>`
    + `<header><div class="header-logo"><a class="header-logo__link" href="/"><div class="header-logo-image-container"><img class="header-logo-image" src="${svg}" alt="Logo"></div></a></div></header>`
    + `<main><article class="card"><figure class="card-figure"><a href="/p/"><div class="card-img-container"><img class="card-image first" src="${svg}" alt="Drive"><img class="card-image last" src="${svg}" alt="Drive back"></div></a></figure></article></main>`;
const result = JSON.parse(execFileSync('php', ['-r', php, root, html], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const core = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const measure = () => page.evaluate(() => Object.fromEntries(['Logo', 'Drive'].map(alt => [alt, (rect => ({ x: rect.x, y: rect.y, width: rect.width, height: rect.height }))(document.querySelector(`img[alt="${alt}"]`).getBoundingClientRect())])));
    await page.setContent(`<!doctype html>${html}`);
    const source = await measure();
    await page.setContent(`<!doctype html><style>body{margin:0}</style><style>${core}</style><style>${css}</style>${result.serialized_blocks}`);
    const candidate = await measure();
    const shared = result.serialized_blocks.replace(/\s*blocks-engine-semantic-[\w-]+/g, '');
    await page.setContent(`<!doctype html><style>body{margin:0}</style><style>${core}</style><style>${css}</style>${shared}`);
    const sharedFigure = await page.evaluate(() => document.querySelector('img[alt="Logo"]').closest('figure').getBoundingClientRect().width);
    console.log(JSON.stringify({ source, candidate, sharedFigure }));
    assert.equal(source.Logo.width, 250, 'the source logo paints at its intrinsic width');
    assert.deepEqual(candidate.Logo, source.Logo, 'the positioned logo keeps its container box');
    assert.equal(sharedFigure, 368, 'a logo figure without the page markers keeps the container box');
} finally {
    await browser.close();
}
