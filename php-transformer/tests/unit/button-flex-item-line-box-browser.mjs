import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

// A flex or grid item is block-level, so a link that is one sits on no line of
// text. Its core/button carrier must not put it on one: the strut of that line
// adds the parent's line height below the baseline of the inline-block link,
// which is its bottom edge when the link clips its overflow.
const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress block-library/style.min.css');
const core = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');

const base = `body{margin:0;font:16px/1.65 sans-serif}
.go,.ask{border-radius:9px;color:#fff;background:#124;text-decoration:none;padding:10px 18px}
.go{display:inline-block;overflow:hidden}`;
const cases = {
	'flex row': '.actions{display:flex;gap:10px;align-items:center}',
	'flex row, small text and little padding': '.actions{display:flex;gap:10px;align-items:center}.go,.ask{padding:1px 4px;font-size:11px;line-height:1.2}',
	'flex column, authored width': '.actions{display:flex;flex-direction:column;align-items:center;gap:10px}.actions>a{width:100%;max-width:300px;box-sizing:border-box;line-height:1.25}',
	'flex column, full width': '.actions{display:flex;flex-direction:column;gap:10px}.actions>a{width:100%;box-sizing:border-box}',
	'grid': '.actions{display:grid;grid-template-columns:1fr 1fr;align-items:start;gap:10px}',
	'column on phones, row above': '.actions{display:flex;gap:10px}@media(max-width:899px){.actions{flex-direction:column;align-items:center}}',
	'block on phones, row above': '.actions{display:block}@media(min-width:900px){.actions{display:flex;gap:10px;align-items:center}}',
};

const measure = page => page.evaluate(() => {
	const round = value => Math.round(value * 10) / 10;
	return {
		row: round(document.querySelector('.actions').getBoundingClientRect().height),
		links: [...document.querySelectorAll('.actions a')].map(link => {
			const box = link.getBoundingClientRect();
			return [box.x, box.y, box.width, box.height].map(round);
		}),
	};
});

const browser = await chromium.launch({headless: true, executablePath: process.env.CHROMIUM_PATH});
const failures = [];
try {
	for (const [name, layout] of Object.entries(cases)) {
		const html = `<!doctype html><html><head><meta charset="utf-8"><title>Plan</title><style>${base}\n${layout}</style></head><body><main><div class="actions"><a class="go" href="#a">Start now</a><a class="ask" href="#b">Ask us</a></div></main></body></html>`;
		const result = JSON.parse(execFileSync('php', ['-r', php, root, html], {encoding: 'utf8'}));
		assert.equal((result.serialized_blocks.match(/<!-- wp:button /g) || []).length, 2, `${name}: both links become native buttons`);
		const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
		// Links beside each other in block flow stack in the import: another cause.
		for (const width of name.startsWith('block') ? [1440] : [390, 768, 1440]) {
			const page = await browser.newPage({viewport: {width, height: 600}});
			await page.setContent(html);
			const source = await measure(page);
			await page.setContent(`<!doctype html><style>${core}\n${css}</style>${result.serialized_blocks}`);
			const native = await measure(page);
			await page.close();
			try {
				assert.deepEqual(native, source);
			} catch {
				failures.push(`${name} at ${width}: source ${JSON.stringify(source)}, import ${JSON.stringify(native)}`);
			}
		}
	}
} finally {
	await browser.close();
}
assert.deepEqual(failures, [], failures.join('\n'));
