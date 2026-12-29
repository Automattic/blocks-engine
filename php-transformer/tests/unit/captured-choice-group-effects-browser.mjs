import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');

const fixture = fileURLToPath(new URL('../fixtures/choice-effects-page.php', import.meta.url));
const visit = { address: false, hint: false, button: 'Book' };
const deliver = { address: true, hint: true, button: 'Send it' };

const browser = await chromium.launch();
try {
    for (const [name, args, rest] of [
        ['a button', [''], visit],
        ['a full-width button with an id', [' id="send" style="width:100%"'], visit],
        ['a label an editor renamed', ['', 'Reserve'], { ...visit, button: 'Reserve' }],
    ]) {
        const page = await browser.newPage({ viewport: { width: 800, height: 600 } });
        await page.setContent(execFileSync('php', [fixture, ...args], { encoding: 'utf8' }));
        const read = () => page.evaluate(() => ({
            address: document.querySelector('[name="address"]').checkVisibility(),
            hint: [...document.querySelectorAll('p')].find((p) => p.textContent.includes('weekdays')).checkVisibility(),
            button: document.querySelector('button[type="submit"]').textContent,
        }));
        assert.deepEqual(await read(), rest, `${name}: the page rests as published`);
        for (const [choice, expected] of [['Deliver', deliver], ['Visit', rest], ['Deliver', deliver]]) {
            await page.getByRole('button', { name: choice }).click();
            assert.deepEqual(await read(), expected, `${name}: "${choice}" shows its fields and names the action`);
        }
        await page.close();
    }
} finally {
    await browser.close();
}
console.log('OK: captured-choice-group-effects-browser passed');
