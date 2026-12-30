import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

// A `.row > *` rule sizes every child of a flex row, native <button>s
// included. Lowered, each button sits in its own synthesized core/buttons and
// core/button wrapper, both flattened, so the link is the flex item. The
// projected rule must still reach it through those wrappers.
const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress block-library/style.min.css');
const core = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const html = `<!doctype html><html><head><meta charset="utf-8"><title>Share</title><style>
*{box-sizing:border-box}
body{margin:0;padding:0 23px;font:17px/1.65 Arial,sans-serif}
.button{display:inline-flex;align-items:center;justify-content:center;padding:12px 23px;border:1px solid #123;color:#123;text-decoration:none;min-height:48px}
.share-panel .actions{display:flex;flex-wrap:wrap;align-items:center;gap:.65rem}
.share-panel button{min-height:44px;padding:.7rem 1rem;font:inherit}
@media(max-width:480px){.share-panel .actions>*{flex:1 1 42%}}
</style></head><body><main><article><h1>A post</h1><p>Body text.</p>
<section class="share-panel"><h2>Share</h2><div class="actions">
<a class="button" href="https://x.example/">Post on X</a><a class="button" href="https://fb.example/">Facebook</a><button type="button" id="share-open">Instagram</button><button type="button" id="share-copy">Copy link</button>
</div></section></article></main></body></html>`;
const result = JSON.parse(execFileSync('php', ['-r', php, root, html], {encoding: 'utf8'}));
assert.ok(result.serialized_blocks.includes('"tagName":"button"'), 'the source <button>s lower to button-tag core/button blocks');
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
const measure = page => page.evaluate(() => [...document.querySelectorAll('a[href*="example"], button')]
	.filter(element => element.getClientRects().length)
	.map(element => {
		const rect = element.getBoundingClientRect();
		return {label: element.textContent.trim(), x: Math.round(rect.x), y: Math.round(rect.y), width: Math.round(rect.width)};
	}));
const browser = await chromium.launch({headless: true, executablePath: process.env.CHROMIUM_PATH});
try {
	for (const width of [390, 1440]) {
		const page = await browser.newPage({viewport: {width, height: 900}});
		await page.setContent(html);
		const source = await measure(page);
		await page.setContent(`<!doctype html><style>body{margin:0;padding:0 23px;font:17px/1.65 Arial,sans-serif}\n${core}\n${css}</style>${result.serialized_blocks}`);
		const candidate = await measure(page);
		assert.equal(source.length, 4);
		const rows = candidate.map(({label, x, width}) => ({label, x, width}));
		assert.deepEqual(rows, source.map(({label, x, width}) => ({label, x, width})), `share row controls keep their source boxes at ${width}px`);
		await page.close();
	}
	console.log('Universal child flattened button flex browser regression passed');
} finally {
	await browser.close();
}
