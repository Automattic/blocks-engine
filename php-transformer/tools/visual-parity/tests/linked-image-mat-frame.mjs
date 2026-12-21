import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import pixelmatch from 'pixelmatch';
import { PNG } from 'pngjs';
import { chromium } from 'playwright';

// Issue #8821: a link that draws a frame (border, padding, paint, shadow,
// rotation) around an image mat lowers to one linked core/image. The figure
// is the frame, and the mat's crop and paint stay on the image inside it.
const root = new URL('../../..', import.meta.url).pathname;
const base = 'body{margin:40px}.hero-art{display:block;max-width:15.7rem;background:#fffbf2;border:1px solid #c5a6a3;padding:.5rem;transform:rotate(8deg);box-shadow:.65rem 1.15rem 2.1rem #44233323}.hero-mat,.hero-mat img{width:100%}.hero-mat{display:grid;place-items:center;aspect-ratio:1/1.12;overflow:hidden;background:#e7d5b8}.hero-art--type .hero-mat img{width:100%;aspect-ratio:1/1.12;object-fit:cover}';
const body = '<body><main><a class="hero-art hero-art--type" href="/p/" aria-label="Project"><div class="hero-mat"><img src="https://fixture.test/a.png"></div></a></main></body></html>';
// The real site also has a flex body (its <main> is a flex item, kept as a
// group; the theme's page carries the body rule) and the reduced-motion
// transition reset, which paints nothing.
const flexBody = 'body{display:flex;flex-direction:column}';
const variants = [
  { name: 'mat', css: base, page: '', blocks: 1 },
  { name: 'flex body + reduced-motion reset', css: base + flexBody + 'div{transition:none}@media (prefers-reduced-motion: reduce){*,*::before,*::after{transition-duration:.01ms!important}}', page: flexBody, blocks: 2 },
];
const core = '.wp-block-image img{max-width:100%;height:auto;box-sizing:border-box;vertical-align:bottom}.wp-block-image a{display:inline-block}.wp-block-image{margin:0 0 1em}';
const convert = variant => {
  const source = `<!doctype html><html><head><style>${variant.css}</style></head>${body}`;
  const result = JSON.parse(execFileSync('php', ['-r', 'require $argv[1] . "/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(base64_decode($argv[2]))->toArray());', root, Buffer.from(source).toString('base64')], { encoding: 'utf8' }));
  const blocks = result.serialized_blocks;
  assert.equal((blocks.match(/<!-- wp:/g) || []).length, variant.blocks, `${variant.name}: block count`);
  assert.equal((blocks.match(/<!-- wp:image /g) || []).length, 1, `${variant.name}: the framed link is one core/image`);
  assert.doesNotMatch(blocks, /<!-- wp:group [^>]*--><(?!main)/, `${variant.name}: no group other than the flex item <main>`);
  assert.doesNotMatch(blocks, /layout-shell/, `${variant.name}: no layout shell`);
  assert.match(blocks, /<a href="\/p\/"[^>]*><img [^>]*alt="Project"/, `${variant.name}: the image keeps the link and its name`);
  const css = result.assets.filter(asset => asset.kind === 'css').map(asset => asset.content).join('\n');
  return { source, target: `<!doctype html><style>${core}\n${css}\n${variant.page}body{margin:40px}</style>${blocks}` };
};

// A wide image with a transparent band: the crop shows in the image's
// aspect, and the band shows the mat's paint behind the image.
const art = '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300"><rect width="400" height="120" fill="#345"/><rect y="180" width="400" height="120" fill="#c42"/><circle cx="200" cy="150" r="60" fill="#2a6"/></svg>';
const browser = await chromium.launch({ headless: true });
try {
  for (const variant of variants) {
    const { source, target } = convert(variant);
    for (const width of [390, 1024]) {
      const shots = [];
      const boxes = [];
      for (const html of [source, target]) {
        const page = await browser.newPage({ viewport: { width, height: 600 }, reducedMotion: 'reduce' });
        await page.route('https://fixture.test/**', route => route.fulfill({ contentType: 'image/svg+xml', body: art }));
        await page.setContent(html);
        await page.locator('img').evaluate(image => image.decode());
        boxes.push(await page.evaluate(() => {
          const rect = element => { const r = element.getBoundingClientRect(); return [r.x, r.y, r.width, r.height].map(value => Math.round(value * 10) / 10); };
          const image = document.querySelector('img');
          const frame = image.closest('.hero-art');
          const style = getComputedStyle(frame);
          return { frame: rect(frame), image: rect(image), link: image.closest('a').getAttribute('href'), alt: image.getAttribute('alt') || image.closest('a').getAttribute('aria-label'),
            transform: style.transform, border: style.borderTop, padding: style.padding, background: style.backgroundColor, shadow: style.boxShadow };
        }));
        shots.push(PNG.sync.read(await page.screenshot({ clip: { x: 0, y: 0, width: Math.min(width, 400), height: 480 } })));
        await page.close();
      }
      console.log(JSON.stringify({ variant: variant.name, width, source: boxes[0], converted: boxes[1] }));
      assert.deepEqual(boxes[1], boxes[0], `${variant.name}: frame and image geometry match at ${width}px`);
      const { width: w, height: h } = shots[0];
      const diff = pixelmatch(shots[0].data, shots[1].data, null, w, h, { threshold: 0.1 });
      assert.equal(diff, 0, `${variant.name}: rendered frame matches the source pixel for pixel at ${width}px`);
    }
  }
} finally {
  await browser.close();
}
console.log('Linked image mat frame parity passed');
