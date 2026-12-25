// Run captured-dropdown-trigger-anchor.php first. Each control opens its panel
// at the captured offset from itself, whatever the layout.
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import assert from 'node:assert/strict';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(readFileSync(`${tmpdir()}/captured-dropdown-trigger-anchor.json`, 'utf8'));
const browser = await chromium.launch({ headless: true });
try {
  for (const [width, second] of [[1280, [-205, 29]], [390, [-16, 29]]]) {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    await page.setContent(`<!doctype html><html><head><style>${fixture.css}</style></head><body>${fixture.html}<script>${fixture.script}</script></body></html>`);
    const offset = index => page.evaluate(number => {
      const panel = document.getElementById(`panel-${number}`).getBoundingClientRect(), trigger = document.getElementById(`more-${number}`).getBoundingClientRect();
      return panel.width ? [panel.left - trigger.left, panel.top - trigger.top] : null;
    }, index);
    assert.equal(await offset(1), null, 'the panel rests closed');
    await page.locator('#more-1').click();
    assert.deepEqual(await offset(1), [-205, 29], `${width}: the panel opens at its offset from the control`);
    await page.locator('#more-1').click();
    assert.equal(await offset(1), null, 'the control closes it');
    await page.locator('#more-1').click();
    assert.deepEqual(await offset(1), [-205, 29], `${width}: reopening places it the same way`);
    await page.locator('#more-2').click();
    assert.deepEqual(await offset(2), second, `${width}: a control near the edge keeps its panel on the page`);
    await page.close();
  }
} finally {
  await browser.close();
}
console.log('Captured dropdown trigger anchor browser contract passed');
