import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

// A button disabled at rest must paint, at every width and under the pointer,
// what the source paints: on the published page and in the editor canvas.
const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./native-button-disabled-state.php', import.meta.url)), '--json'], {encoding: 'utf8'}));
const read = element => {
    const style = getComputedStyle(element);
    // What the visitor sees is the product of the opacities up the tree.
    let opacity = 1;
    for (let node = element; node; node = node.parentElement) opacity *= Number(getComputedStyle(node).opacity);
    return {opacity: Number(opacity.toFixed(4)), cursor: style.cursor, transform: style.transform, background: style.backgroundColor, color: style.color, letterSpacing: style.letterSpacing};
};
const all = async (page, selector, act) => {
    const states = [];
    for (const control of await page.locator(selector).all()) {
        await page.mouse.move(0, 0);
        if ('hover' === act) await control.hover({force: true});
        if ('focus' === act) await control.evaluate(element => element.focus());
        states.push(await control.evaluate(read));
    }
    return states;
};
const browser = await chromium.launch({headless: true});
try {
    for (const width of [390, 600, 1440]) {
        const open = async html => {
            const page = await browser.newPage({viewport: {width, height: 900}});
            await page.setContent(html);
            return page;
        };
        const source = await open(`<style>${fixture.css}</style>${fixture.body}`);
        const copy = await open(`<style>${fixture.styles}</style>${fixture.published}`);
        const control = '.wp-block-button__link';
        const disabled = page => page.locator('button').evaluateAll(buttons => buttons.map(button => button.disabled));
        assert.deepEqual(await disabled(source), [true, true, false, true, false]);
        assert.deepEqual(await disabled(copy), await disabled(source), `the same buttons are disabled at ${width}px`);
        const rest = await all(source, 'button', 'rest');
        assert.equal(rest[0].opacity, width <= 600 ? 0.3 : 0.45);
        for (const act of ['rest', 'hover', 'focus']) {
            assert.deepEqual(await all(copy, control, act), await all(source, 'button', act), `the copy paints the source ${act} state at ${width}px`);
        }

        // core/button's edit markup: a rich-text box in place of the button.
        const editor = await open(`<style>${fixture.styles}</style>${fixture.markup.replace(/<button type="button"([^>]*)>([^<]*)<\/button>/g, '<div role="textbox" contenteditable="true"$1>$2</div>')}`);
        await editor.evaluate(({script, buttons}) => {
            let filter = null;
            document.querySelectorAll('.wp-block-button').forEach((node, index) => { node.id = 'block-' + index; });
            window.wp = {
                hooks: {addFilter: (name, namespace, callback) => { if ('editor.BlockListBlock' === name) filter = callback; }},
                element: {createElement: (type, props) => ({type, props}), useEffect: effect => { effect(); }, useState: initial => [initial, () => {}]},
                data: {useSelect: select => select(() => ({isBlockSelected: () => false, hasSelectedInnerBlock: () => false, getClientIdsWithDescendants: () => [], getBlockAttributes: () => null}))},
                compose: {createHigherOrderComponent: hoc => hoc},
            };
            new Function(script)();
            const render = filter ? filter('BlockListBlock') : () => {};
            buttons.forEach((attributes, index) => render({name: 'core/button', clientId: String(index), attributes}));
        }, {script: fixture.editorScript, buttons: fixture.buttons});
        for (const act of ['rest', 'hover']) {
            assert.deepEqual(await all(editor, control, act), await all(source, 'button', act), `the editor paints the source ${act} state at ${width}px`);
        }
        assert.ok(await editor.locator(control).evaluateAll(controls => controls.every(element => element.isContentEditable && 'none' !== getComputedStyle(element).pointerEvents)), 'every label stays editable');
        await Promise.all([source, copy, editor].map(page => page.close()));
    }
    console.log('Native button disabled state matches the source on the page and in the editor.');
} finally {
    await browser.close();
}
