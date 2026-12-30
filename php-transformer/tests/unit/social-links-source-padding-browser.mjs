import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
assert.ok(process.env.WP_BLOCKS_DIR, 'Set WP_BLOCKS_DIR to WordPress wp-includes/blocks');
const coreCss = name => readFileSync(join(process.env.WP_BLOCKS_DIR, name), 'utf8');
const front = coreCss('social-links/style.css') + '.screen-reader-text{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}';
const editor = front + coreCss('social-links/editor.css') + coreCss('social-link/editor.css');
const cases = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./social-links-source-padding.php', import.meta.url)), '--json'], {encoding: 'utf8'}));

// Core's two dynamic topologies: the block class sits on the li around a link
// on the front end, and on the button inside the li in the editor.
const render = (markup, inEditor) => markup.replace(/<!-- wp:social-link (\{.*?\}) \/-->/g, (_, json) => {
    const attrs = JSON.parse(json);
    const item = `wp-social-link wp-social-link-${attrs.service} wp-block-social-link`;
    const icon = '<svg width="24" height="24" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg>';
    if (inEditor) return `<li class="${item}"><button class="wp-block-social-link-anchor ${attrs.className}">${icon}</button></li>`;
    const identity = attrs.metadata.blocksEngineSocialAnchor;
    return `<li class="${item} ${attrs.className}"><a class="wp-block-social-link-anchor ${identity.class}" style="${identity.style || ''}" href="${attrs.url}">${icon}<span class="wp-block-social-link-label screen-reader-text">${attrs.label}</span></a></li>`;
});
const measure = page => page.locator('.social-icons').evaluate(row => ({
    text: document.querySelector('.bar p').getBoundingClientRect().x,
    links: [...row.querySelectorAll('a,button')].map(link => {
        const style = getComputedStyle(link);
        return {width: link.getBoundingClientRect().width, padding: ['Top', 'Right', 'Bottom', 'Left'].map(side => style['padding' + side]).join(' ')};
    }),
}));
const browser = await chromium.launch({headless: true});
try {
    const page = await browser.newPage();
    for (const [name, fixture] of Object.entries(cases)) {
        for (const width of [390, 768, 1440]) {
            await page.setViewportSize({width, height: 800});
            await page.setContent(fixture.source);
            const source = await measure(page);
            assert.equal(source.links.length, 3);
            // Core's sheet can load on either side of the compiled one.
            for (const coreFirst of [true, false]) {
                const styles = css => (coreFirst ? [css, fixture.css] : [fixture.css, css]).map(sheet => `<style>${sheet}</style>`).join('');
                await page.setContent(`<!DOCTYPE html>${styles(front)}${render(fixture.candidate, false)}`);
                const copy = await measure(page);
                const where = `${name} at ${width}, core ${coreFirst ? 'first' : 'last'}`;
                if (process.env.REPORT) console.log(where, JSON.stringify({source, copy}));
                assert.deepEqual(copy.links.map(link => link.padding), source.links.map(link => link.padding), `Front end padding: ${where}`);
                // Without its stylesheet the source paints no font icon to compare.
                if (fixture.source.includes('<style>')) copy.links.forEach((link, i) => assert.ok(Math.abs(link.width - source.links[i].width) < 0.6, `Link ${i} width ${link.width} matches ${source.links[i].width}: ${where}`));
                if (fixture.source.includes('<style>')) assert.ok(Math.abs(copy.text - source.text) < 1, `The neighbouring text stays put: ${where}`);
                await page.setContent(`<!DOCTYPE html>${styles(editor)}${render(fixture.candidate, true)}`);
                const canvas = await measure(page);
                assert.deepEqual(canvas.links.map(link => link.padding), source.links.map(link => link.padding), `Editor padding: ${where}`);
            }
        }
    }
    console.log('Social link source padding browser parity passed.');
} finally {
    await browser.close();
}
