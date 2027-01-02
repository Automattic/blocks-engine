import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./grid-items-and-control-state.php', import.meta.url)), '--json'], {encoding: 'utf8'}));
const browser = await chromium.launch({headless: true, executablePath: process.env.CHROMIUM_PATH});
try {
	for (const width of [390, 1280]) {
		const page = await browser.newPage({viewport: {width, height: 800}});
		const measure = async (css, html) => {
			await page.mouse.move(width - 1, 790);
			await page.setContent(`<style>${css}</style>${html}`);
			await page.evaluate(() => new Promise(requestAnimationFrame));
			const items = page.locator('.tiles button,.tiles p');
			const read = element => {
				const grid = element.closest('.tiles').getBoundingClientRect();
				const rect = element.getBoundingClientRect();
				const css = getComputedStyle(element);
				return [rect.x - grid.x, rect.y - grid.y, css.borderTopWidth, css.borderTopColor, css.color, css.backgroundColor];
			};
			const controls = await items.all();
			const rest = await Promise.all(controls.map(control => control.evaluate(read)));
			const hover = [];
			for (const control of controls.slice(0, 2)) {
				await control.hover({force: true});
				hover.push(await control.evaluate(read));
			}
			const text = await page.locator('.label').evaluate(element => {
				const css = getComputedStyle(element);
				return [css.fontSize, css.fontFamily, css.letterSpacing];
			});
			return {rest, hover, text};
		};
		const source = await measure(fixture.css, fixture.body);
		const copy = await measure(fixture.styles, fixture.published);
		assert.deepEqual(copy, source, `${width}px`);
		await page.close();
	}
	console.log('Grid cells, control paint and icon label typography match at 390 and 1280px');
} finally {
	await browser.close();
}
