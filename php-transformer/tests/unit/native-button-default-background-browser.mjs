import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./native-button-default-background-fixture.php', import.meta.url))], {encoding: 'utf8'}));
assert.match(fixture.candidate, /wp:button/, 'candidate retains canonical editable core/button markup');
const browser = await chromium.launch();
try {
	const defaultTheme = ':root :where(.wp-element-button,.wp-block-button__link){background-color:rgb(50,55,60);color:#fff}:root :where(.wp-element-button,.wp-block-button__link):hover{background-color:rgb(40,45,50)}:root :where(.wp-element-button,.wp-block-button__link):focus{background-color:rgb(60,65,70)}';
	for (const width of [390, 1440]) {
		const sourcePage = await browser.newPage({viewport: {width, height: 844}});
		await sourcePage.setContent(`<style>${fixture.sourceCss}</style>${fixture.source.replace(/<link[^>]+>/, '')}`);
		const source = await sourcePage.locator('a').evaluateAll(elements => elements.map(element => getComputedStyle(element).backgroundColor));
		const page = await browser.newPage({viewport: {width, height: 844}});
		const candidateMarkup = fixture.candidate;
		await page.setContent(`<style>${defaultTheme}</style>${candidateMarkup}`);
		assert.equal(await page.locator('.wp-block-button__link').first().evaluate(element => getComputedStyle(element).backgroundColor), 'rgb(50, 55, 60)', 'reproduces the WordPress theme.json fill before engine support CSS');
		await page.addStyleTag({content: fixture.css});
		const candidate = await page.locator('.wp-block-button__link').evaluateAll(elements => elements.map(element => getComputedStyle(element).backgroundColor));
		assert.equal(source[0], 'rgba(0, 0, 0, 0)');
		assert.equal(candidate[0], source[0], `brand stays source-transparent at ${width}px`);
		assert.equal(candidate[1], 'rgb(204, 0, 0)', 'authored inline fill remains owner-controlled');
		assert.equal(candidate[2], source[2], `responsive base fill remains source-owned at ${width}px`);
		await sourcePage.locator('a').first().hover();
		await page.locator('.wp-block-button__link').first().hover();
		assert.equal(
			await page.locator('.wp-block-button__link').first().evaluate(element => getComputedStyle(element).backgroundColor),
			await sourcePage.locator('a').first().evaluate(element => getComputedStyle(element).backgroundColor),
			`unpainted brand hover remains source-transparent at ${width}px`,
		);
		await sourcePage.locator('a').first().focus();
		await page.locator('.wp-block-button__link').first().focus();
		assert.equal(
			await page.locator('.wp-block-button__link').first().evaluate(element => getComputedStyle(element).backgroundColor),
			await sourcePage.locator('a').first().evaluate(element => getComputedStyle(element).backgroundColor),
			`unpainted brand focus remains source-transparent at ${width}px`,
		);
		await sourcePage.locator('a').last().hover();
		await page.locator('a.wp-block-button__link').last().hover();
		const sourceHover = await sourcePage.locator('a').last().evaluate(element => getComputedStyle(element).backgroundColor);
		const candidateHover = await page.locator('a.wp-block-button__link').last().evaluate(element => getComputedStyle(element).backgroundColor);
		assert.equal(candidateHover, sourceHover, `responsive hover fill remains source-owned at ${width}px`);
		await sourcePage.locator('a').last().focus();
		await page.locator('a.wp-block-button__link').last().focus();
		const sourceFocus = await sourcePage.locator('a').last().evaluate(element => getComputedStyle(element).backgroundColor);
		const candidateFocus = await page.locator('a.wp-block-button__link').last().evaluate(element => getComputedStyle(element).backgroundColor);
		assert.equal(sourceFocus, 'rgb(170, 0, 170)', 'source fixture has an authored focus fill');
		assert.equal(candidateFocus, sourceFocus, `authored focus fill remains source-owned at ${width}px`);
		// A source <button> with no authored background, border or corners
		// paints the browser's own button chrome; core/button must keep it.
		const chrome = element => {
			const style = getComputedStyle(element);
			return [style.backgroundColor, style.borderTopStyle, style.borderTopWidth, style.borderTopColor, style.borderTopLeftRadius, style.color];
		};
		const sourceButton = sourcePage.locator('button.native');
		const candidateButton = page.locator('button.wp-block-button__link').first();
		await sourcePage.mouse.move(0, 0);
		await page.mouse.move(0, 0);
		await sourcePage.evaluate(() => document.activeElement?.blur());
		await page.evaluate(() => document.activeElement?.blur());
		assert.deepEqual(await candidateButton.evaluate(chrome), await sourceButton.evaluate(chrome), `native button keeps its user-agent chrome at ${width}px`);
		// Native appearance survives only without an author border radius,
		// which no computed value shows; compare the painted control.
		assert.equal(
			Buffer.compare(await candidateButton.screenshot(), await sourceButton.screenshot()),
			0,
			`native button paints the same control at ${width}px`,
		);
		// An authored radius, border or colour leaves the other families,
		// including the `buttonface` fill, to the user-agent stylesheet.
		const sourceStack = await sourcePage.locator('.stack button, .stack input[type="button"]').evaluateAll(elements => elements.map(element => {
			const style = getComputedStyle(element);
			return [style.backgroundColor, style.color, style.borderTopStyle, style.borderTopWidth, style.borderTopLeftRadius];
		}));
		const candidateStack = await page.locator('button.wp-block-button__link').evaluateAll(elements => elements.slice(1).map(element => {
			const style = getComputedStyle(element);
			return [style.backgroundColor, style.color, style.borderTopStyle, style.borderTopWidth, style.borderTopLeftRadius];
		}));
		assert.deepEqual(candidateStack, sourceStack, `partly styled buttons keep their user-agent fill and border at ${width}px`);
		await sourcePage.close();
		await page.close();
	}
	console.log('Native button default background browser regression passed');
} finally {
	await browser.close();
}
