// Each menu kept in its source panel puts its links where the source does.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'navigation-list-display-'));
let fixtures;
try {
    const fixture = path.join(directory, 'cases.json');
    execFileSync('php', [fileURLToPath(new URL('../contract/navigation-source-panel-list-display.php', import.meta.url)), fixture], { stdio: 'inherit' });
    fixtures = JSON.parse(fs.readFileSync(fixture, 'utf8'));
} finally {
    fs.rmSync(directory, { recursive: true, force: true });
}
const browser = await chromium.launch(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : {});
const failures = [];
try {
    const page = await browser.newPage();
    // Boxes are relative to the panel, whose own place is not under test.
    const boxes = async html => {
        await page.setContent(html);
        return page.evaluate(() => {
            const panel = document.getElementById('drawer');
            // Keep the surrounding drawer out of the geometry comparison:
            // the static renderer does not render the source's toggle.
            panel.hidden = false;
            panel.style.display = 'flow-root';
            document.querySelector('.toggle')?.remove();
            const origin = panel.getBoundingClientRect();
            return [...panel.querySelectorAll('a')].map(link => {
                const box = link.getBoundingClientRect();
                return [box.x - origin.x, box.y - origin.y, box.width, box.height].map(Math.round);
            });
        });
    };
    const presentation = selector => page.locator(selector).evaluate(nav => [nav, nav.querySelector('ul'), ...nav.querySelectorAll('a')].map(node => {
        const { x, y, width, height } = node.getBoundingClientRect();
        const { backgroundColor, color, fontWeight } = getComputedStyle(node);
        return [[x, y, width, height].map(Math.round), backgroundColor, color, fontWeight];
    }));
    for (const [name, { source, native, css }] of Object.entries(fixtures.panels)) {
        for (const width of [390, 700, 991, 992, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            const expected = await boxes(source);
            const actual = await boxes(`<!doctype html><style>${css}</style>${native}`);
            assert.equal(expected.length, 3);
            try {
                assert.deepEqual(actual, expected);
                if (name === 'boxed grid navigation' && [390, 1440].includes(width)) {
                    const imported = await presentation('nav.menu');
                    await boxes(source);
                    assert.deepEqual(imported, await presentation('nav.menu'));
                }
            } catch (error) {
                failures.push(`${name} at ${width}px: ${error.message}`);
            }
        }
    }
    const { source, native, coreCss, frontendCss, editorCss, editorRuntime, editorItem } = fixtures.mobile;
    const layout = async (html, selector, editor = false) => {
        await page.setContent(html);
        if (editor) {
            // Run the emitted editor hook with block-editor's minimal API
            // surface; the starting markup has no aria-current from PHP.
            await page.evaluate(() => {
                window.wp = {
                    hooks: { addFilter: (_hook, _name, component) => { window.previewItem = component; } },
                    compose: { createHigherOrderComponent: create => create(() => null) },
                    data: { useSelect: select => select(() => null) },
                    element: { useState: value => [value, () => {}], useEffect: effect => effect(), createElement: () => null },
                };
                const item = document.querySelector('.wp-block-navigation-item:has([aria-current])');
                item.id = 'block-current-preview';
                item.querySelector('[aria-current]').removeAttribute('aria-current');
            });
            await page.addScriptTag({ content: editorRuntime });
            await page.evaluate(attributes => window.previewItem({ name: 'core/navigation-link', clientId: 'current-preview', attributes }), editorItem);
            assert.equal(await page.locator('#block-current-preview a').getAttribute('aria-current'), 'page');
        }
        return page.locator(selector).evaluate(list => {
            const style = getComputedStyle(list);
            const origin = list.getBoundingClientRect();
            const boxes = [...list.querySelectorAll('a')].map(link => {
                const box = link.getBoundingClientRect();
                return [box.x - origin.x, box.y - origin.y, box.width, box.height].map(Math.round);
            });
            return [style.display, style.columnGap, style.justifyContent, boxes];
        });
    };
    for (const width of [390, 740, 741, 1100]) {
        await page.setViewportSize({ width, height: 900 });
        const openSource = source.replace('id="menu"', 'id="menu" class="open"').replace(/<button[^>]*>Menu<\/button>/, '');
        const expected = await layout(openSource, '#menu ul');
        const expectedPresentation = await presentation('#menu');
        for (const editor of [false, true]) {
            const rendered = native.replaceAll('class="wp-block-navigation-item ', 'class="wp-block-navigation-item wp-block-navigation-link ');
            const markup = editor
                ? `<div class="editor-styles-wrapper">${rendered.replace(/class="wp-block-navigation__container [^"]*"/, 'class="wp-block-navigation__container"')}</div>`
                : rendered.replace(/(<ul class="wp-block-navigation__container[^>]*>.*?<\/ul>)/s, (_, list) =>
                    `<div class="wp-block-navigation__responsive-container${width <= 740 ? ' is-menu-open' : ''}"><div class="wp-block-navigation__responsive-close"><div class="wp-block-navigation__responsive-dialog"><div class="wp-block-navigation__responsive-container-content">${list}</div></div></div></div>`);
            const html = `<!doctype html><style>${coreCss}\n${editor ? editorCss : frontendCss}</style>${markup}`;
            const actual = await layout(html, '.wp-block-navigation__container', editor);
            const label = `${width}px ${editor ? 'editor' : 'published'}`;
            assert.deepEqual(actual, expected, label);
            assert.deepEqual(await presentation('#menu'), expectedPresentation, label);
            const transports = page.locator('nav.wp-block-navigation, .wp-block-navigation__responsive-container, .wp-block-navigation__responsive-close, .wp-block-navigation__responsive-dialog, .wp-block-navigation__responsive-container-content');
            assert.deepEqual(await transports.evaluateAll(nodes => nodes.map(node => getComputedStyle(node).display)), Array(editor ? 1 : 5).fill('contents'), label);
            if (!editor && width <= 740) {
                const panel = page.locator('.wp-block-navigation__responsive-container');
                assert.equal(await panel.evaluate(node => {
                    node.classList.remove('is-menu-open');
                    return getComputedStyle(node).display;
                }), 'none', `${width}px closed overlay`);
                const closed = await presentation('#menu');
                await page.setContent(source);
                assert.deepEqual(closed.map(([box]) => box), (await presentation('#menu')).map(([box]) => box), `${width}px closed geometry`);
            }
        }
    }
} finally {
    await browser.close();
}
assert.deepEqual(failures, []);
console.log('Source panel list display browser check passed');
