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
    // A card that hides its overflow does not cut its panel, also after a scroll.
    await page.addStyleTag({ content: 'main > div { height: 40px; overflow: hidden } body { min-height: 3000px }' });
    await page.locator('#more-1').click(); // Closes it from above.
    await page.locator('#more-1').click();
    for (const scroll of [0, 60]) {
      await page.evaluate(top => new Promise(done => { scrollTo(0, top); requestAnimationFrame(() => requestAnimationFrame(done)); }), scroll);
      assert.deepEqual(await offset(1), [-205, 29], `${width}: the panel follows its control`);
      assert.ok(await page.evaluate(() => {
        const panel = document.getElementById('panel-1'), { left, top } = panel.getBoundingClientRect();
        return panel.contains(document.elementFromPoint(left + 4, top + 4));
      }), `${width}: the panel is not cut off`);
    }
    await page.close();
  }
} finally {
  await browser.close();
}
console.log('Captured dropdown trigger anchor browser contract passed');
