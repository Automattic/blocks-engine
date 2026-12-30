// Run captured-modal-source-fragment.php first. A modal opens for its own
// source fragment on arrival, on hashchange and from links no trigger binds.
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import assert from 'node:assert/strict';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(readFileSync(`${tmpdir()}/captured-modal-source-fragment.json`, 'utf8'));
const browser = await chromium.launch({ headless: true });
const origin = 'https://example.test';
const document = body => `<!doctype html><html><head><style>${fixture.css}</style></head><body>${body}<script>${fixture.script}</script></body></html>`;
const pages = {
  '/wired/': document(fixture.wired),
  '/reported/': document(fixture.reported),
  // The id belongs to content that shows: its links are ordinary jumps.
  '/held/': document(fixture.wired.replaceAll(' id="request-dialog"', ' id="other"') + '<section id="request-dialog">Requests</section>'),
  '/about/': '<!doctype html><a href="/wired/#request-dialog">Request</a>',
};
const visit = async path => {
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  await page.route('**/*', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: pages[new URL(route.request().url()).pathname] ?? '' }));
  await page.goto(origin + path);
  return page;
};
const isOpen = page => page.locator('[data-blocks-engine-triggers]').evaluate(node => node.hasAttribute('open') && node.getClientRects().length > 0);
const settle = page => page.waitForTimeout(50);

try {
  for (const path of ['/wired/', '/reported/']) {
    const page = await visit(`${path}#request-dialog`);
    assert.equal(await isOpen(page), true, `${path}: arriving at the fragment opens the modal`);
    await page.keyboard.press('Escape');
    assert.equal(await isOpen(page), false, `${path}: Escape closes it`);
    await page.evaluate(() => { location.hash = '#work'; });
    await settle(page);
    assert.equal(await isOpen(page), false, `${path}: another fragment leaves it closed`);
    await page.evaluate(() => { location.hash = '#request-dialog'; });
    await settle(page);
    assert.equal(await isOpen(page), true, `${path}: hashchange opens the modal`);
    await page.close();
  }

  // The published modal is the source dialog, so rules that size it by its id
  // do so, and the browser centers it.
  const framed = await visit('/wired/#request-dialog');
  assert.deepEqual(await framed.locator('#request-dialog').evaluate(node => { const { x, width } = node.getBoundingClientRect(); const { width: content } = getComputedStyle(node); return [content, x * 2 + width]; }), ['400px', 1280], 'the author rule sizes the modal, centered in the viewport');
  await framed.close();

  // The report bound only the button; the fragment still opens from links,
  // and again once the address already names it.
  const reported = await visit('/reported/');
  for (let count = 0; count < 2; count++) {
    await reported.getByText('Request form', { exact: true }).click();
    assert.equal(await isOpen(reported), true, 'an unbound same-page link opens the modal');
    await reported.keyboard.press('Escape');
  }
  await reported.close();

  const about = await visit('/about/');
  await about.getByText('Request').click();
  await about.waitForURL('**/wired/#request-dialog');
  await settle(about);
  assert.equal(await isOpen(about), true, 'a link from another page opens the modal');
  await about.close();

  const held = await visit('/held/#request-dialog');
  assert.equal(await isOpen(held), false, 'a fragment naming visible content does not open the modal');
  assert.ok(await held.evaluate(() => scrollY) > 0, 'it scrolls to that content');
  await held.close();
} finally {
  await browser.close();
}
console.log('Captured modal source fragment browser contract passed');
