// Run collapsed-menu-dialog-copy.php first. Below its collapse width the
// inline header menu rests collapsed in the editor canvas (no runtime
// attributes) and on the front end, the page beneath stays clickable, and on
// the front end the toggle opens a dialog that lists the links. Above that
// width the inline menu shows (Automattic/blocks-engine#8828).
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import assert from 'node:assert/strict';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(readFileSync(`${tmpdir()}/collapsed-menu-dialog-copy.json`, 'utf8'));
const browser = await chromium.launch({ headless: true });
try {
  for (const surface of ['editor', 'front']) {
    for (const [device, width] of [['mobile', 390], ['middle', 768], ['desktop', 1280]]) {
      const label = `${surface} ${width}px`;
      const { markup, css, script = '' } = fixture[surface];
      const page = await browser.newPage({ viewport: { width, height: 800 } });
      await page.setContent(`<!doctype html><html><head><style>${css}</style></head><body>${markup}<script>${script}</script></body></html>`);
      const scope = page.locator(`.data-blocks-engine-capture-${device}-document`).first();
      assert.equal(await scope.isVisible(), true, `${label}: the ${device} document is the visible one`);
      const header = scope.locator('header');
      const inline = header.locator('nav.wp-block-navigation:not(#site-menu-' + device + ' nav)').first();
      const collapsed = width <= 991;

      assert.equal(await inline.isVisible(), !collapsed, `${label}: the inline menu ${collapsed ? 'rests collapsed' : 'shows'}`);
      const h1 = page.locator('h1:visible');
      const box = await h1.boundingBox();
      const hit = await page.evaluate(([x, y]) => document.elementFromPoint(x, y)?.tagName ?? null, [box.x + box.width / 2, box.y + box.height / 2]);
      assert.equal(hit, 'H1', `${label}: clicks reach the heading beneath the header`);

      if (collapsed && 'front' === surface) {
        const dialogLinks = page.locator(`#site-menu-${device} a`);
        assert.equal(await dialogLinks.count(), 3, `${label}: the dialog lists every link`);
        assert.equal(await dialogLinks.first().isVisible(), false, `${label}: the dialog rests closed`);
        await scope.locator(`[aria-controls="site-menu-${device}"]`).click();
        for (let index = 0; index < 3; index++) {
          assert.equal(await dialogLinks.nth(index).isVisible(), true, `${label}: the toggle opens the dialog with link ${index + 1}`);
        }
        await page.keyboard.press('Escape');
        assert.equal(await dialogLinks.first().isVisible(), false, `${label}: Escape closes the dialog`);
      }
      await page.close();
    }
  }
} finally {
  await browser.close();
}
console.log('Collapsed menu dialog copy browser contract passed');
