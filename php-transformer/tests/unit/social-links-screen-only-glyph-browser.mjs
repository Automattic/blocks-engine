import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';

// Builder social icons name each link through a clipped screen-reader label
// placed before the SVG, inside an inline-block row whose items share a line
// (Elementor: `.elementor-screen-only` + `.elementor-grid-0` word spacing).
// The converted row must paint each icon at its source size, side by side.
const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.BLOCK_LIBRARY_CSS, 'Set BLOCK_LIBRARY_CSS to WordPress block-library/style.min.css');
const core = readFileSync(process.env.BLOCK_LIBRARY_CSS, 'utf8');
const fixturePath = fileURLToPath(new URL('./social-links-screen-only-glyph-fixture.php', import.meta.url));
const fixture = JSON.parse(execFileSync('php', ['-d', 'error_reporting=' + (32767 & ~8192), '-r', `echo json_encode(require ${JSON.stringify(fixturePath)});`], {encoding: 'utf8'}));
// Core's dynamic social-link render: the item carries the icon color, the
// anchor its transported source attributes, the svg is core's service glyph.
const iconColor = fixture.candidate.match(/"iconColorValue":"([^"]+)"/)?.[1];
const candidate = fixture.candidate.replace(/<!-- wp:social-link (\{.*?\}) \/-->/g, (_, json) => {
    const attrs = JSON.parse(json);
    const anchor = attrs.metadata?.blocksEngineSocialAnchor ?? {};
    return `<li style="color:${iconColor}" class="wp-social-link wp-social-link-${attrs.service} wp-block-social-link ${attrs.className ?? ''}"><a class="wp-block-social-link-anchor ${anchor.class ?? ''}" href="${attrs.url}"><svg width="24" height="24" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg><span class="wp-block-social-link-label screen-reader-text">${attrs.label}</span></a></li>`;
}).replace(/<!-- \/?wp:[^>]*-->/g, '');
const boxes = page => page.locator('svg').evaluateAll(svgs => svgs.map(svg => {
    const box = svg.getBoundingClientRect();
    return {x: box.x, y: box.y, width: box.width, height: box.height};
}));
const browser = await chromium.launch({headless: true});
try {
    const page = await browser.newPage({viewport: {width: 1440, height: 400}});
    await page.setContent(fixture.source);
    const source = await boxes(page);
    await page.setContent(`<style>${core}</style><style>${fixture.css}</style>${candidate}`);
    const copy = await boxes(page);
    assert.equal(source.length, 3);
    assert.equal(copy.length, 3, 'Each source link becomes one core icon');
    for (const box of copy) {
        assert.deepEqual([box.width, box.height], [18, 18], 'Core icons keep the source glyph size, not the clipped label box');
    }
    assert.ok(copy.every(box => box.y === copy[0].y), 'The icons share one line as the source items do');
    assert.ok(copy[1].x - copy[0].x >= source[1].x - source[0].x && copy[2].x > copy[1].x, 'The icons keep their source order and spacing on the line');
    console.log('Social screen-only glyph browser parity passed.');
} finally {
    await browser.close();
}
