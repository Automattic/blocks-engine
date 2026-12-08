import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
// A full-width cover image whose inline height is a viewport expression that
// core/image cannot store as its own height attribute. The saved image keeps
// `width:100%` natively, so core writes `height:auto` inline beside it; the
// carried source height has to outrank that inline value or the image falls
// back to the file's aspect ratio.
const photo = `data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="720" height="720"><rect width="720" height="720" fill="#a33"/><circle cx="360" cy="360" r="200" fill="#fd2"/></svg>')}`;
const html = `<style>body{margin:0}</style><main><div class="media"><img src="${photo}" alt="" style="object-fit: cover;width: 100%;height: max(455px, 50vw)"></div><p>After</p></main>`;
const result = JSON.parse(execFileSync('php', ['-r', php, root, html], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
const core = '.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}';
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    for (const width of [390, 768, 1440]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        const measure = () => page.locator('img').evaluate(async img => {
            await img.decode();
            const box = img.getBoundingClientRect();
            return { width: Math.round(box.width), height: Math.round(box.height) };
        });
        await page.setContent(`<!doctype html>${html}`);
        const source = await measure();
        await page.setContent(`<!doctype html><style>body{margin:0}${core}${css}</style>${result.serialized_blocks}`);
        const candidate = await measure();
        console.log(JSON.stringify({ width, source, candidate }));
        assert.deepEqual(source, { width, height: Math.max(455, width / 2) });
        assert.deepEqual(candidate, source, `the inline viewport height survives core's height:auto at ${width}px`);
        await page.close();
    }
} finally {
    await browser.close();
}
