import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

// A button's text follows the source alignment at every width, including one
// that only applies under a media condition, whether the link or an ancestor
// states it. The owner's own text alignment still wins over the imported one.
const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = new URL('../..', import.meta.url).pathname;
const php = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($argv[2])->toArray());';
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress block-library/style.min.css');
const core = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');

const base = `body{margin:0;font:16px/1.65 sans-serif}.actions{display:flex;gap:10px}
.go{display:inline-block;width:260px;box-sizing:border-box;border-radius:9px;color:#fff;background:#124;text-decoration:none;padding:10px 18px}`;
const cases = {
	'centred on phones': '@media(max-width:899px){.go{text-align:center}}',
	'centred on phones, left stated': '.go{text-align:left}@media(max-width:899px){.go{text-align:center}}',
	'centred on phones by the parent': '@media(max-width:899px){.actions{text-align:center}}',
	'link decides over a conditional parent': '.go{text-align:left}@media(max-width:899px){.actions{text-align:center}}',
	'left on phones, centred above': '.go{text-align:center}@media(max-width:899px){.go{text-align:left}}',
	'later condition wins': '@media(max-width:899px){.go{text-align:center}}@media(max-width:500px){.go{text-align:right}}',
	'centred everywhere': '.go{text-align:center}',
};

const labelX = page => page.evaluate(() => {
	const range = document.createRange();
	range.selectNodeContents(document.querySelector('.actions a'));
	return Math.round(range.getBoundingClientRect().x);
});

const browser = await chromium.launch({headless: true, executablePath: process.env.CHROMIUM_PATH});
const failures = [];
try {
	for (const [name, alignment] of Object.entries(cases)) {
		const html = `<!doctype html><html><head><meta charset="utf-8"><title>Plan</title><style>${base}\n${alignment}</style></head><body><main><div class="actions"><a class="go" href="#a">Start now</a></div></main></body></html>`;
		const result = JSON.parse(execFileSync('php', ['-r', php, root, html], {encoding: 'utf8'}));
		assert.match(result.serialized_blocks, /<!-- wp:button /, `${name}: the link becomes a native button`);
		const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
		const shell = `<!doctype html><style>${core}\n${css}</style>`;
		for (const width of [390, 768, 1440]) {
			const page = await browser.newPage({viewport: {width, height: 600}});
			await page.setContent(html);
			const source = await labelX(page);
			await page.setContent(shell + result.serialized_blocks);
			const native = await labelX(page);
			if (native !== source) failures.push(`${name} at ${width}: source label x ${source}, import ${native}`);
			// The class core/button saves for the owner's text alignment.
			for (const owner of ['left', 'right']) {
				await page.setContent(shell + result.serialized_blocks.replace(/has-text-align-\w+/g, '').replace('wp-block-button__link', `wp-block-button__link has-text-align-${owner}`));
				const chosen = await page.evaluate(() => getComputedStyle(document.querySelector('.actions a')).textAlign);
				if (chosen !== owner) failures.push(`${name} at ${width}: the owner chose ${owner}, the button shows ${chosen}`);
			}
			await page.close();
		}
	}
} finally {
	await browser.close();
}
assert.deepEqual(failures, [], failures.join('\n'));
