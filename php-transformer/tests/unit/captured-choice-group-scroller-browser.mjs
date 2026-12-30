import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');

const script = execFileSync('php', ['-r', 'require $argv[1]; echo Automattic\\BlocksEngine\\PhpTransformer\\WordPress\\CapturedChoiceGroupScript::viewScript();', fileURLToPath(new URL('../../vendor/autoload.php', import.meta.url))], { encoding: 'utf8' });

const config = JSON.stringify({
    choices: [0, 1, 2].map((index) => ({ index })),
    states: [0, 1, 2].map((selectedIndex) => ({
        selectedIndex,
        selected: [0, 1, 2].map((index) => index === selectedIndex),
        bindings: [0, 1, 2].map((index) => ({ choiceIndex: index, nodes: [{ path: [], attributes: { 'aria-current': String(index === selectedIndex) } }] })),
    })),
    scroller: { key: '0', children: [0, 1, 2] },
});
const gallery = (device) => `<div class="gallery ${device}"><div class="row" data-blocks-engine-choice-scroller="0"><i></i><i></i><i></i></div><div data-blocks-engine-choice-group="true" data-blocks-engine-choice-config='${config}'>${
    [0, 1, 2].map((index) => `<button data-blocks-engine-choice-index="${index}">${index}</button>`).join('')
}</div></div>`;
const html = (dir) => `<style>.row{display:flex;overflow-x:auto;width:50vw;gap:8px}.row i{flex:0 0 100%;height:50px}
    .phone{display:none}@media(max-width:600px){.phone{display:block}.desktop{display:none}.row{width:80vw}}</style><body dir="${dir}">${gallery('desktop')}${gallery('phone')}`;

const browser = await chromium.launch();
try {
    for (const [name, width, step, dir] of [['desktop', 1000, 508, 'ltr'], ['phone', 500, 408, 'ltr'], ['right to left', 1000, -508, 'rtl']]) {
        const page = await browser.newPage({ viewport: { width, height: 400 } });
        await page.setContent(html(dir));
        await page.addScriptTag({ content: script });
        // The copy this viewport shows: where its row rests and which dot is current.
        const settles = async (child, message) => {
            const expected = { left: step * child || 0, current: String(child) };
            const read = () => page.evaluate(() => {
                const shown = [...document.querySelectorAll('.gallery')].find((element) => element.offsetWidth);
                return { left: Math.round(shown.querySelector('.row').scrollLeft), current: [...shown.querySelectorAll('[aria-current="true"]')].map((dot) => dot.textContent).join() };
            });
            for (let wait = 0; wait < 40 && JSON.stringify(await read()) !== JSON.stringify(expected); wait++) await page.waitForTimeout(50);
            assert.deepEqual(await read(), expected, `${name}: ${message}`);
        };
        const dots = page.locator('button:visible');
        for (const child of [2, 0, 1]) {
            await dots.nth(child).click();
            await settles(child, `dot ${child + 1} scrolls the row to its slide and becomes current`);
        }
        await page.locator('.row:visible').evaluate((row, left) => row.scrollTo({ left, behavior: 'instant' }), step * 2);
        await settles(2, 'swiping the row moves the current dot');
        await page.close();
    }
} finally {
    await browser.close();
}
console.log('OK: captured-choice-group-scroller-browser passed');
