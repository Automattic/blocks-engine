import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const wordpress = process.env.WORDPRESS_ROOT || path.join(process.env.RUNNER_TEMP || '.', 'wordpress');
const fixture = fileURLToPath(new URL('../Support/visual-content-editor-parity-fixture.php', import.meta.url));
const packages = JSON.parse(execFileSync('php', ['-r', 'echo json_encode(require $argv[1]);', path.join(wordpress, 'wp-includes/assets/script-loader-packages.php')], { encoding: 'utf8' }));
const vendors = { react: [], 'react-dom': ['react'], 'react-jsx-runtime': ['react'], moment: [], lodash: [], 'wp-polyfill': [] };
const scripts = new Set();
function add(handle) {
    if (scripts.has(handle)) return;
    const slug = handle.replace(/^wp-/, '');
    for (const dependency of vendors[handle] ?? packages[slug + '.js'].dependencies) add(dependency);
    scripts.add(handle);
}
add('react-dom');
add('wp-block-library');
const core = (...files) => files.map(file => readFileSync(path.join(wordpress, 'wp-includes/css/dist', file + '.min.css'), 'utf8')).join('\n');
const cases = [
    {
        name: 'auto-sized grid buttons containing out-of-flow photos',
        html: `<style>
            .tiles{display:grid;grid-template-columns:repeat(2,1fr);gap:16px;width:600px}
            .tiles button{border:0;padding:0;position:relative;overflow:hidden;aspect-ratio:4/5}
            .tiles button:nth-child(3){grid-column:1/-1;aspect-ratio:3/2}
            .tiles img{display:block;position:absolute;inset:0;width:100%;height:100%;object-fit:cover}
        </style><main><div class="tiles">${['Oak', 'Elm', 'Fir'].map(name => `<button type="button"><img src="http://editor.test/photo.svg" alt="${name}"></button>`).join('')}</div></main>`,
        scope: '.tiles', published: 'img', editor: 'img', type: 'core/image', count: 3,
    },
    {
        name: 'CSS-painted empty format tags in a list',
        html: `<style>
            .plot{display:grid;grid-template-columns:repeat(2,1fr);align-items:end;gap:12px;list-style:none;margin:0;padding:0;width:350px}
            .plot li{text-align:center;font:16px/24px sans-serif}
            .plot b{display:block}.plot i{display:block;height:calc(var(--score)*12px);background:#1d51a0;margin:4px 0 6px}
            .plot li:last-child i{background:#c63215}
        </style><main><ol class="plot"><li style="--score:5"><b>5</b><i></i><span>Sat</span></li><li style="--score:8"><b>8</b><i></i><span>Sun</span></li></ol></main>`,
        scope: '.plot', published: 'li :is(i,.blocks-engine-empty-visual-group)', editor: 'li .blocks-engine-empty-visual-group', type: 'core/group', count: 2,
        paint: ['rgb(29, 81, 160)', 'rgb(198, 50, 21)'],
        // The section's content-only lock protects its structure, the bars too.
        locked: true,
    },
];

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
try {
    const context = await browser.newContext({ viewport: { width: 1000, height: 800 } });
    await context.route('http://editor.test/**', route => route.request().url().endsWith('.svg')
        ? route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300"><rect width="400" height="300" fill="#b45"/></svg>' })
        : route.fulfill({ contentType: 'text/html', body: '<!doctype html><div id="root"></div>' }));
    const page = await context.newPage();
    const published = await context.newPage();
    page.setDefaultTimeout(4000);
    await published.goto('http://editor.test/');
    await page.goto('http://editor.test/');
    await page.addStyleTag({ content: core('components/style', 'block-editor/style') + 'body{margin:0}iframe{width:1000px;min-width:1000px;border:0}' });
    for (const handle of scripts) {
        const file = handle in vendors ? 'vendor/' + handle : handle.slice(3);
        await page.addScriptTag({ path: path.join(wordpress, 'wp-includes/js/dist', file + '.min.js') });
    }
    await page.evaluate(() => wp.blockLibrary.registerCoreBlocks());
    const canvas = page.frameLocator('iframe[name="editor-canvas"]');
    // The template canvas's global styles follow the theme stylesheet. Model
    // its root wrappers separately from the editable blocks inside the slot.
    const { css } = JSON.parse(execFileSync('php', [fixture], {
        input: '<main><h1>Field notes</h1><p>Spring observations</p></main>', encoding: 'utf8',
    }));
    for (const gap of [null, '24px']) {
        await published.setContent(`<!doctype html><style>
            ${css.editor}
            ${gap ? `:root{--wp--style--block-gap:${gap}}` : ''}
            :root :where(.wp-site-blocks)>*{margin-block:${gap ?? '0.5em'} 0}
            :root :where(.wp-site-blocks)>:first-child{margin-block-start:0}
            .nested{margin-block-start:12px}
        </style><body class="editor-styles-wrapper">
            <div class="wp-site-blocks is-root-container">
                <div class="wp-block-template-part">Header</div>
                <div class="wp-block-post-content"><p class="nested">Body</p></div>
                <div class="wp-block-template-part">Footer</div>
            </div>
        </body>`);
        const margins = await published.locator('.wp-site-blocks > *, .nested').evaluateAll(nodes =>
            nodes.map(node => getComputedStyle(node).marginBlockStart));
        assert.deepEqual(margins, ['0px', gap ?? '0px', '12px', gap ?? '0px'],
            'only the editor’s implicit site-root gap should be removed');
    }
    const failures = [];
    for (const test of cases) {
        try {
            const data = JSON.parse(execFileSync('php', [fixture], { input: test.html, encoding: 'utf8' }));
            const common = core('block-library/style') + 'body{margin:0}';
            await published.setContent(`<!doctype html><style>${common}${data.css.published}</style>${data.published}`);
            await page.evaluate(({ markup, css, name }) => {
                const { createElement: h, createRoot, useState } = wp.element;
                const { BlockEditorProvider, BlockCanvas } = wp.blockEditor;
                window.editorRoot ??= createRoot(document.querySelector('#root'));
                function Editor() {
                    const [blocks, setBlocks] = useState(() => wp.blocks.parse(markup));
                    return h(BlockEditorProvider, { useSubRegistry: false, value: blocks, onInput: setBlocks, onChange: setBlocks, settings: { hasFixedToolbar: true } },
                        h(BlockCanvas, { height: '780px', styles: [{ css }] }));
                }
                window.editorRoot.render(h(Editor, { key: name }));
            }, { markup: data.markup, css: common + core('block-library/editor', 'block-editor/content') + data.css.editor, name: test.name });
            await page.bringToFront();
            const boxes = (scope, selector) => scope.evaluate((element, sel) => {
                const base = element.getBoundingClientRect();
                return [...element.querySelectorAll(sel)].map(node => {
                    const { x, y, width, height } = node.getBoundingClientRect();
                    return [x - base.x, y - base.y, width, height];
                });
            }, selector);
            const edited = canvas.locator(test.scope);
            assert.equal(await edited.evaluate(el => el.ownerDocument.defaultView.innerWidth), 1000);
            const expected = await boxes(published.locator(test.scope), test.published);
            const actual = await boxes(edited, test.editor);
            assert.equal(expected.length, test.count, 'published boxes');
            assert.equal(actual.length, expected.length, 'editable boxes');
            for (const [i, box] of actual.entries()) {
                assert.ok(box[2] > 0 && box[3] > 0 && box.every((v, j) => Math.abs(v - expected[i][j]) <= 1), `box ${i}: editor ${box}, published ${expected[i]}`);
            }
            if (test.paint) {
                const paint = nodes => nodes.map(node => getComputedStyle(node).backgroundColor);
                assert.deepEqual(await published.locator(test.scope).locator(test.published).evaluateAll(paint), test.paint);
                assert.deepEqual(await edited.locator(test.editor).evaluateAll(paint), test.paint);
            }
            for (const target of await edited.locator(test.editor).all()) {
                const block = target.locator('xpath=ancestor-or-self::*[@data-block][1]');
                const id = await block.getAttribute('data-block');
                assert.equal(await block.getAttribute('data-type'), test.type);
                if (test.locked) {
                    assert.notEqual(await block.getAttribute('inert'), null, 'a locked box stays protected');
                    continue;
                }
                await target.click();
                await page.waitForFunction(id => wp.data.select('core/block-editor').getSelectedBlockClientId() === id, id);
                // Edit through the selected block and check the canvas reflects it.
                const className = await page.evaluate(id => {
                    const attributes = wp.data.select('core/block-editor').getBlockAttributes(id);
                    const className = (attributes.className ?? '') + ' owner-edited';
                    wp.data.dispatch('core/block-editor').updateBlockAttributes(id, { className });
                    return className;
                }, id);
                assert.match(className, /owner-edited/);
                await canvas.locator(`[data-block="${id}"].owner-edited`).waitFor();
                await page.keyboard.press('Escape');
            }
        } catch (error) {
            failures.push(new Error(test.name, { cause: error }));
        }
    }
    if (failures.length) throw new AggregateError(failures, 'Visual content editor parity');
    console.log('Visual content editor parity passed');
} finally {
    await browser.close();
}
