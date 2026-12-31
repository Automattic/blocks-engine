import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
// An inline drawing that fills a frame becomes an image. The drawing's own
// preserveAspectRatio places it in the frame, so the image must not fit it again.
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress wp-includes/css/dist/block-library/style.min.css');
const core = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const artwork = '<path d="M0 0h100v78H0z" fill="#a33"/><path d="M20 20h60v8H20zM20 36h60v8H20zM20 52h60v8H20z" fill="#112"/>';
const page = (attributes, fill, linked) => `<style>body{margin:0;background:#dde}.lead{height:1.75px}.frame{position:relative;width:300px;height:80px}.art{position:absolute;inset:0}${fill}</style>`
    + `<main><div class="lead"></div><div class="frame">${linked ? '<a href="/about/">' : ''}<div class="art"><svg ${attributes}>${artwork}</svg></div>${linked ? '</a>' : ''}</div></main>`;
const fill = '.art svg{position:absolute;inset:0;width:100%;height:100%}';
const phoneFill = `.art svg{position:absolute;inset:0;width:50px;height:40px}@media (max-width:500px){.art svg{width:100%;height:100%}}`;
const viewBox = 'viewBox="0 0 100 78"';
const cases = {
    'whole drawing at a fractional position': [`${viewBox} preserveAspectRatio="xMidYMid meet"`, fill],
    'default fit': [viewBox, fill],
    'drawing that covers its frame': [`${viewBox} preserveAspectRatio="xMidYMid slice"`, fill],
    'drawing stretched to its frame': [`${viewBox} preserveAspectRatio="none"`, fill],
    'linked drawing that covers its frame': [`${viewBox} preserveAspectRatio="xMidYMid slice"`, fill, true],
    'drawing that covers its frame on phones only': [`${viewBox} preserveAspectRatio="xMidYMid slice"`, phoneFill],
};
const compile = html => {
    const result = JSON.parse(execFileSync('php', ['-r', php, root, html], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
    const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
    return { blocks: result.serialized_blocks, drawings: result.assets.filter(asset => asset.kind === 'svg'), css };
};
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const context = await browser.newContext({ viewport: { width: 390, height: 120 }, deviceScaleFactor: 3 });
    const tab = await context.newPage();
    const files = new Map();
    await context.route('http://site.test/**', route => {
        const body = files.get(new URL(route.request().url()).pathname);
        return body ? route.fulfill(body) : route.fulfill({ status: 404, body: '' });
    });
    const paint = async body => {
        files.set('/', { contentType: 'text/html', body: `<!doctype html>${body}` });
        await tab.goto('http://site.test/');
        return (await tab.screenshot()).toString('base64');
    };
    const differing = (before, after) => tab.evaluate(async images => {
        const [a, b] = await Promise.all(images.map(async data => {
            const bitmap = await createImageBitmap(await (await fetch(`data:image/png;base64,${data}`)).blob());
            const canvas = new OffscreenCanvas(bitmap.width, bitmap.height).getContext('2d');
            canvas.drawImage(bitmap, 0, 0);
            return canvas.getImageData(0, 0, bitmap.width, bitmap.height).data;
        }));
        let count = 0;
        for (let i = 0; i < a.length; i += 4) if (Math.abs(a[i] - b[i]) + Math.abs(a[i + 1] - b[i + 1]) + Math.abs(a[i + 2] - b[i + 2]) > 60) count++;
        return count;
    }, [before, after]);
    const imported = ({ blocks, drawings, css }, replacement) => {
        for (const { source_url: url, content } of drawings) {
            const path = `/${url.split('/').pop()}`;
            files.set(path, { contentType: 'image/svg+xml', body: content });
            blocks = blocks.replaceAll(url, replacement ?? path);
        }
        return `<style>body{margin:0}</style><style>${core}</style><style>${css}</style>${blocks}`;
    };
    const failures = [];
    for (const [name, [attributes, css, linked]] of Object.entries(cases)) {
        const html = page(attributes, css, linked);
        const result = compile(html);
        assert.equal(result.drawings.length, 1, `${name}: the drawing becomes an image`);
        const count = await differing(await paint(html), await paint(imported(result)));
        console.log(JSON.stringify({ name, differingPixels: count }));
        if (count) failures.push(`${name}: ${count} pixels differ from the source`);
    }
    // A photo an owner puts in the drawing's place is shown whole, not stretched.
    files.set('/photo.svg', { contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="50" height="50"/>' });
    await paint(imported(compile(page(viewBox, fill)), '/photo.svg'));
    const fit = await tab.evaluate(() => getComputedStyle(document.querySelector('img')).objectFit);
    if (fit !== 'contain') failures.push(`a replacement photo has object-fit ${fit}`);
    assert.deepEqual(failures, []);
} finally {
    await browser.close();
}
