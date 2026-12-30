import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import {launchHeadlessChrome} from '../Support/headless-chrome.mjs';

// Text of a variable font must be as wide in the copy as in a source that
// declares one @font-face per weight, whatever weight the source requests.
const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixtures = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./font-face-weight-range-fixture.php', import.meta.url))], {encoding: 'utf8', maxBuffer: 1 << 26}));
const browser = await launchHeadlessChrome(chromium);
const failures = [];
try {
    const page = await browser.newPage();
    const measure = async html => {
        await page.setContent(html);
        return page.evaluate(async () => {
            await document.fonts.ready;
            const advance = selector => {
                const range = document.createRange();
                range.selectNodeContents(document.querySelector(selector));
                return Number(range.getBoundingClientRect().width.toFixed(2));
            };
            return {loaded: [...document.fonts].some(face => face.status === 'loaded'), h1: advance('h1'), p: advance('p')};
        });
    };
    // The font has a weight axis: a range face renders 560 as itself.
    const url = fixtures[0].source.match(/url\((data:[^)]+)\)/)[1];
    const range = await measure(`<style>@font-face{font-family:Sample;font-weight:500 700;src:url(${url})}h1,p{font:560 40px Sample}p{font-weight:600}</style><h1>Harbour lantern makers</h1><p>Harbour lantern makers</p>`);
    assert.ok(range.loaded && Math.abs(range.h1 - range.p) > 1, `the fixture font must vary with weight: ${JSON.stringify(range)}`);
    for (const {name, source, copy, faces, expectedFaces} of fixtures) {
        const expected = await measure(source);
        const actual = await measure(copy);
        console.log(JSON.stringify({name, faces, source: expected, copy: actual}));
        assert.ok(expected.loaded && actual.loaded, `${name}: the font loads on both pages`);
        if (faces !== expectedFaces) failures.push(`${name}: theme.json registers ${faces} faces, expected ${expectedFaces}`);
        for (const tag of ['h1', 'p']) if (Math.abs(actual[tag] - expected[tag]) > 0.05) failures.push(`${name}: ${tag} advance ${actual[tag]}px, source ${expected[tag]}px`);
    }
} finally {
    await browser.close();
}
assert.deepEqual(failures, []);
console.log('Font face weight range browser test passed.');
