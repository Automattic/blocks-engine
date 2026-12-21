// Run scriptless-device-overlay-resting.php first. A device-document menu
// overlay captured open on a page whose scripts were removed must rest closed,
// let clicks reach the page beneath it, and still open from its trigger at
// every device (Automattic/blocks-engine#8782).
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import assert from 'node:assert/strict';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(readFileSync(`${tmpdir()}/scriptless-device-overlay-resting.json`, 'utf8'));
const browser = await chromium.launch({ headless: true });
try {
  for (const [device, width] of [['desktop', 1280], ['mobile', 390]]) {
    const page = await browser.newPage({ viewport: { width, height: 800 } });
    await page.setContent(`<!doctype html><html><head><style>${fixture.css}</style></head><body>${fixture.markup}<script>${fixture.script}</script></body></html>`);
    const scope = page.locator(`.data-blocks-engine-capture-${device}-document`).filter({ has: page.locator(`#site-menu-${device}`) });
    const overlay = page.locator(`#site-menu-${device}`);
    const links = overlay.locator('a');
    const trigger = page.locator(`[aria-controls="site-menu-${device}"]`);
    assert.equal(await overlay.count(), 1, `${device}: one overlay`);
    assert.equal(await scope.isVisible(), true, `${device}: its document is the visible one`);

    // At rest the overlay paints nothing and covers nothing.
    assert.equal(await links.first().isVisible(), false, `${device}: the menu rests closed`);
    const box = await overlay.boundingBox();
    assert.ok(box === null || box.height < 1, `${device}: the resting overlay has no box (${JSON.stringify(box)})`);
    const story = page.locator('a.story:visible');
    const storyBox = await story.boundingBox();
    const hit = await page.evaluate(([x, y]) => document.elementFromPoint(x, y)?.closest('a')?.className ?? null, [storyBox.x + storyBox.width / 2, storyBox.y + storyBox.height / 2]);
    assert.equal(hit, 'story', `${device}: clicks reach the content beneath the resting overlay`);

    // The menu still opens from its trigger and closes again.
    await trigger.click();
    assert.equal(await links.first().isVisible(), true, `${device}: the trigger opens the menu`);
    assert.equal(await links.nth(1).isVisible(), true, `${device}: every menu link shows when open`);
    await page.keyboard.press('Escape');
    assert.equal(await links.first().isVisible(), false, `${device}: Escape closes the menu`);
    await page.close();
  }
} finally {
  await browser.close();
}
console.log('Scriptless device overlay resting browser contract passed');
