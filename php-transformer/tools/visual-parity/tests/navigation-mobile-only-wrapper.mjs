import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright';

// A menu wrapper that only shows in the mobile drawer (`display:none` at the
// base, `display:grid` plus box styles at a max-width breakpoint) is flattened
// into core/navigation items. Those items must render exactly where the source
// group renders: hidden at desktop, shown at the breakpoint (#7867).
const root = new URL('../../..', import.meta.url).pathname;
const core = readFileSync(root + '/tests/fixtures/core-navigation-style.css', 'utf8');
const base = 'body{margin:0;font:16px/1.4 sans-serif}';
const source = `<style>${base}.main-nav{display:flex;align-items:center;gap:4px}.main-nav a{padding:10px 14px;font-size:12px;text-decoration:none}`
  + '.main-nav .nav-cta-mobile,.main-nav .nav-auth-mobile{display:none}'
  + '@media (max-width:1080px){.main-nav{flex-direction:column;align-items:stretch}.main-nav .nav-cta-mobile{display:flex;margin-top:24px}'
  + '.main-nav .nav-auth-mobile{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px}}</style>'
  + '<header><nav class="main-nav" aria-label="Main navigation"><a href="#home">Home</a><a href="#services">Services</a><a href="#contact">Contact</a>'
  + '<a href="#contact" class="nav-cta-mobile">Request a quote</a>'
  + '<div class="nav-auth-mobile"><a href="/login/">Log in</a><a href="/register/">Register</a></div></nav></header>';

const result = JSON.parse(execFileSync('php', ['-d', 'error_reporting=8191', '-r', 'require $argv[1] . "/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(base64_decode($argv[2]))->toArray());', root, Buffer.from(source).toString('base64')], { encoding: 'utf8' }));
const flatten = blocks => blocks.flatMap(block => [block, ...flatten(block.innerBlocks ?? [])]);
const navigation = flatten(result.blocks).find(block => block.blockName === 'core/navigation');
assert.ok(navigation, 'menu lowers to core/navigation');
const links = navigation.innerBlocks.filter(block => block.blockName === 'core/navigation-link');
assert.deepEqual(links.map(link => link.attrs.label), ['Home', 'Services', 'Contact', 'Request a quote', 'Log in', 'Register'], 'every source link stays an editable navigation link');
const generated = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content ?? '').join('\n');
const items = links.map(link => `<li class="wp-block-navigation-item wp-block-navigation-link ${link.attrs.className ?? ''}"><a class="wp-block-navigation-item__content" href="${link.attrs.url}"><span class="wp-block-navigation-item__label">${link.attrs.label}</span></a></li>`).join('');
const copy = `<style>${base}.is-layout-flex{display:flex;flex-wrap:wrap;align-items:center}${core}${generated}</style><header><nav class="wp-block-navigation is-layout-flex ${navigation.attrs.className ?? ''}"><ul class="wp-block-navigation__container wp-block-navigation ${navigation.attrs.className ?? ''}">${items}</ul></nav></header>`;

const browser = await chromium.launch({ headless: true });
try {
  const visibleLinks = async (html, width) => {
    const page = await browser.newPage({ viewport: { width, height: 600 } });
    try {
      await page.setContent(html);
      return await page.locator('a').evaluateAll(anchors => anchors
        .filter(anchor => anchor.getClientRects().length > 0)
        .map(anchor => anchor.textContent.trim()));
    } finally { await page.close(); }
  };
  for (const width of [1440, 800]) {
    const want = await visibleLinks(source, width);
    const got = await visibleLinks(copy, width);
    assert.deepEqual(got, want, `visible navigation links at ${width}px match the source`);
  }
  assert.deepEqual(await visibleLinks(copy, 1440), ['Home', 'Services', 'Contact'], 'mobile-only links stay out of the desktop menu');
} finally { await browser.close(); }
console.log('Flattened mobile-only navigation wrapper keeps its source visibility at every viewport');
