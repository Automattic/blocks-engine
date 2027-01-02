// Two ways a source layer hides an image from the editor's pointer although
// the visitor sees the image:
// - a text layer stacked over a whole image in one grid cell (or pinned over
//   it). Core gives every canvas block `pointer-events:auto`, so the layer's
//   empty area caught each click meant for the image.
// - a widget the source pins to the viewport's bottom edge. The canvas shows
//   it in flow with `position:relative`, where the kept bottom offset lifted
//   it over the image before it, and a kept side offset pushed the widget,
//   full width in flow, past the canvas edge, where no scroll reaches it.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
const html = `<style>body{margin:0}p,h2{margin:0;font:20px/30px sans-serif}
.hero{display:grid;width:800px}
.hero>*{grid-area:1/1}
.hero>img{display:block;width:100%;height:300px}
.shade{background:linear-gradient(90deg,rgba(0,0,0,.6),transparent)}
.words{padding:40px;width:300px}
.stack{display:grid;width:800px}
.stack>*{grid-area:1/1}
.stack>img{display:block;width:100%;height:200px}
.tint{padding:20px}
.card{position:relative;width:800px;height:200px}
.card>img{display:block;width:800px;height:200px}
.cover{position:absolute;inset:0}
.veil{display:none}
.panel{background:#fff;width:200px;padding:10px}
.slot{width:200px;height:40px}
.badge{position:absolute;top:10px;left:10px}
.end{display:flex;width:800px;height:40px;align-items:center}
.end img{width:40px;height:40px}
.chat{position:fixed;left:0;bottom:40px;width:800px;z-index:50}
.up{position:fixed;right:30px;bottom:20px;z-index:50}
.up img{display:block;width:20px;height:20px}
.fill-hero{position:relative;isolation:isolate;height:180px}
.fill-photo{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;z-index:-1}
.fill-hero::after{content:"";position:absolute;inset:0;z-index:-1}
.fill-hero h2{position:relative;width:fit-content}
</style><main>
<section class="fill-hero"><img class="fill-photo" src="/fill.svg" width="800" height="180" alt="Fill"><h2>Fill heading</h2></section>
<section class="hero"><img src="/hero.svg" width="800" height="300" alt="Hero"><div class="shade"><div class="words"><h2>Hero heading</h2><p>Hero words</p></div></div></section>
<section class="card"><img src="/card.svg" width="800" height="200" alt="Card"><div class="cover"><div class="panel"><p>Card words</p></div><div class="slot"></div></div></section>
<section class="stack"><img src="/folded.svg" width="800" height="200" alt="Folded"><div class="tint"><div class="lines"><h2>Folded heading</h2><p>Folded words</p></div></div></section>
<section class="card"><img src="/open.svg" width="800" height="200" alt="Open"><div class="badge"><p>Badge words</p></div><div class="cover veil"><p>Veil words</p></div></section>
<div class="end"><img src="/end.svg" width="40" height="40" alt="End"><p>End words</p></div>
<div class="chat"><p>Chat words</p></div>
<div class="up"><img src="/up.svg" width="20" height="20" alt="Up"><p>Up words</p></div>
</main>`;
const code = 'require $argv[1]."/vendor/autoload.php"; echo json_encode((new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(stream_get_contents(STDIN))->toArray());';
const result = JSON.parse(execFileSync('php', ['-r', code, root], { input: html, encoding: 'utf8' }));
const assets = result.assets.filter(asset => asset.kind === 'css');
const cssFor = excluded => assets.filter(asset => asset.stylesheet_target !== excluded).map(asset => asset.content).join('\n');
const markup = result.serialized_blocks.replaceAll('src="/', 'src="https://fixture.test/');
// Core's canvas rules (block-editor content.css).
const coreCss = '.block-editor-block-list__layout .block-editor-block-list__block{position:relative;pointer-events:auto}';

// The innermost block under a point given as fractions of the target's box.
const blockAt = ([selector, x, y]) => {
    const target = document.querySelector(selector);
    target.scrollIntoView({ block: 'center' });
    const box = target.getBoundingClientRect();
    const hit = document.elementFromPoint(box.left + box.width * x, box.top + box.height * y);
    const block = hit?.closest('.block-editor-block-list__block');
    return block?.querySelector(':scope > img, :scope > a > img')?.alt ?? block?.className.match(/\b(shade|words|cover|panel|slot|badge|chat)\b/)?.[0] ?? block?.textContent.trim() ?? null;
};
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.route('https://fixture.test/**', route => route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="60"><rect width="80" height="60"/></svg>' }));

const rules = cssFor('editor').match(/[^{}]*(?:image-overlay-layer|bottom-pinned-layer)[^{}]*\{/g) ?? [];
    assert.ok(rules.length >= 3 && rules.every(rule => rule.split(/,(?![^(]*\))/).every(arm => arm.includes('.editor-styles-wrapper '))), 'the rules match only inside the editor canvas');
    await page.setContent(`<style>${cssFor('editor')}</style>${markup}`);
    const front = await page.evaluate(() => ({
        shade: getComputedStyle(document.querySelector('.shade')).pointerEvents,
        cover: getComputedStyle(document.querySelector('.cover')).pointerEvents,
        words: getComputedStyle(document.querySelector('.words')).pointerEvents,
        chat: [getComputedStyle(document.querySelector('.chat')).position, getComputedStyle(document.querySelector('.chat')).bottom],
        up: [getComputedStyle(document.querySelector('.up')).position, getComputedStyle(document.querySelector('.up')).right],
    }));
    assert.deepEqual(front, { shade: 'auto', cover: 'auto', words: 'auto', chat: ['fixed', '40px'], up: ['fixed', '30px'] }, 'the front end keeps the source layers');

    await page.setContent(`<style>${coreCss}</style><style>${cssFor('frontend')}</style><div class="editor-styles-wrapper block-editor-block-list__layout">${markup}</div>`);
    // Mirror the canvas: each block's root carries core's block class, and a
    // container block's inner blocks list core's layout class.
    await page.evaluate(() => {
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_COMMENT);
        while (walker.nextNode()) {
            const comment = walker.currentNode;
            if (!/^ wp:/.test(comment.data) || !comment.nextElementSibling) continue;
            comment.nextElementSibling.classList.add('block-editor-block-list__block');
            if (/^ wp:group/.test(comment.data)) comment.nextElementSibling.classList.add('block-editor-block-list__layout');
        }
        // An empty container shows core's block appender.
        document.querySelector('.slot').innerHTML = '<div class="block-list-appender"><button style="width:100%;height:40px">+</button></div>';
        document.querySelectorAll('p,h2').forEach(node => node.setAttribute('contenteditable', 'true'));
    });
    const fillStyle = await page.locator('figure.fill-photo.blocks-engine-synthetic-image-figure-fill').evaluate(node => {
        const { position, width, height, inset, zIndex } = getComputedStyle(node);
        return { position, width, height, inset, zIndex };
    }, undefined, { timeout: 2000 });
    assert.deepEqual(fillStyle, { position: 'absolute', width: '1440px', height: '180px', inset: '0px', zIndex: '-1' },
        'a plain author class keeps the fill photo behind the heading');
    const cases = [
        ['Fill', ['.fill-hero', 0.8, 0.7], 'the exposed fill photo takes a click'],
        ['Hero', ['.hero', 0.9, 0.9], 'the shade over a grid-stacked image lets a click through'],
        ['Hero heading', ['.hero h2', 0.1, 0.5], 'the heading over the image takes its own click'],
        ['Hero words', ['.hero p', 0.1, 0.5], 'the paragraph over the image takes its own click'],
        ['Folded', ['.stack', 0.9, 0.9], 'a layer folded into its only child lets a click through'],
        ['Folded words', ['.stack p', 0.1, 0.5], 'the paragraph in a folded layer takes its own click'],
        ['Card', ['.card', 0.9, 0.9], 'a pinned cover lets a click through'],
        ['Card words', ['.cover p', 0.1, 0.5], 'the paragraph in the cover takes its own click'],
        ['panel', ['.panel', 0.99, 0.05], 'a panel with its own background keeps its click'],
        ['slot', ['.slot', 0.5, 0.5], 'the appender of an empty container keeps its click'],
        ['Open', ['.badge', 3, 3], 'the image beside a badge takes its click'],
        ['Badge words', ['.badge p', 0.5, 0.5], 'the badge keeps its click'],
        ['End', ['.end img', 0.5, 0.5], 'a bottom-pinned widget does not lie over the image before it'],
        ['Up', ['.up img', 0.5, 0.5], 'an image in a widget pinned to the right stays inside the canvas'],
        ['Chat words', ['.chat p', 0.1, 0.5], 'the widget itself stays selectable'],
    ];
    const failures = [];
    for (const [expected, point, message] of cases) {
        const actual = await page.evaluate(blockAt, point);
        if (actual !== expected) failures.push(`${message}: expected "${expected}", got "${actual}"`);
    }
    assert.deepEqual(failures, []);
    const badge = result.serialized_blocks.match(/class="[^"]*\bbadge\b[^"]*"/)?.[0] ?? '';
    assert.ok(badge && !badge.includes('image-overlay-layer'), 'a badge over part of an image is not an overlay layer');
    const veil = result.serialized_blocks.match(/class="[^"]*\bveil\b[^"]*"/)?.[0] ?? '';
    assert.ok(veil && !veil.includes('image-overlay-layer'), 'a layer hidden at rest is not marked');
    console.log('image overlay layer editor selection passed');
} finally {
    await browser.close();
}
