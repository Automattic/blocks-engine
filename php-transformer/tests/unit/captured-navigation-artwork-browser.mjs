import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const cases = JSON.parse(execFileSync('php', [fileURLToPath(new URL('../fixtures/render-captured-navigation-artwork.php', import.meta.url))], {encoding: 'utf8'}));
const core = readFileSync(new URL('../fixtures/core-navigation-style.css', import.meta.url), 'utf8');
const browser = await chromium.launch({executablePath: process.env.CHROME_PATH || undefined});
try {
    const page = await browser.newPage({viewport: {width: 390, height: 800}});
    const boxes = control => control.evaluate(button => {
        const box = ({x, y, width, height}) => [x, y, width, height].map(n => Math.round(n * 10) / 10);
        const lines = [];
        for (const node of button.children) {
            if (getComputedStyle(node).display === 'none') continue;
            if (node instanceof SVGSVGElement) {
                for (const path of node.querySelectorAll('path')) {
                    const stroke = parseFloat(getComputedStyle(path).strokeWidth);
                    const matrix = path.getScreenCTM();
                    // The capture draws three horizontal subpaths with round caps.
                    for (const [, x, y, length] of path.getAttribute('d').matchAll(/M(\d+) (\d+)h(\d+)/g)) {
                        const point = new DOMPoint(+x - stroke / 2, +y - stroke / 2).matrixTransform(matrix);
                        lines.push(box({x: point.x, y: point.y, width: (+length + stroke) * matrix.a, height: stroke * matrix.d}));
                    }
                }
            } else {
                lines.push(box(node.getBoundingClientRect()));
            }
        }
        return {button: box(button.getBoundingClientRect()), lines};
    });
    for (const {capture, source, candidate, css} of cases) {
        await page.setContent(source);
        const expected = await boxes(page.locator('header button'));
        assert.equal(expected.lines.length, capture === 15 ? 3 : 2);
        await page.setContent(`<!doctype html><style>body{margin:0}${core}${css}</style>${candidate}`);
        const open = page.getByRole('button', {name: 'Open menu'});
        assert.deepEqual(await boxes(open), expected, `capture ${capture}: button and each line at 390px`);
        // Stand in for Core's interactivity store; the import only replaces
        // the button's children, not the control that receives the event.
        await page.evaluate(() => {
            const overlay = document.querySelector('.wp-block-navigation__responsive-container');
            document.querySelector('[data-wp-on--click="actions.openMenuOnClick"]').onclick = () => overlay.classList.add('is-menu-open');
            document.querySelector('[data-wp-on--click="actions.closeMenuOnClick"]').onclick = () => overlay.classList.remove('is-menu-open');
        });
        const panel = page.locator('.wp-block-navigation__responsive-container');
        assert.equal(await panel.isVisible(), false);
        await open.click();
        assert.equal(await panel.isVisible(), true);
        await page.getByRole('button', {name: 'Close menu'}).click();
        assert.equal(await panel.isVisible(), false);
    }
} finally {
    await browser.close();
}
console.log('captured-navigation-artwork-browser: passed');
