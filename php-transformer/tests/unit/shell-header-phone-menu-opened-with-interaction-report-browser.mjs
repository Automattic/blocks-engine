// Run shell-header-phone-menu-opened-with-interaction-report.php first. The
// shared header part serves every route, including those whose capture saw the
// menu at rest. Below its collapse width the toggle shows, the menu rests
// closed, and the toggle opens it with every link (Automattic/blocks-engine#8877).
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import assert from 'node:assert/strict';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const { markup, css, script } = JSON.parse(readFileSync(`${tmpdir()}/shell-header-phone-menu-opened-with-interaction-report.json`, 'utf8'));
const browser = await chromium.launch({ headless: true });
try {
  for (const width of [390, 768]) {
    const label = `${width}px`;
    const page = await browser.newPage({ viewport: { width, height: 800 } });
    await page.setContent(`<!doctype html><html><head><style>${css}</style></head><body>${markup}<main><h1>About</h1></main><script>${script}</script></body></html>`);
    const toggle = page.locator('header [aria-controls="overlay-0"]');
    const links = page.locator('#overlay-0 a');
    assert.equal(await toggle.isVisible(), true, `${label}: the menu toggle shows`);
    assert.equal(await links.count(), 2, `${label}: the menu lists every link`);
    assert.equal(await links.first().isVisible(), false, `${label}: the menu rests closed`);
    await toggle.click();
    for (let index = 0; index < 2; index++) {
      assert.equal(await links.nth(index).isVisible(), true, `${label}: the toggle opens the menu with link ${index + 1}`);
    }
    await page.keyboard.press('Escape');
    assert.equal(await links.first().isVisible(), false, `${label}: Escape closes the menu`);
    await page.close();
  }
} finally {
  await browser.close();
}
console.log('Shared header phone menu browser contract passed');
