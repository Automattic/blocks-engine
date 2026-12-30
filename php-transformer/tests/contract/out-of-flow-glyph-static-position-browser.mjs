import { launchHeadlessChrome } from '../Support/headless-chrome.mjs';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE ?? 'playwright');
const fixtures = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./out-of-flow-glyph-static-position.php', import.meta.url)), '--browser-fixtures'], { encoding: 'utf8' }));
const browser = await launchHeadlessChrome(chromium);
// Glyph boxes relative to their container, plus the in-flow siblings.
const boxes = page => page.evaluate(() => [...document.querySelectorAll('.host')].flatMap(host => {
  const origin = host.getBoundingClientRect();
  return [...host.querySelectorAll('.glyph, p:not(:has(.glyph))')].map(node => {
    const box = node.getBoundingClientRect();
    return [box.x - origin.x, box.y - origin.y, box.width].map(value => Math.round(value * 10) / 10);
  });
}));
try {
  const page = await browser.newPage();
  for (const [name, { source, markup, css, editorCss }] of Object.entries(fixtures)) {
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await page.setContent(source);
      const expected = await boxes(page);
      assert.ok(expected.length >= 1, `${name}: fixture has glyphs`);
      await page.setContent(`<!doctype html><style>${css}</style><body>${markup}</body>`);
      assert.deepEqual(await boxes(page), expected, `${name} at ${width}: glyphs keep their source position`);
      if ('in-flow' === name || 'block-parent' === name) continue;
      // Editor canvas: the RichText root needs a box to take focus, and the
      // glyph stays where the front end puts it.
      await page.setContent(`<!doctype html><style>${editorCss}</style><body class="editor-styles-wrapper">${markup}</body>`);
      await page.evaluate(() => document.querySelectorAll('p').forEach(node => node.setAttribute('contenteditable', 'true')));
      // The box still counts as an item, so beside in-flow items, or in a grid
      // row of its own, the canvas can differ from the front end.
      if (!['beside-items', 'grid-end'].includes(name)) assert.deepEqual(await boxes(page), expected, `${name} at ${width}: editor glyphs keep their source position`);
      const carrier = page.locator('p.blocks-engine-synthetic-out-of-flow-item').last();
      const glyph = await carrier.locator('.glyph').boundingBox();
      await page.mouse.click(glyph.x + glyph.width / 2, glyph.y + glyph.height / 2);
      assert.equal(await carrier.evaluate(node => node === document.activeElement), true, `${name} at ${width}: a click on the glyph focuses its RichText`);
    }
  }
  console.log('out-of-flow-glyph-static-position-browser: ok');
} finally { await browser.close(); }
