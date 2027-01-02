// A phone menu in a dialog scrolls when it is longer than the screen, also
// when one of its entries has a submenu. The same box outside a dialog still
// lets a desktop submenu out.
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const repair = execFileSync('php', ['-r', String.raw`
require 'vendor/autoload.php';
$css = (new Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EngineSupportCss())->listNavigationOverlayRepairCss('<!-- wp:navigation {"className":"blocks-engine-list-navigation"} --><!-- wp:navigation-submenu /-->', '');
echo implode("\n", array_map(static fn($rule): string => is_string($rule) ? $rule : $rule->css, $css));
`], { cwd: fileURLToPath(new URL('../..', import.meta.url)), encoding: 'utf8' });
const menu = `<div class="wp-block-group panel"><nav class="wp-block-navigation blocks-engine-list-navigation"><ul>${Array.from({ length: 16 }, (_, i) => `<li><a href="/${i}">Entry ${i}</a></li>`).join('')}<li class="wp-block-navigation-submenu"><a href="/last">Last</a><ul><li>Inner</li></ul></li></ul></nav></div>`;
const browser = await chromium.launch();
try {
  const page = await browser.newPage({ viewport: { width: 320, height: 545 } });
  await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width"><style>body{margin:0}dialog{position:fixed;inset:0;width:100%;height:100%;max-height:none;margin:0;padding:0;border:0;overflow:visible}li{height:56px}dialog .panel{height:100%}.panel{overflow:hidden scroll;height:200px}${repair}</style>${menu}<dialog>${menu}</dialog><script>document.querySelector('dialog').showModal()</script>`);
  const last = page.locator('dialog a[href="/last"]');
  assert.ok((await last.boundingBox()).y > 545, 'the last entry starts below the screen');
  // A synthesized swipe moves nothing in the headless browser of CI; a wheel over the menu scrolls the same box.
  await page.mouse.move(120, 400);
  for (let turn = 0; turn < 4; ++turn) await page.mouse.wheel(0, 400);
  await page.waitForFunction(() => document.querySelector('dialog a[href="/last"]').getBoundingClientRect().y < innerHeight, null, { timeout: 10000 }).catch(() => assert.fail('scrolling the open menu does not reach its last entry'));
  assert.equal(await page.evaluate(() => getComputedStyle(document.querySelector('body > .panel')).overflowY), 'visible', 'a box outside a dialog still lets its submenu out');
} finally {
  await browser.close();
}
console.log('dialog-menu-scrolls: ok');
