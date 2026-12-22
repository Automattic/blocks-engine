import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import pixelmatch from 'pixelmatch';
import { PNG } from 'pngjs';
import { chromium } from 'playwright';

// Issue #8821: a link that draws a frame (border, padding, paint, shadow,
// rotation) around an image mat lowers to one linked core/image. The figure
// is the frame, the link inside it is the mat's box, and the image is the
// image. The mat must stay a box of its own: moving its overflow out to the
// frame leaves every element the same size, but clips at the frame's padding
// edge instead of the mat's, so the painted part of a rotated image differs.
const root = new URL('../../..', import.meta.url).pathname;
const base = 'body{margin:40px}.hero-art{display:block;max-width:15.7rem;background:#fffbf2;border:1px solid #c5a6a3;padding:.5rem;transform:rotate(8deg);box-shadow:.65rem 1.15rem 2.1rem #44233323}.hero-mat,.hero-mat img{width:100%}.hero-mat{display:grid;place-items:center;aspect-ratio:1/1.12;overflow:hidden;background:#e7d5b8}.hero-art--type .hero-mat img{width:100%;aspect-ratio:1/1.12;object-fit:cover}';
const link = kind => `<a class="hero-art hero-art--${kind}" href="/p/" aria-label="Project"><div class="hero-mat"><img src="https://fixture.test/a.png"></div></a>`;
// The real site also has a flex body (its <main> is a flex item, kept as a
// group; the theme's page carries the body rule) and the reduced-motion
// transition reset, which paints nothing.
const flexBody = 'body{display:flex;flex-direction:column}';
// The real site's hero, as authored: border-box sizing, viewport-relative
// padding, a responsive grid, and a second mat whose ratio and corners are set
// through the link while its image fills it.
const hero = `*,*::before,*::after{box-sizing:border-box}body{margin:40px}a{color:inherit;text-decoration:none}img{display:block;max-width:100%;height:auto}
.hero-stage{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);align-items:center;gap:clamp(.7rem,3vw,2.6rem)}
.hero-art{--lean:0deg;display:block;width:100%;max-width:15.7rem;background:#fffbf2;border:1px solid #c5a6a3;padding:clamp(.38rem,.8vw,.65rem);transform:rotate(var(--lean));box-shadow:.65rem 1.15rem 2.1rem #44233323;transition:transform 180ms ease,box-shadow 180ms ease}
.hero-art:hover,.hero-art:focus-visible{transform:rotate(0deg) translateY(-.3rem);box-shadow:.65rem 1.3rem 2.1rem #44233331}
.hero-art--type{--lean:8deg;margin-block-start:clamp(4.4rem,11vw,9rem);justify-self:end}.hero-art--character{--lean:-8deg;margin-block-end:clamp(3.8rem,8vw,6rem);justify-self:start}
.hero-mat,.hero-mat img{width:100%}.hero-mat{display:grid;place-items:center;aspect-ratio:1/1.12;overflow:hidden;background:#e7d5b8}
.hero-art--type .hero-mat img{width:100%;aspect-ratio:1/1.12;object-fit:cover}
.hero-art--character{border-radius:50% 50% .15rem .15rem/32% 32% .15rem .15rem}.hero-art--character .hero-mat{aspect-ratio:1/1.24;border-radius:50% 50% .1rem .1rem/32% 32% .1rem .1rem;background:#64414e}
.hero-art--character img{height:100%;object-fit:cover;object-position:center}
@media (max-width:690px){.hero-art{max-width:7.9rem;margin-block:0}.hero-art--type{align-self:end}.hero-art--character{align-self:start}}
@media (prefers-reduced-motion: reduce){*,*::before,*::after{transition-duration:.01ms!important}}`;
const variants = [
  { name: 'mat', css: base, body: link('type'), blocks: 1, images: 1 },
  { name: 'flex body + reduced-motion reset', css: base + flexBody + 'div{transition:none}@media (prefers-reduced-motion: reduce){*,*::before,*::after{transition-duration:.01ms!important}}', page: flexBody, body: link('type'), blocks: 2, images: 1 },
  { name: 'real hero', css: hero, page: '*,*::before,*::after{box-sizing:border-box}', body: `<div class="hero-stage">${link('type')}${link('character')}</div>`, blocks: 3, images: 2, hover: true },
  // Rules that reach the link by tag stay on the frame and must not draw it a
  // second time on the mat, and the mat clips an image that grows on hover.
  { name: 'tag-styled link + hover zoom', css: `a{padding:6px;background:#cde;opacity:.9;border-radius:9px}a:hover{border:4px solid #a22}${base}.hero-art:hover img{transform:scale(1.2)}@media (max-width:690px){.hero-mat{border-radius:20px;background:#246}}`, body: link('type'), blocks: 1, images: 1, hover: true },
];
// WordPress core, wp-includes/blocks/image/style.css, plus the flow spacing.
const core = '.wp-block-image>a,.wp-block-image>figure>a{display:inline-block}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}.wp-block-image[style*=border-radius] img,.wp-block-image[style*=border-radius]>a{border-radius:inherit}.wp-block-image :where(figcaption){margin-bottom:1em;margin-top:.5em}:where(.wp-block-image){margin:0 0 1em}';
const convert = variant => {
  const source = `<!doctype html><html><head><style>${variant.css}</style></head><body><main>${variant.body}</main></body></html>`;
  const result = JSON.parse(execFileSync('php', ['-r', 'require $argv[1] . "/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(base64_decode($argv[2]))->toArray());', root, Buffer.from(source).toString('base64')], { encoding: 'utf8' }));
  const blocks = result.serialized_blocks;
  assert.equal((blocks.match(/<!-- wp:/g) || []).length, variant.blocks, `${variant.name}: block count`);
  assert.equal((blocks.match(/<!-- wp:image /g) || []).length, variant.images, `${variant.name}: each framed link is one core/image`);
  assert.doesNotMatch(blocks, /layout-shell/, `${variant.name}: no layout shell`);
  assert.equal((blocks.match(/<a href="\/p\/"[^>]*><img [^>]*alt="Project"/g) || []).length, variant.images, `${variant.name}: the image keeps the link and its name`);
  const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
  return { source, target: `<!doctype html><style>${core}\n${css}\n${variant.page ?? ''}body{margin:40px}</style>${blocks}` };
};
const facts = () => {
  const round = values => values.map(value => Math.round(value * 10) / 10);
  const rect = element => { const r = element.getBoundingClientRect(); return round([r.x, r.y, r.width, r.height]); };
  return [...document.querySelectorAll('img')].map(image => {
    const frame = image.closest('.hero-art');
    const style = getComputedStyle(frame);
    // The part of the image that paints inside every ancestor that clips.
    let { left, top, right, bottom } = image.getBoundingClientRect();
    for (let parent = image.parentElement; parent; parent = parent.parentElement) {
      const { display, overflowX } = getComputedStyle(parent);
      if (display === 'contents' || !/hidden|clip/.test(overflowX)) continue;
      const box = parent.getBoundingClientRect();
      left = Math.max(left, box.left + parent.clientLeft);
      top = Math.max(top, box.top + parent.clientTop);
      right = Math.min(right, box.left + parent.clientLeft + parent.clientWidth);
      bottom = Math.min(bottom, box.top + parent.clientTop + parent.clientHeight);
    }
    return { frame: rect(frame), image: rect(image), painted: round([left, top, right - left, bottom - top]), link: image.closest('a').getAttribute('href'), alt: image.getAttribute('alt') || image.closest('a').getAttribute('aria-label'),
      transform: style.transform, border: style.borderTop, radius: style.borderRadius, padding: style.padding, background: style.backgroundColor, shadow: style.boxShadow, opacity: style.opacity };
  });
};

// A wide image with a transparent band: the crop shows in the image's
// aspect, and the band shows the mat's paint behind the image.
const art = '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300"><rect width="400" height="120" fill="#345"/><rect y="180" width="400" height="120" fill="#c42"/><circle cx="200" cy="150" r="60" fill="#2a6"/></svg>';
const browser = await chromium.launch({ headless: true });
try {
  for (const variant of variants) {
    const { source, target } = convert(variant);
    for (const width of [390, 768, 1440]) {
      const pages = [];
      for (const html of [source, target]) {
        const page = await browser.newPage({ viewport: { width, height: 600 }, reducedMotion: 'reduce' });
        await page.route('https://fixture.test/**', route => route.fulfill({ contentType: 'image/svg+xml', body: art }));
        await page.setContent(html);
        await page.locator('img').evaluateAll(images => Promise.all(images.map(image => image.decode())));
        pages.push(page);
      }
      const compare = async state => {
        const label = `${variant.name}${state} at ${width}px`;
        const boxes = await Promise.all(pages.map(page => page.evaluate(facts)));
        console.log(JSON.stringify({ variant: label, source: boxes[0].map(({ frame, image, painted }) => ({ frame, image, painted })), converted: boxes[1].map(({ frame, image, painted }) => ({ frame, image, painted })) }));
        assert.deepEqual(boxes[1], boxes[0], `${label}: frame, image and painted geometry match`);
        const [left, right] = await Promise.all(pages.map(async page => PNG.sync.read(await page.screenshot())));
        assert.equal(pixelmatch(left.data, right.data, null, left.width, left.height, { threshold: 0.1 }), 0, `${label}: rendered frame matches the source pixel for pixel`);
      };
      await compare('');
      if (variant.hover) for (let index = 0; index < variant.images; index++) {
        for (const page of pages) {
          await page.locator('img').nth(index).hover();
          await page.waitForTimeout(50);
        }
        await compare(` (hover ${index})`);
      }
      await Promise.all(pages.map(page => page.close()));
    }
  }
} finally {
  await browser.close();
}
console.log('Linked image mat frame parity passed');
