// Clicks the published core copy button (fixture written by copy-button-core.php)
// in Chromium: it copies the resolved payload and announces the feedback text.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const playwright = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const { chromium } = playwright.chromium ? playwright : playwright.default;
const fixture = JSON.parse(readFileSync(join(process.env.COPY_BUTTON_CORE_ARTIFACT_DIR || tmpdir(), 'copy-button-core.json'), 'utf8'));
const browser = await chromium.launch({ headless: true });
try {
	const context = await browser.newContext();
	await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: 'http://localhost' });
	const page = await context.newPage();
	await page.route('http://localhost/', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture.html }));
	await page.goto('http://localhost/');
	const button = page.getByRole('button', { name: 'Copy the text and link' });
	assert.equal(await button.count(), 1, 'the published copy control is one native button with its source name');
	const status = button.locator('.blocks-engine-copy-to-clipboard__status');
	assert.equal(await status.textContent(), '', 'the live region starts silent');
	assert.deepEqual(await status.boundingBox().then((box) => [box.width, box.height]), [1, 1], 'the live region is visually hidden');
	await button.click();
	await page.waitForFunction(() => document.querySelector('.blocks-engine-copy-to-clipboard__status').textContent === 'Copied');
	assert.equal(await page.evaluate(() => navigator.clipboard.readText()), fixture.payload, 'the click copies the resolved payload verbatim');
	assert.equal(await status.getAttribute('aria-live'), 'polite', 'the feedback is announced politely');
	assert.equal(await page.getByRole('button', { name: 'Copy the text and link' }).count(), 1, 'the accessible name stays stable while the feedback shows');
} finally {
	await browser.close();
}
console.log('Copy button core browser: passed');
