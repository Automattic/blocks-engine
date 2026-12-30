// Run captured-dialog-drawn-controls.php first. A popup's link opener and its
// icon-only close control work by mouse, Enter and Space, keep their
// accessible names, and keep the source's box at phone, tablet and desktop.
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import assert from 'node:assert/strict';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(readFileSync(`${tmpdir()}/captured-dialog-drawn-controls.json`, 'utf8'));
const browser = await chromium.launch({ headless: true });
const box = (page, selector) => page.locator(selector).evaluate(node => { const { width, height } = node.getBoundingClientRect(); return [width, height]; });

try {
  for (const width of [390, 768, 1440]) {
    const source = await browser.newPage({ viewport: { width, height: 900 } });
    await source.setContent(fixture.source);
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    await page.setContent(`<!doctype html><style>${fixture.css}</style>${fixture.html}<script>${fixture.script}</script>`);
    const opener = page.getByRole('button', { name: 'Take part', exact: true });
    const closer = page.getByRole('button', { name: 'Back to the site', exact: true });
    const isOpen = () => page.locator('[data-blocks-engine-triggers]').evaluate(node => node.hasAttribute('open') && node.getClientRects().length > 0);

    assert.deepEqual(await box(page, '.cta'), await box(source, '.cta'), `${width}: the opener keeps its box`);
    assert.deepEqual(await box(page, '.cta .icon'), await box(source, '.cta .icon'), `${width}: the opener icon keeps its box`);
    const activations = {
      click: control => control.click(),
      Enter: async control => { await control.focus(); await page.keyboard.press('Enter'); },
      Space: async control => { await control.focus(); await page.keyboard.press('Space'); },
    };
    for (const [name, activate] of Object.entries(activations)) {
      await activate(opener);
      assert.equal(await isOpen(), true, `${width}: ${name} opens the popup`);
      assert.equal(await closer.count(), 1, `${width}: the popup has one named close control`);
      assert.deepEqual(await closer.evaluate(node => { const { width: w, height: h } = node.getBoundingClientRect(); return [w, h]; }), [24, 24], `${width}: the close control keeps its box`);
      await activate(closer);
      assert.equal(await isOpen(), false, `${width}: ${name} closes the popup`);
      assert.equal(await opener.evaluate(node => node === document.activeElement), true, `${width}: focus returns to the opener after ${name}`);
    }
    await source.close();
    await page.close();
  }
} finally {
  await browser.close();
}
console.log('Captured dialog drawn controls browser contract passed');
