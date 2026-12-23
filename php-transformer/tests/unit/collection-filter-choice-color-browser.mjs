import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { chromium } from '../../tools/visual-parity/node_modules/playwright/index.mjs';

const cases = JSON.parse(execFileSync('php', [fileURLToPath(new URL('collection-filter-choice-color.php', import.meta.url)), '--browser'], { maxBuffer: 1 << 26 }));
const modules = new URL('../../tools/visual-parity/node_modules/', import.meta.url);
const imports = {
    '@wordpress/interactivity': '/@wordpress/interactivity/build-module/index.mjs',
    preact: '/preact/dist/preact.module.js',
    'preact/hooks': '/preact/hooks/dist/hooks.module.js',
    '@preact/signals': '/@preact/signals/dist/signals.module.js',
    '@preact/signals-core': '/@preact/signals-core/dist/signals-core.module.js',
};
const HOVER = 'rgb(116, 43, 71)', FOCUS = 'rgb(10, 92, 54)';
const browser = await chromium.launch();
const failures = [];
const check = (actual, expected, message) => { try { assert.deepEqual(actual, expected, message); } catch (error) { failures.push(`${message}: expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`); } };
const open = async (body, width = 1200) => {
    const page = await browser.newPage({ viewport: { width, height: 700 } });
    page.setDefaultTimeout(10000);
    page.on('pageerror', (error) => failures.push(String(error)));
    await page.route('**/*', (route) => {
        const path = new URL(route.request().url()).pathname;
        if (path === '/') return route.fulfill({ contentType: 'text/html', body });
        if (!/\.m?js$/.test(path)) return route.abort();
        return route.fulfill({ contentType: 'text/javascript', path: fileURLToPath(new URL(path.slice(1), modules)) });
    });
    await page.goto('https://example.test/');
    return page;
};
const front = (fixture, markup = fixture.markup, extra = '') => `<style>${fixture.css}${extra}</style><script type="importmap">${JSON.stringify({ imports })}</script>${markup}<script type="module">${fixture.view}</script>`;
const color = (page, name) => page.getByRole('button', { name, exact: true }).evaluate((node) => getComputedStyle(node).color);
// The resting, hover and keyboard-focus paint of both buttons, with One selected and then All.
const paint = async (page, live) => {
    const seen = {};
    for (const selected of ['All', 'One']) {
        if (live) {
            await page.getByRole('button', { name: selected, exact: true }).click();
            await page.locator(`button[aria-pressed="true"]:text-is("${selected}")`).waitFor();
        } else {
            await page.evaluate((selected) => document.querySelectorAll('.filters button').forEach((node) => node.setAttribute('aria-pressed', String(node.textContent === selected))), selected);
        }
        for (const name of ['All', 'One']) {
            const key = `${name} while ${selected} is selected`;
            await page.mouse.move(600, 600);
            await page.evaluate(() => document.activeElement?.blur());
            seen[`${key}, resting`] = await color(page, name);
            await page.getByRole('button', { name, exact: true }).hover();
            seen[`${key}, hovered`] = await color(page, name);
            await page.mouse.move(600, 600);
            await page.keyboard.press('Shift');
            await page.getByRole('button', { name, exact: true }).focus();
            seen[`${key}, focused`] = await color(page, name);
        }
    }
    return seen;
};
try {
    // Unedited, every state paints as the source does, at both sides of its breakpoint.
    for (const [name, fixture] of Object.entries(cases)) {
        for (const width of [1200, 500]) {
            const source = await open(fixture.source, width);
            const page = await open(front(fixture), width);
            check(await paint(page, true), await paint(source, false), `${name} at ${width} paints as its source`);
            await source.close();
            await page.close();
        }
    }
    const fixture = cases.author;
    // Its own colour keeps a button out of its container's text colour, as with any coloured block.
    const grouped = await open(front(fixture));
    check(await grouped.locator('.filters button').evaluateAll((nodes) => nodes.map((node) => /(^|;)\s*color\s*:/i.test(node.getAttribute('style') || ''))), [true, true], 'each button carries its own text colour');
    await grouped.close();

    // The editor: both state colours are shown, edited apart, and saved as the block's own markup.
    const editor = await open('<div id="root"></div>');
    for (const file of ['react/umd/react.production.min.js', 'react-dom/umd/react-dom.production.min.js']) await editor.addScriptTag({ path: fileURLToPath(new URL(file, modules)) });
    await editor.evaluate((script) => {
        const el = React.createElement;
        window.wp = {
            blocks: { registerBlockType: (name, settings) => { window.choice = settings; } },
            blockEditor: {
                useBlockProps: (props) => props || {},
                InspectorControls: ({ children }) => children,
                PanelColorSettings: ({ colorSettings }) => { window.colorSettings = colorSettings; return null; },
                RichText: Object.assign(({ tagName, value, onChange, allowedFormats, ...props }) => el(tagName, props, value), { Content: ({ tagName, value, ...props }) => el(tagName, { ...props, dangerouslySetInnerHTML: { __html: value } }) }),
            },
            components: {},
            element: { createElement: el, Fragment: React.Fragment },
        };
        window.eval(script);
        window.render = (attributes) => {
            window.colorSettings = undefined;
            window.attributes = attributes;
            const host = document.createElement('div');
            ReactDOM.render(el(window.choice.edit, { attributes, setAttributes: (next) => Object.assign(window.attributes, next) }), host);
            const saved = document.createElement('div');
            ReactDOM.render(el(window.choice.save, { attributes }), saved);
            return { controls: (window.colorSettings || []).map(({ label, value }) => ({ label, value })), saved: saved.innerHTML, shown: host.querySelector('button').style.color, pressed: host.querySelector('button').getAttribute('aria-pressed') };
        };
        window.pick = (attributes, picks) => {
            window.render(attributes);
            picks.forEach(([index, value]) => { window.colorSettings?.[index]?.onChange(value); window.render(window.attributes); });
            return { attributes: window.attributes, ...window.render(window.attributes) };
        };
    }, fixture.editor);
    const same = (left, right) => editor.evaluate(([left, right]) => {
        const read = (html) => { const host = document.createElement('div'); host.innerHTML = html; const node = host.firstElementChild; return JSON.stringify([node.textContent, [...node.attributes].map(({ name, value }) => [name, name === 'data-wp-context' ? JSON.parse(value) : name === 'style' ? node.style.cssText : value]).sort()]); };
        return read(left) === read(right);
    }, [left, right]);
    let markup = fixture.markup;
    for (const [index, block] of fixture.choices.entries()) {
        const attributes = { tagName: 'button', role: '', ariaLabel: '', ...block.attrs };
        const initial = await editor.evaluate((attributes) => window.render(attributes), attributes);
        check(initial.controls, [{ label: 'Text', value: '#614b54' }, { label: 'Selected text', value: '#fcf7ef' }], `choice ${index} shows its colours`);
        check(await same(initial.saved, block.innerHTML), true, `choice ${index} saves the imported markup`);
        check(initial.pressed, String(index === 0), `choice ${index} shows its state in the editor`);
        const edited = await editor.evaluate(([attributes, picks]) => window.pick(attributes, picks), [attributes, [[0, '#010203'], [1, '#aabbcc']]]);
        check(edited.controls.map(({ value }) => value), ['#010203', '#aabbcc'], `choice ${index} keeps the picked colours apart`);
        const cleared = await editor.evaluate(([attributes, picks]) => window.pick(attributes, picks), [attributes, [[0, undefined], [1, undefined]]]);
        check(cleared.saved.includes('color:'), false, `choice ${index} returns to the author's rules when cleared`);
        markup = markup.replace(block.innerHTML, () => edited.saved);
    }
    await editor.close();

    // After the edit the owner's colours rest and the author's hover and focus colours still answer.
    for (const width of [1200, 500]) {
        const edited = await open(front(fixture, markup), width);
        const seen = await paint(edited, true);
        check(seen, Object.fromEntries(Object.keys(seen).map((key) => {
            const selected = key.startsWith(key.match(/while (\w+)/)[1]);
            const rest = selected ? 'rgb(170, 187, 204)' : 'rgb(1, 2, 3)';
            return [key, key.endsWith('hovered') ? HOVER : key.endsWith('focused') ? FOCUS : rest];
        })), `edited colours rest under the authored state colours at ${width}`);
        await edited.close();
    }
    const recoloured = await open(front(cases.restated, cases.restated.markup.replaceAll('var(--blocks-engine-resting-color, #fcf7ef)', '#aabbcc')));
    const restated = await paint(recoloured, true);
    check([restated['All while All is selected, resting'], restated['All while All is selected, hovered'], restated['One while All is selected, hovered']], ['rgb(170, 187, 204)', 'rgb(170, 187, 204)', HOVER], 'an edited selected colour holds where the author restates it');
    await recoloured.close();
} finally {
    await browser.close();
}
if (failures.length) {
    console.error(failures.join('\n'));
    process.exit(1);
}
console.log('collection filter choice colour proof passed');
