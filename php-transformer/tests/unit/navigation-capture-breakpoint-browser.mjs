import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const cases = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./navigation-item-breakpoint-display.php', import.meta.url)), '--json'], { encoding: 'utf8' }));
const core = readFileSync(new URL('../fixtures/core-navigation-style.css', import.meta.url), 'utf8');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH || undefined });
try {
    const page = await browser.newPage();
    // Compare flex item positions, not just anchor visibility: hiding an
    // anchor can still leave an empty <li> and a second gap in the row.
    const layoutOf = () => page.locator('nav').evaluate(nav => ({
        alignItems: getComputedStyle(nav).alignItems,
        items: [...nav.querySelectorAll('a')].map(link => {
            const box = link.getBoundingClientRect();
            return box.width ? [link.textContent, box.left - nav.getBoundingClientRect().left] : null;
        }),
    }));
    for (const { source, css, markup } of cases) {
        const [, root] = markup.match(/<!-- wp:navigation (\{.*?\}) -->/);
        const { className, style } = JSON.parse(root);
        const items = [...markup.matchAll(/<!-- wp:navigation-link (\{.*?\}) \/-->/g)].map(([, json]) => {
            const item = JSON.parse(json);
            const anchorClasses = item.metadata?.blocksEngineNavigationAnchor?.className || '';
            return `<li class="wp-block-navigation-item ${item.className || ''}"><a class="wp-block-navigation-item__content ${anchorClasses}" href="${item.url}">${item.label}</a></li>`;
        }).join('');
        const layout = `body .is-layout-flex{display:flex;align-items:center;flex-wrap:nowrap;gap:${style?.spacing?.blockGap || '0px'}}`;
        const native = `<header><nav class="wp-block-navigation is-layout-flex ${className}"><ul class="wp-block-navigation wp-block-navigation__container ${className}">${items}</ul></nav></header>`;
        for (const width of [390, 900]) {
            await page.setViewportSize({ width, height: 600 });
            await page.setContent(source);
            const expected = await layoutOf();
            await page.setContent(`<!doctype html><style>${core}${layout}${css}</style>${native}`);
            assert.deepEqual(await layoutOf(), expected, `navigation layout at ${width}px`);
        }
    }
} finally {
    await browser.close();
}
console.log('navigation-capture-breakpoint-browser: passed');
