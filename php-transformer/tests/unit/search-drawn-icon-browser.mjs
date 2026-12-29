import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const browser = await chromium.launch();
const coreCss = '.wp-block-search__button{margin-left:10px;word-break:normal;background:#32373c;border:0;color:#fff;padding:calc(.667em + 2px) calc(1.333em + 2px)}.wp-block-search__button.has-icon{line-height:0}.wp-block-search__button svg{height:1.25em;min-height:24px;min-width:24px;width:1.25em;fill:currentColor;vertical-align:text-bottom}.wp-block-search__inside-wrapper{display:flex;flex:auto;flex-wrap:nowrap;max-width:100%}.wp-block-search__input{appearance:none;border:1px solid #949494;flex-grow:1;margin:0;min-width:3rem;padding:8px;text-decoration:unset!important}.screen-reader-text{clip:rect(1px,1px,1px,1px);position:absolute!important;height:1px;width:1px;overflow:hidden}';
try {
  const page = await browser.newPage({ viewport: { width: 1440, height: 400 } });
  // The painted glyph in one colour, and the input's box.
  const measure = async rgb => {
    const png = (await page.screenshot()).toString('base64');
    const icon = await page.evaluate(async ([src, want]) => {
      const img = new Image(); img.src = 'data:image/png;base64,' + src; await img.decode();
      const c = document.createElement('canvas'); c.width = img.width; c.height = img.height;
      const g = c.getContext('2d'); g.drawImage(img, 0, 0);
      const d = g.getImageData(0, 0, c.width, c.height).data;
      let x0 = 1e9, y0 = 1e9, x1 = -1, y1 = -1;
      for (let y = 0; y < c.height; y++) for (let x = 0; x < c.width; x++) {
        const i = (y * c.width + x) * 4;
        if (want.every((v, j) => Math.abs(d[i + j] - v) < 12)) { x0 = Math.min(x0, x); y0 = Math.min(y0, y); x1 = Math.max(x1, x); y1 = Math.max(y1, y); }
      }
      return x1 < 0 ? null : [x0, y0, x1 - x0 + 1, y1 - y0 + 1];
    }, [png, rgb]);
    const box = await page.locator('input:not([type=submit])').boundingBox();
    return { icon, x: box.x, width: box.width };
  };
  const both = async side => {
    await page.mouse.move(800, 300);
    const rest = await measure([237, 31, 107]);
    if (side === 'narrow') {
      await page.setViewportSize({ width: 390, height: 400 });
      const phone = await measure([13, 97, 119]);
      await page.setViewportSize({ width: 1440, height: 400 });
      return { rest, hover: phone };
    }
    await page.mouse.move(60, 32);
    return { rest, hover: await measure([13, 97, 119]) };
  };
  // 'narrow' recolours the glyph below 600px, so its second state is a phone.
  for (const side of ['', 'left', 'label', 'narrow']) {
    const out = JSON.parse(execFileSync('php', [new URL('./search-drawn-icon.php', import.meta.url).pathname, side, '--json'], { encoding: 'utf8' }));
    const attrs = JSON.parse(out.html.match(/<!-- wp:search (.*?) \/-->/s)[1]);
    const pre = out.html.slice(0, out.html.indexOf('<!-- wp:search')).replace(/<!--[^>]*-->/g, '');
    const post = out.html.slice(out.html.indexOf('/-->') + 4).replace(/<!--[^>]*-->/g, '');
    const button = `<button aria-label="${attrs.buttonText}" class="wp-block-search__button has-icon wp-element-button" type="submit"><svg class="search-icon" viewBox="0 0 24 24" width="24" height="24"><path d="M13 5c-3.3 0-6 2.7-6 6"></path></svg></button>`;
    const rendered = `${pre}<form class="wp-block-search__button-outside wp-block-search__icon-button ${attrs.className} wp-block-search" role="search" action="/" method="get"><label class="wp-block-search__label screen-reader-text">${attrs.label}</label><div class="wp-block-search__inside-wrapper"><input class="wp-block-search__input" placeholder="${attrs.placeholder}" type="search" name="s" required>${button}</div></form>${post}`;
    await page.setContent(out.src); const want = await both(side);
    await page.setContent(`<!doctype html><style>${coreCss}</style><style>${out.css}</style>${rendered}`); const got = await both(side);
    const flat = m => (side === 'label' ? [m.rest] : [m.rest, m.hover]).flatMap(v => [...(v.icon ?? [NaN]), v.x, v.width]);
    if (!flat(want).every((v, i) => Math.abs(v - flat(got)[i]) <= 1)) {
      throw new Error(`${side || 'right'}: ${JSON.stringify(got)} source ${JSON.stringify(want)}`);
    }
    // The icon is now a control, so keyboard focus must show on it.
    await page.locator('input:not([type=submit])').focus();
    await page.keyboard.press('Tab');
    const focus = await page.evaluate(() => [document.activeElement.className, getComputedStyle(document.activeElement).outlineStyle]);
    if (!focus[0].includes('wp-block-search__button') || focus[1] !== 'solid') throw new Error(`${side || 'right'}: focus ${focus}`);
    console.log(`PASS drawn search icon (${side || 'right'})`, JSON.stringify(got));
  }
} finally { await browser.close(); }
