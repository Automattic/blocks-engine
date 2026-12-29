import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.WP_BLOCKS_DIR, 'Set WP_BLOCKS_DIR to WordPress wp-includes/blocks');
const coreCss = name => readFileSync(join(process.env.WP_BLOCKS_DIR, name), 'utf8');
const layout = '.is-layout-flex{display:flex;flex-wrap:wrap}.is-layout-flex>*{margin:0}';
const front = coreCss('social-links/style.css') + layout;
const editor = front + coreCss('social-links/editor.css') + coreCss('social-link/editor.css');
const cases = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./social-links-visible-labels.php', import.meta.url)), '--json'], {encoding: 'utf8'}));

// Core's two dynamic topologies: a link inside the li on the front end, a
// button carrying the block's class in the editor.
const render = (markup, inEditor) => markup.replace(/<!-- wp:social-link (\{.*?\}) \/-->/g, (_, json) => {
    const attrs = JSON.parse(json);
    const item = `wp-social-link wp-social-link-${attrs.service} wp-block-social-link`;
    const body = `<svg width="24" height="24" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg><span class="wp-block-social-link-label">${attrs.label}</span>`;
    if (inEditor) return `<li class="${item}"><button class="wp-block-social-link-anchor ${attrs.className || ''}">${body}</button></li>`;
    const identity = attrs.metadata?.blocksEngineSocialAnchor || {};
    return `<li class="${item} ${attrs.className || ''}"><a class="wp-block-social-link-anchor ${identity.class || ''}" style="${identity.style || ''}" href="${attrs.url}">${body}</a></li>`;
}).replace('class="wp-block-social-links', 'class="is-layout-flex wp-block-social-links');
const measure = page => page.evaluate(() => {
    const labels = [];
    const texts = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    while (texts.nextNode()) {
        if (!['Instagram', 'Facebook'].includes(texts.currentNode.data.trim())) continue;
        const range = document.createRange();
        range.selectNodeContents(texts.currentNode);
        const icon = texts.currentNode.parentElement.closest('a,button').querySelector('svg')?.getBoundingClientRect();
        const box = range.getBoundingClientRect();
        labels.push({fontSize: getComputedStyle(texts.currentNode.parentElement).fontSize, x: box.x, icon: icon ? icon.width : 0, gap: icon ? box.x - icon.right : 0});
    }
    return labels;
});
const browser = await chromium.launch({headless: true});
try {
    const page = await browser.newPage();
    for (const [name, fixture] of Object.entries(cases)) {
        if (!fixture.measured) continue;
        for (const width of [390, 1440]) {
            await page.setViewportSize({width, height: 800});
            await page.setContent(fixture.source);
            const source = await measure(page);
            assert.equal(source.length, 2);
            const show = async inEditor => {
                await page.setContent(`<!DOCTYPE html><style>${inEditor ? editor : front}</style><style>${fixture.css}</style>${render(fixture.candidate, inEditor)}`);
                return measure(page);
            };
            const copy = await show(false);
            const canvas = await show(true);
            if (process.env.REPORT) console.log(name, width, JSON.stringify({source, copy, canvas}));
            source.forEach((label, i) => {
                const where = `label ${i}, ${name} at ${width}`;
                assert.equal(copy[i].fontSize, label.fontSize, `Front end text size: ${where}`);
                assert.ok(Math.abs(copy[i].x - label.x) < 0.6, `Front end position ${copy[i].x} matches ${label.x}: ${where}`);
                assert.equal(copy[i].icon, label.icon, `Front end icon: ${where}`);
                assert.equal(canvas[i].fontSize, label.fontSize, `Editor text size: ${where}`);
                assert.ok(Math.abs(canvas[i].gap - label.gap) < 0.6, `Editor gap ${canvas[i].gap} matches ${label.gap}: ${where}`);
            });
        }
    }
    console.log('Social links visible label browser parity passed.');
} finally {
    await browser.close();
}
