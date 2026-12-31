import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { wordpressButtonCss } from './wordpress-button-css.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
const source = readFileSync(path.join(root, 'tests/fixtures/button-padding-height.html'), 'utf8');
const transform = (source) => JSON.parse(execFileSync('php', ['-r', `
require $argv[1] . '/vendor/autoload.php';
$result = (new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(base64_decode($argv[2]))->toArray();
$css = array_filter($result['assets'] ?? array(), static fn(array $asset): bool => 'css' === ($asset['kind'] ?? ''));
echo json_encode(array('html' => $result['serialized_blocks'], 'css' => implode("\\n", array_column($css, 'content'))));
`, root, Buffer.from(source).toString('base64')], { encoding: 'utf8' }));
const transformed = transform(source);
const browser = await chromium.launch({ headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 600 } });
    const measure = async (html, controls) => {
        await page.setContent(html);
        return page.evaluate((selector) => {
            const heights = [...document.querySelectorAll(selector)].map((element) => element.getBoundingClientRect().height);
            const trustTop = [...document.querySelectorAll('span, p')].find((element) => element.textContent === 'Fast turnaround').getBoundingClientRect().top;
            return { heights, trustTop };
        }, controls);
    };
    const inlinePaint = readFileSync(path.join(root, 'tests/fixtures/button-inline-paint.html'), 'utf8');
    const inlineOutput = transform(inlinePaint);
    const buttonBox = async (html, selector) => {
        await page.setContent(html);
        return page.locator(selector).evaluate(element => {
            const box = element.getBoundingClientRect();
            const style = getComputedStyle(element);
            return { width: box.width, height: box.height, padding: style.padding, background: style.backgroundColor };
        });
    };
    const sourceBox = await buttonBox(inlinePaint, 'a');
    const importedHtml = `<!doctype html><style>${wordpressButtonCss}${inlineOutput.css}</style>${inlineOutput.html}`;
    const linkBox = await buttonBox(importedHtml, '.wp-block-button__link');
    const wrapperBox = await buttonBox(importedHtml, '.wp-block-button');
    console.log(`Inline button paint: source=${JSON.stringify(sourceBox)} link=${JSON.stringify(linkBox)} wrapper=${JSON.stringify(wrapperBox)}`);
    for (const box of [linkBox, wrapperBox]) {
        assert.ok(Math.abs(box.width - sourceBox.width) <= 1, 'button width matches source');
        assert.ok(Math.abs(box.height - sourceBox.height) <= 1, 'button height matches source');
    }
    assert.equal(wrapperBox.padding, '0px', 'wrapper adds no padding');
    assert.equal(wrapperBox.background, 'rgba(0, 0, 0, 0)', 'wrapper adds no paint');
    const modifierSource = readFileSync(path.join(root, 'tests/fixtures/button-modifier-sizing.html'), 'utf8');
    for (const fixture of [modifierSource, modifierSource.replace('min-height:var(--h)', 'min-height:40px')]) {
        const output = transform(fixture);
        await page.setContent(fixture);
        const sourceMinimum = await page.locator('a').evaluate(element => getComputedStyle(element).minHeight);
        await page.setContent(`<!doctype html><style>${wordpressButtonCss}${output.css}</style>${output.html}`);
        const minimum = await page.locator('.wp-block-button__link').evaluate(element => getComputedStyle(element).minHeight);
        assert.equal(sourceMinimum, '40px');
        assert.equal(minimum, sourceMinimum, 'modifier and literal minima must reach the lowered button link');
    }
    const before = await measure(source, '.row, button');
    const after = await measure(`<!doctype html><style>${wordpressButtonCss}${transformed.css}</style>${transformed.html}`, '.row, .wp-block-buttons, .wp-block-button, .wp-block-button__link');
    console.log(`Padded button geometry: source=${JSON.stringify(before)} transformed=${JSON.stringify(after)}`);
    assert.ok(before.heights.every((height) => Math.abs(height - 48) < 0.1));
    assert.ok(after.heights.every((height) => Math.abs(height - 48) < 0.1), 'row and all button carriers must contain the padded 48px control');
    assert.ok(Math.abs(after.trustTop - before.trustTop) < 0.1, 'following content must retain its source position');
    for (const [name, css, control] of [
        ['stretch', '.cta{height:auto;padding:12px 24px;display:inline-block;background:#4c2929;color:#fff}.fluid-engine .sqs-stretched .cta{height:100%;display:flex;flex:1;padding-top:0;padding-bottom:0}', '<div class="fluid-engine"><div class="sqs-stretched" style="height:78px"><a class="cta" href="/order">Order</a></div></div>'],
        ['tall', '*{box-sizing:border-box}.btn{display:inline-flex;align-items:center;height:60px;padding:8px 16px}', '<div><button class="btn">Quote</button></div>'],
        ['borderbox', '*{box-sizing:border-box;border:0 solid}.btn{display:inline-flex;align-items:center;height:2.25rem;padding:1.5rem 1.75rem;background:#fff}', '<div><button class="btn">Quote</button></div>'],
        ['contentbox', '.btn{box-sizing:content-box;border:0;display:inline-flex;align-items:center;height:2.25rem;padding:1.5rem 1.75rem;background:#fff}', '<div><button class="btn">Quote</button></div>'],
    ]) {
        const fixture = `<!doctype html><style>${css}</style>${control}<p>after</p>`;
        const output = transform(fixture);
        const geometry = async (html, selector) => {
            await page.setContent(html);
            return page.evaluate((selector) => ({
                link: document.querySelector(selector).getBoundingClientRect().height,
                // A layout-neutral wrapper is display:contents and generates no box.
                wrapper: ((wrapper) => wrapper && 'contents' !== getComputedStyle(wrapper).display ? wrapper.getBoundingClientRect().height : null)(document.querySelector('.wp-block-buttons')),
                after: [...document.querySelectorAll('p')].find(p => p.textContent === 'after').getBoundingClientRect().top,
            }), selector);
        };
        const expected = await geometry(fixture, 'button, a');
        const actual = await geometry(`<!doctype html><style>${wordpressButtonCss}${output.css}</style>${output.html}`, '.wp-block-button__link');
        console.log(`${name}: source=${JSON.stringify(expected)} transformed=${JSON.stringify(actual)}`);
        for (const key of ['link', 'wrapper', 'after']) {
            if (key === 'wrapper' && actual.wrapper === null) continue;
            assert.ok(Math.abs(actual[key] - expected[key === 'wrapper' ? 'link' : key]) <= 1, `${name} ${key} must match source`);
        }
    }
    // The capture overlay swaps a device's classes in at runtime, onto the
    // core/button wrapper. That wrapper generates no box here, so the height
    // those classes set must act on the link.
    const deviceAttribute = 'data-blocks-engine-capture-device-class';
    const deviceBase = '.row{display:flex;flex-direction:column}.cta{display:flex;align-items:center;box-sizing:content-box;padding:14px 16px;border:0;font-size:14px;line-height:20px;background:#246;color:#fff}';
    for (const [name, css, desktop, phone] of [
        ['maximum', '.cta.cta--phone{max-height:14px}', 48, 42],
        ['minimum', '.cta.cta--phone{min-height:30px}', 48, 58],
        ['height', '.cta.cta--phone{height:14px}', 48, 42],
        ['height over a resting height', '.cta{height:24px}.cta.cta--phone{height:14px}', 52, 42],
        ['maximum by tag', 'button.cta--phone{max-height:14px}', 48, 42],
        ['padding', '.cta.cta--phone{padding:10px 16px}', 48, 40],
        ['one padding side', '.cta.cta--phone{padding-top:10px}', 48, 44],
        ['padding under a condition', '@media (max-width:600px){.cta.cta--phone{padding:10px 16px}}', 48, 40],
        ['padding of a weaker rule', '.row .cta{padding:14px 16px}.cta.cta--phone{padding:10px 16px}', 48, 40],
        ['padding a stronger rule keeps', '.row .cta.cta{padding:14px 16px}.cta.cta--phone{padding:10px 16px}', 48, 48],
        ['maximum under a condition', '@media (max-width:600px){.cta.cta--phone{max-height:14px}}', 48, 42],
    ]) {
        const classes = JSON.stringify({ desktop: 'cta', mobile: 'cta cta--phone' }).replaceAll('"', '&quot;');
        const fixture = `<!doctype html><style>${deviceBase}${css}</style><div class="row"><button type="button" class="cta" ${deviceAttribute}="${classes}">Order</button></div>`;
        const output = transform(fixture);
        const heights = async (html, selector) => {
            const measured = [];
            for (const width of [1440, 390]) {
                await page.setViewportSize({ width, height: 600 });
                await page.setContent(html);
                if (390 === width) {
                    await page.evaluate(() => document.querySelectorAll('.cta').forEach(element => element.classList.add('cta--phone')));
                }
                measured.push(await page.locator(selector).evaluate(element => element.getBoundingClientRect().height));
            }
            return measured;
        };
        const expected = await heights(fixture, 'button');
        const actual = await heights(`<!doctype html><style>${wordpressButtonCss}${output.css}</style>${output.html}`, '.wp-block-button__link');
        console.log(`Device class ${name}: source=${expected} transformed=${actual}`);
        assert.deepEqual(expected, [desktop, phone]);
        assert.deepEqual(actual, expected, `device class ${name} must reach the button link`);
    }
    await page.setViewportSize({ width: 1440, height: 600 });
    const mixed = readFileSync(path.join(root, 'tests/fixtures/button-mixed-padding-height.html'), 'utf8');
    const mixedOutput = transform(mixed);
    const expectedMixed = await measure(mixed, 'button');
    await page.setContent(`<!doctype html><style>${wordpressButtonCss}${mixedOutput.css}</style>${mixedOutput.html}`);
    const actualMixed = await page.evaluate(() => ({
        heights: [...document.querySelectorAll('.wp-block-buttons, .wp-block-button, .wp-block-button__link')].map(element => element.getBoundingClientRect().height),
        trustTop: [...document.querySelectorAll('span, p')].find(element => element.textContent === 'Fast turnaround').getBoundingClientRect().top,
    }));
    console.log(`Mixed button geometry: source=${JSON.stringify(expectedMixed)} transformed=${JSON.stringify(actualMixed)}`);
    assert.equal(actualMixed.heights.length, 9);
    actualMixed.heights.forEach((height, index) => {
        assert.ok(Math.abs(height - expectedMixed.heights[Math.floor(index / 3)]) <= 1, `mixed carrier ${index} must match source`);
    });
    assert.ok(Math.abs(actualMixed.trustTop - expectedMixed.trustTop) <= 1, 'mixed trust row must match source');
    const stretched = `<style>.cta{height:auto;display:inline-block;padding:12px 24px;background:#4c2929;color:#fff}.fluid-engine .sqs-stretched .cta{height:100%;display:flex;flex:1;padding-top:0;padding-bottom:0;align-items:center;justify-content:center}</style>
<div class="fluid-engine"><div class="sqs-stretched" style="height:78px"><a class="cta" href="/order">Order Now</a></div></div>`;
    const stretchedOutput = transform(stretched);
    await page.setContent(stretched);
    const sourceHeight = await page.locator('.cta').evaluate((element) => element.getBoundingClientRect().height);
    await page.setContent(`<!doctype html><style>${wordpressButtonCss}${stretchedOutput.css}</style>${stretchedOutput.html}`);
    const linkHeight = await page.locator('.wp-block-button__link').evaluate((element) => element.getBoundingClientRect().height);
    console.log(`Stretched button geometry: source=${sourceHeight} transformed=${linkHeight}`);
    assert.equal(sourceHeight, 78);
    assert.equal(linkHeight, 78, 'percentage height must resolve through the wrapper chain');
} finally {
    await browser.close();
}
console.log('Padded button height geometry passed');
