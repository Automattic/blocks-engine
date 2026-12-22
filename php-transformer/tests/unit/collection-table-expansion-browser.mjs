import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { chromium } from '../../tools/visual-parity/node_modules/playwright/index.mjs';

const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('collection-table-expansion.php', import.meta.url)), '--browser']));
const modules = new URL('../../tools/visual-parity/node_modules/', import.meta.url);
const imports = {
    '@wordpress/interactivity': '/@wordpress/interactivity/build-module/index.mjs',
    preact: '/preact/dist/preact.module.js',
    'preact/hooks': '/preact/hooks/dist/hooks.module.js',
    '@preact/signals': '/@preact/signals/dist/signals.module.js',
    '@preact/signals-core': '/@preact/signals-core/dist/signals-core.module.js',
};
const browser = await chromium.launch();
try {
    for (const variant of ['preserved', 'native', 'edited']) {
        const page = await browser.newPage();
        page.setDefaultTimeout(4000);
        let markup = fixture[variant] ?? fixture.native;
        if (variant === 'edited') {
            markup = markup.replace('</tbody>', '<tr><td>Added</td></tr></tbody>')
                .replace('<figure', '<button id="other" data-wp-bind--aria-expanded="other::state.open">Details</button><figure');
        }
        await page.route('**/*', (route) => {
            const path = new URL(route.request().url()).pathname;
            if (path === '/') return route.fulfill({ contentType: 'text/html', body:
                `<style>${fixture.css}.btn{display:inline-flex}.icon-16{width:16px;height:16px}.icon-16 svg{width:100%;height:100%}</style><script type="importmap">${JSON.stringify({ imports })}</script>${markup}<script type="module">${fixture.view}</script>` });
            if (!path.endsWith('.js') && !path.endsWith('.mjs')) return route.abort();
            return route.fulfill({ contentType: 'text/javascript', path: fileURLToPath(new URL(path.slice(1), modules)) });
        });
        page.on('pageerror', (error) => { throw error; });
        await page.goto('https://example.test/');
        const button = page.locator('#more');
        const rows = page.locator('tbody > tr:visible');
        if (variant === 'edited') {
            await button.waitFor({ state: 'hidden' });
            assert.equal(await rows.count(), 3);
            assert.equal(await page.locator('#other').isVisible(), true);
        } else {
            await page.locator('tbody > tr[hidden]').waitFor({ state: 'attached' });
            assert.equal(await rows.count(), 1);
            const icon = await button.locator('svg').boundingBox();
            assert.deepEqual([icon.width, icon.height], [16, 16]);
            assert.equal(await page.locator('tbody').getAttribute('id'), await button.getAttribute('aria-controls'));
            for (const expanded of [true, false]) {
                await button.click();
                await page.locator(`#more[aria-expanded="${expanded}"]`).waitFor();
                await page.locator('tbody > tr:nth-child(2)').waitFor({ state: expanded ? 'visible' : 'hidden' });
                assert.equal(await rows.count(), expanded ? 2 : 1);
                assert.equal(await button.getAttribute('class'), 'btn');
            }
        }
        await page.close();
    }
} finally {
    await browser.close();
}
