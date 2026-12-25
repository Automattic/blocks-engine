// Run captured-dropdown-repeated-card.php first. Each repeated card's control
// opens the one captured panel beside itself.
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import assert from 'node:assert/strict';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(readFileSync(`${tmpdir()}/captured-dropdown-repeated-card.json`, 'utf8'));
const browser = await chromium.launch({ headless: true });
try {
  const page = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
  await page.setContent(`<!doctype html><html><head><style>${fixture.css}</style></head><body>${fixture.html}<script>${fixture.script}</script></body></html>`);
  const controls = page.getByRole('button', { name: 'More' });
  const box = () => page.locator('#share-panel').evaluate(node => {
    const { left, top, width } = node.getBoundingClientRect();
    return width ? [left, top] : null;
  });
  assert.equal(await box(), null, 'the panel rests closed');
  await controls.nth(0).click();
  assert.deepEqual(await box(), [560, 50], 'the first card opens the panel at its observed place');
  assert.equal(await controls.nth(0).getAttribute('aria-expanded'), 'true');
  await controls.nth(2).click();
  assert.deepEqual(await box(), [560, 650], 'another card opens it beside its own control');
  await controls.nth(2).click();
  assert.equal(await box(), null, 'the same control closes it');
  await controls.nth(1).click();
  await page.keyboard.press('Escape');
  assert.equal(await box(), null, 'Escape closes it');
} finally {
  await browser.close();
}
console.log('Captured dropdown repeated card browser contract passed');
