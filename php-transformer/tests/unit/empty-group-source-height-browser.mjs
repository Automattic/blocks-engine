// An empty source box that states a height keeps it in the editor. Core shows
// an empty Group as its variation picker, whose height must not take its place.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const root = new URL('../..', import.meta.url).pathname;
const html = `<style>
.gap{min-height:300px}@media(max-width:600px){.gap{min-height:120px}}
.hero{position:relative;height:90px}.tint{position:absolute;inset:0;background:#123}
.plain{border-top:2px solid #888}
.row{display:flex}.column{display:flex;flex-direction:column}
.tall{min-height:80px}
</style><main><section class="hero"><div class="tint"></div><p>Hours</p></section><section class="gap"></section><div style="min-height:200px;background:#eee" class="inline"></div><div class="plain"></div>
<div class="row"><p>Left</p><div id="live" class="tall"></div></div><div class="column"><p>Top</p><div id="stacked"></div></div><p>After</p></main>`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN), array("runtime_dom_selectors" => array("#live", "#stacked")))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8' }));
const css = editor => result.assets.filter(asset => asset.kind === 'css' && (editor || asset.stylesheet_target !== 'editor')).map(asset => asset.content).join('\n');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    for (const [width, gap] of [[1280, 300], [390, 120]]) {
        await page.setViewportSize({ width, height: 800 });
        const heights = () => page.evaluate(() => Object.fromEntries(['.gap', '.inline', '.tint', '.plain', '#live', '#stacked'].map(name => [name, document.querySelector(name).getBoundingClientRect().height])));
        await page.setContent(`<style>${css(false)}</style>${result.serialized_blocks}`);
        const published = await heights();
        assert.deepEqual([published['.gap'], published['.inline'], published['.tint'], published['.plain'], published['#live']], [gap, 200, 90, 2, 80], `published heights at ${width}`);

        await page.setContent(`<style>.components-placeholder{min-height:200px}</style><style>${css(true)}</style><div class="editor-styles-wrapper">${result.serialized_blocks}</div>`);
        // Core's markup for an empty Group in the editor.
        await page.evaluate(() => {
            for (const group of document.querySelectorAll('.wp-block-group')) {
                group.classList.add('block-editor-block-list__block');
                if (group.childElementCount) continue;
                group.classList.add('wp-block-group__placeholder');
                group.innerHTML = '<div class="components-placeholder is-large"></div>';
                const transport = document.createElement('div');
                group.replaceWith(transport);
                transport.append(group);
            }
        });
        const { '#stacked': label, ...edited } = await heights();
        const { '#stacked': _, ...expected } = published;
        assert.deepEqual(edited, expected, `editor heights at ${width}`);
        assert.ok(label > 10, `a script's empty target keeps room for its label (${label}px)`);
    }
    console.log('empty group source height passed');
} finally {
    await browser.close();
}
