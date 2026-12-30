import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

// Converted button links keep the source control's line breaking. WordPress
// 7.0 styles `.wp-block-button__link` with `word-break:break-word`; later
// releases use `overflow-wrap:anywhere` instead. Both make every character a
// soft wrap opportunity, so a squeezed flex row of short controls shrinks each
// link below its longest word and stacks the label glyph by glyph. The source
// buttons only break between words.
const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress block-library/style.min.css');
const core = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
// The link rule of newer WordPress releases, so the test covers it whichever
// release BLOCK_LIBRARY_CSS comes from.
const newerCoreLink = '.wp-block-button__link{overflow-wrap:anywhere;word-break:normal}';

const labels = ['1. Start', '2. Profile', '3. Offerings', '4. Process & Partners', '5. Projects', '6. Notes & Courses', '7. Reach Us'];
const html = `<!doctype html><html><head><meta charset="utf-8"><title>Pills</title><style>
body{margin:0;font-family:sans-serif}
.bar{padding:10px 16px;background:#123}
.row{display:flex;align-items:center;gap:6px;overflow-x:auto;max-width:100%}
.pill{padding:4px 10px;border-radius:6px;font-size:12px;line-height:16px;background:#345;color:#fff;border:0}
</style></head><body><div class="bar"><div class="row">
${labels.map(label => `<button class="pill" type="button">${label.replace('&', '&amp;')}</button>`).join('')}
</div></div></body></html>`;

const result = JSON.parse(execFileSync('php', ['-r', php, root, html], {encoding: 'utf8'}));
assert.equal((result.serialized_blocks.match(/<!-- wp:button /g) || []).length, labels.length, 'every pill becomes a native button');
const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');

const measure = page => page.evaluate(names => names.map(name => {
	const control = [...document.querySelectorAll('button')].find(button => button.textContent.trim() === name);
	const box = control.getBoundingClientRect();
	const range = document.createRange();
	range.selectNodeContents(control);
	return {name, x: Math.round(box.x), width: Math.round(box.width), height: Math.round(box.height), lines: range.getClientRects().length};
}), labels);

const browser = await chromium.launch({headless: true, executablePath: process.env.CHROMIUM_PATH});
try {
	const page = await browser.newPage({viewport: {width: 390, height: 600}});
	await page.setContent(html);
	const source = await measure(page);
	for (const [release, coreCss] of [['BLOCK_LIBRARY_CSS', core], ['newer link rule', `${core}\n${newerCoreLink}`]]) {
		await page.setContent(`<!doctype html><style>body{margin:0;font-family:sans-serif}\n${coreCss}\n${css}</style>${result.serialized_blocks}`);
		const native = await measure(page);
		console.log(JSON.stringify({release, source, native}));
		assert.deepEqual(native, source, `${release}: converted pills keep the source widths, positions and line breaks`);
	}
} finally {
	await browser.close();
}
