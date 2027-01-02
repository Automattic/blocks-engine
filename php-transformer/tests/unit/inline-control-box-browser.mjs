import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const cwd = fileURLToPath(new URL('../../', import.meta.url));
const compile = `
require 'vendor/autoload.php';
$source = stream_get_contents(STDIN) ?: file_get_contents('tests/fixtures/inline-control-box.html');
$result = (new Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactCompiler())->compile([
    'entrypoint' => 'index.html', 'files' => ['index.html' => $source],
])->toArray();
echo json_encode(['source' => $source, 'candidate' => $result['serialized_blocks'], 'css' => implode("\\n", array_column(array_filter($result['assets'], fn ($asset) => 'css' === ($asset['kind'] ?? '') && 'editor' !== ($asset['stylesheet_target'] ?? '')), 'content'))]);
`;
const {source, candidate, css} = JSON.parse(execFileSync('php', ['-r', compile], {cwd, input: '', encoding: 'utf8'}));

const browser = await chromium.launch({headless: true, executablePath: process.env.CHROMIUM_PATH});
try {
	const page = await browser.newPage();
	const measure = async markup => {
		await page.mouse.move(0, 0);
		await page.setContent(markup);
		const row = page.locator('.step');
		const boxes = () => row.evaluate(el => Array.from(el.children, item => {
			const child = getComputedStyle(item).display === 'contents' ? item.firstElementChild : item;
			const rect = child.getBoundingClientRect();
			const style = getComputedStyle(child);
			return [rect.left - el.getBoundingClientRect().left, rect.width, rect.height, style.minWidth,
				style.paddingBottom, style.borderTopWidth, style.borderRadius, style.backgroundColor,
				style.color, style.fontFamily, style.fontSize, style.opacity];
		}));
		const rest = await boxes();
		await row.getByRole('button', {name: 'Add one'}).hover();
		return [rest, await boxes()];
	};
	for (const width of [800, 480]) {
		await page.setViewportSize({width, height: 480});
		const [sourceRest, sourceHover] = await measure(source);
		const [actualRest, actualHover] = await measure(`<style>p{margin:0}</style><style>${css}</style>${candidate}`);
		assert.equal(actualRest.length, 3);
		for (const index of [0, 2]) {
			assert.deepEqual(actualRest[index], sourceRest[index], `${width}px resting button ${index}`);
			assert.deepEqual(actualHover[index], sourceHover[index], `${width}px hovered button ${index}`);
		}
		assert.equal(actualRest[1][0], sourceRest[1][0]);
		assert.equal(actualRest[1][1], sourceRest[1][1]);
	}

	const prose = source.replace(/<ul><li>.*<\/li><\/ul>/s,
		'<p class="step" style="display:block">Before <button type="button" aria-label="Add one">+</button> after</p>');
	const compiled = JSON.parse(execFileSync('php', ['-r', compile], {cwd, input: prose, encoding: 'utf8'}));
	const measureProse = async markup => {
		await page.mouse.move(0, 0);
		await page.setContent(markup);
		const control = page.getByRole('button', {name: 'Add one'});
		const box = () => control.evaluate(el => {
			const {width, height, left} = el.getBoundingClientRect();
			const style = getComputedStyle(el);
			return [width, height, left - el.parentElement.getBoundingClientRect().left, style.backgroundColor, style.color];
		});
		const rest = await box();
		await control.hover();
		return [rest, await box()];
	};
	for (const width of [800, 480]) {
		await page.setViewportSize({width, height: 480});
		assert.deepEqual(await measureProse(`<style>${compiled.css}</style>${compiled.candidate}`), await measureProse(prose), `${width}px running text`);
	}
} finally {
	await browser.close();
}
