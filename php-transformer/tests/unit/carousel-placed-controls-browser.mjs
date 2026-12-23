import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactCompiler())->compile(["entrypoint" => "index.html", "files" => ["index.html" => $argv[2]]])->toArray());';
const image = fill => `data:image/svg+xml,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="400" height="200"><rect width="400" height="200" fill="${fill}"/></svg>`)}`;
const slides = ['#468', '#684', '#846'].map((fill, index) => `<div class="carousel-item${index ? '' : ' active'}"><img src="${image(fill)}" alt=""></div>`).join('');
// Arrows drawn by a child element, in link controls the source stretches over the slides' edges.
const fixture = placement => `<!doctype html><html><head><title>Photos</title><style>body{margin:0}img{display:block;width:100%}.carousel{position:relative;width:400px}.carousel-inner{position:relative;overflow:hidden}.carousel-item{display:none}.carousel-item.active{display:block}
    .step{position:absolute;display:flex;align-items:center;justify-content:center;width:15%}${placement}.arrow{display:inline-block;width:20px;height:20px;background:#fff}</style></head><body><main><div id="photos" class="carousel slide" data-ride="carousel"><div class="carousel-inner">${slides}</div><a class="step step-prev" href="#photos" role="button" data-slide="prev" aria-label="Previous"><span class="arrow"></span></a><a class="step step-next" href="#photos" role="button" data-slide="next" aria-label="Next"><span class="arrow"></span></a></div></main></body></html>`;
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1000, height: 700 } });
    const boxes = () => page.evaluate(() => [...document.querySelectorAll('.step,.arrow')].map(element => { const box = element.getBoundingClientRect(); return [box.x, box.y, box.width, box.height].map(Math.round); }));
    for (const [name, placement] of Object.entries({
        'stretched over the slide edges': '.step{top:0;bottom:0}.step-prev{left:0}.step-next{right:0}',
        'raised and inset': '.step{top:20px;height:40px}.step-prev{left:30px}.step-next{right:30px}',
    })) {
        const html = fixture(placement);
        const result = JSON.parse(execFileSync('php', ['-d', 'display_errors=0', '-r', php, root, html], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
        const css = result.source_reports.companion_plugin_payload.blocks.map(block => block.assets['style.css']).join('\n') + result.source_reports.compiled_site.theme.static_css;
        assert.match(result.serialized_blocks, /authored-carousel--slideshow/);
        await page.setContent(html);
        const source = await boxes();
        await page.setContent(`<!doctype html><style>body{margin:0}${css}</style>${result.serialized_blocks}`);
        // The rebuilt block puts both controls ahead of the slides, in the source's order.
        assert.deepEqual(await boxes(), source, `controls ${name} keep their place and size`);
    }
    console.log('Carousel controls keep the place their source gives them');
} finally {
    await browser.close();
}
