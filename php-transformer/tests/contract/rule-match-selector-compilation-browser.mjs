// End-to-end check for blocks-engine#8159: a real captured page whose box-tree
// sidecar carries a `rule_matches` table compiles its author selectors to
// per-element engine classes, and the compiled page renders with identical
// computed styles on every element, its hover states and its generated
// boxes, at every captured viewport, as the same page compiled without the
// table. Block structure (and so every wrapper decision) is unchanged.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./rule-match-selector-compilation-fixture.php', import.meta.url))], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
const { compiled, baseline, viewports } = fixture;

// Every covered rule kind leaves its authored selector and ships as an engine class.
for (const [kind, authored] of [['child combinator', '.menu > .menu-list'], [':nth-child', '.cards .card:nth-child(2)'], ['adjacent sibling', '.hero .lead + .note'], ['general sibling', '.features h2 ~'], [':hover', '.cards .card:hover'], ['::before', '.hero .badge'], [':nth-child(odd)', '.features .list ']]) {
    assert.ok(baseline.css.includes(authored), `baseline ships the authored ${kind} selector ${authored}`);
    assert.ok(!compiled.css.includes(authored), `compiled output rewrites the ${kind} selector ${authored}`);
}
assert.match(compiled.css, /\.be-m-[0-9a-f]{10}(?:\.be-m-[0-9a-f]{10})*:hover\{transform:translateY\(-2px\)\}/, ':hover is re-appended to the compiled class');
assert.match(compiled.css, /\.be-m-[0-9a-f]{10}[^{]*::before\{content:"\\2014  "/, '::before is re-appended to the compiled class');
assert.match(compiled.css, /@media \(max-width:600px\)\{[^}]*\.be-m-[0-9a-f]{10}/, '@media nesting keeps compiled rules');
assert.match(compiled.css, /@keyframes fade-in\{/, 'keyframes are kept');
// Runtime-toggled and ancestor-state selectors keep their authored text.
assert.ok(compiled.css.includes('.menu.is-open .menu-list'), 'runtime-toggled class selector is unchanged');
assert.ok(compiled.css.includes('.card:hover .card-title'), 'ancestor-state selector is unchanged');

// No new folds: the block tree and its element tree are the same.
const shape = markup => [...markup.matchAll(/<!-- (\/?wp:[a-z/-]+)|<(\/?[a-z0-9]+)/g)].map(match => match[1] || match[2]);
assert.deepEqual(shape(compiled.blocks), shape(baseline.blocks), 'block and element structure is unchanged');

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage();
    const snapshot = () => page.evaluate(() => {
        const read = (element, pseudo) => {
            const style = getComputedStyle(element, pseudo);
            const out = {};
            for (let index = 0; index < style.length; index++) out[style[index]] = style.getPropertyValue(style[index]);
            return out;
        };
        return [...document.body.querySelectorAll('*')].map(element => ({
            tag: element.tagName,
            style: read(element),
            before: read(element, '::before'),
            after: read(element, '::after'),
        }));
    });
    const render = async role => {
        await page.mouse.move(0, 0);
        await page.setContent(`<!doctype html><html><head><style>${fixture[role].css}</style></head><body>${fixture[role].blocks}</body></html>`);
        // Settle the authored entrance animation before reading styles.
        await page.evaluate(() => Promise.all(document.getAnimations().map(animation => { animation.finish(); return animation.finished; })));
    };
    const differences = (expected, actual, label) => {
        assert.equal(actual.length, expected.length, `${label}: element count`);
        const found = [];
        expected.forEach((element, index) => {
            for (const part of ['style', 'before', 'after']) {
                for (const [property, value] of Object.entries(element[part])) {
                    if (actual[index][part][property] !== value) found.push(`${label} #${index} <${element.tag.toLowerCase()}>${part === 'style' ? '' : '::' + part} ${property}: ${value} -> ${actual[index][part][property]}`);
                }
            }
        });
        return found;
    };
    const found = [];
    let compared = 0;
    for (const [name, { width, height }] of Object.entries(viewports)) {
        await page.setViewportSize({ width, height });
        const states = {};
        for (const role of ['baseline', 'compiled']) {
            await render(role);
            states[role] = { rest: await snapshot(), hover: [] };
            // Hover every element an authored :hover rule styles.
            const targets = await page.evaluate(() => [...document.body.querySelectorAll('*')].map((element, index) => ({ element, index }))
                .filter(({ element }) => element.matches('article, a')).map(({ index }) => index));
            for (const index of targets) {
                await page.mouse.move(0, 0);
                const box = await page.evaluateHandle(i => document.body.querySelectorAll('*')[i], index);
                await box.asElement().hover({ force: true });
                states[role].hover.push({ index, elements: await snapshot() });
            }
        }
        found.push(...differences(states.baseline.rest, states.compiled.rest, `${name} rest`));
        compared += states.baseline.rest.length;
        assert.deepEqual(states.compiled.hover.map(hover => hover.index), states.baseline.hover.map(hover => hover.index), `${name}: hover targets`);
        states.baseline.hover.forEach((hover, position) => {
            found.push(...differences(hover.elements, states.compiled.hover[position].elements, `${name} hover #${hover.index}`));
        });
    }
    assert.deepEqual(found, [], 'compiled page renders with identical computed styles');
    const bytes = role => Buffer.byteLength(fixture[role].css);
    console.log(JSON.stringify({ viewports: Object.keys(viewports), elements_compared: compared, css_bytes: { without_table: bytes('baseline'), with_table: bytes('compiled') }, markup_bytes: { without_table: Buffer.byteLength(baseline.blocks), with_table: Buffer.byteLength(compiled.blocks) } }));
} finally {
    await browser.close();
}
