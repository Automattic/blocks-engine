import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

// The editor canvas must paint the front end's resting state: hidden runtime
// blocks, closed dialogs and a panel adopted as its trigger's closed in-place
// dropdown stay hidden until selected, a panel adopted at its authored rest
// stays hidden while its toggle renders in the canvas, and a linked image
// keeps the anchor class and height its author rules size it by.
const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixture = JSON.parse(execFileSync('php', [fileURLToPath(new URL('./editor-resting-state-fixture.php', import.meta.url))], {encoding: 'utf8'}));
assert.match(fixture.script, /editor\.BlockListBlock/, 'the theme bootstrap enqueues the editor resting-state module');
const browser = await chromium.launch({headless: true});
try {
    const page = await browser.newPage();
    // core/image edit markup: no anchor class, an inline height:auto.
    await page.setContent('<style>.brand{display:flex}.brand img{height:58px;width:auto;border-radius:50%}</style>'
        + '<figure id="block-image" class="wp-block-image"><a href="/" aria-disabled="true" style="pointer-events:none;cursor:default;display:inline">'
        + '<img src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22150%22 height=%22150%22/%3E" width="150" height="150" style="height:auto"></a></figure>'
        // core/button edit markup: the editor wrapper carries the block's
        // client id, not its saved anchor, and lays out as `display: contents`
        // around the rich-text control.
        + '<div id="block-toggle" class="wp-block-button" style="display:contents"><div role="textbox" contenteditable="true" class="wp-block-button__link">Open Services</div></div>');
    const result = await page.evaluate(({script, blocks}) => {
        let filter = null; let selected = '';
        // The toggle block that opens the mega menu, found by its saved anchor.
        const toggle = blocks.find(block => 'core/button' === block.name && 'services-toggle' === block.attributes.anchor);
        const tree = {toggle: toggle?.attributes || {}};
        const store = {isBlockSelected: id => id === selected, hasSelectedInnerBlock: () => false, getClientIdsWithDescendants: () => Object.keys(tree), getBlockAttributes: id => tree[id] || null};
        // useState persists per client id across renders; an effect runs as it is declared.
        const states = new Map(); let current = ''; let slot = 0;
        const useState = initial => {
            const key = current + ':' + slot++;
            if (!states.has(key)) states.set(key, initial);
            return [states.get(key), value => states.set(key, value)];
        };
        window.wp = {
            hooks: {addFilter: (name, namespace, callback) => { if ('editor.BlockListBlock' === name) filter = callback; }},
            element: {createElement: (type, props) => ({type, props}), useEffect: effect => effect(), useState},
            data: {useSelect: read => read(() => store)},
            compose: {createHigherOrderComponent: hoc => hoc},
        };
        new Function(script)();
        const inner = filter('BlockListBlock');
        const render = props => { current = props.clientId; slot = 0; return inner(props); };
        const hidden = (block, clientId) => { selected = ''; const rest = render({...block, clientId}).props.wrapperProps?.hidden === true; selected = clientId; const editing = render({...block, clientId}).props.wrapperProps?.hidden === true; return {rest, editing}; };
        const find = predicate => blocks.find(predicate);
        const runtime = find(block => 'string' === typeof block.attributes.metadata?.blocksEngineRuntimeAttributes?.hidden);
        const dialog = find(block => 'dialog' === block.attributes.metadata?.blocksEngineDialog?.tagName);
        const dropdown = find(block => true === block.attributes.metadata?.blocksEngineDialog?.adopt);
        const authored = find(block => 'authored' === block.attributes.metadata?.blocksEngineDialog?.attributes?.['data-blocks-engine-resting']);
        // The first render measures the toggle; the next paints its result.
        const settled = (block, clientId) => { selected = ''; render({...block, clientId}); return hidden(block, clientId); };
        const authoredRendered = authored ? settled(authored, 'mega') : null;
        document.getElementById('block-toggle').style.display = 'none';
        const authoredConcealed = authored ? settled(authored, 'mega-concealed') : null;
        const image = find(block => 'core/image' === block.name);
        render({...image, clientId: 'image'});
        const img = document.querySelector('img'); const style = getComputedStyle(img);
        return {
            runtime: hidden(runtime, 'runtime'),
            dialog: hidden(dialog, 'dialog'),
            dropdown: dropdown ? hidden(dropdown, 'dropdown') : null,
            toggle: toggle ? toggle.attributes.anchor : null,
            authoredRendered,
            authoredConcealed,
            image: {hidden: render({...image, clientId: 'image'}).props.wrapperProps?.hidden === true, linkClass: document.querySelector('a').className, height: style.height, radius: style.borderTopLeftRadius},
        };
    }, fixture);
    // The menu item that links to the page being edited is the current one.
    const currentItems = await page.evaluate(({script}) => {
        let filter = null; let post = {type: 'page', link: 'https://example.com/about/'};
        const editor = {getCurrentPostType: () => post.type, getCurrentPostAttribute: name => 'link' === name ? post.link : undefined};
        window.wp = {
            hooks: {addFilter: (name, namespace, callback) => { if ('editor.BlockListBlock' === name) filter = callback; }},
            element: {createElement: (type, props) => ({type, props}), useEffect: effect => effect(), useState: value => [value, () => {}]},
            data: {useSelect: read => read(name => 'core/editor' === name ? editor : {})},
            compose: {createHigherOrderComponent: hoc => hoc},
        };
        new Function(script)();
        const marked = (url, name = 'core/navigation-link') => {
            document.body.innerHTML = '<div id="block-item"><a class="wp-block-navigation-item__content">Label</a><div><a class="wp-block-navigation-item__content">Nested</a></div></div>';
            filter('BlockListBlock')({name, clientId: 'item', attributes: {url}});
            return [...document.querySelectorAll('a')].map(link => link.getAttribute('aria-current'));
        };
        const page = {own: marked('/about/'), submenu: marked('https://example.com/about', 'core/navigation-submenu'), other: marked('/contact/'), anchor: marked('/about/#team'), elsewhere: marked('https://example.org/about/')};
        post = {type: 'wp_template', link: 'https://example.com/about/'};
        return {...page, template: marked('/about/')};
    }, fixture);
    assert.deepEqual(currentItems, {own: ['page', null], submenu: ['page', null], other: [null, null], anchor: [null, null], elsewhere: [null, null], template: [null, null]}, 'only the menu item that links to the edited page is current');
    assert.deepEqual(result.runtime, {rest: true, editing: false}, 'a runtime-hidden block is hidden at rest and shown while selected');
    assert.deepEqual(result.dialog, {rest: true, editing: false}, 'a closed dialog is hidden at rest and shown while selected');
    assert.deepEqual(result.dropdown, {rest: true, editing: false}, 'a panel adopted as a closed in-place dropdown is hidden at rest and shown while selected');
    assert.equal(result.toggle, 'services-toggle', 'the mega menu toggle is saved as a button anchored by the id the panel names');
    assert.deepEqual(result.authoredRendered, {rest: true, editing: false}, 'a panel adopted at its authored rest is hidden at rest while its toggle renders, and shown while selected');
    assert.deepEqual(result.authoredConcealed, {rest: false, editing: false}, 'a panel adopted at its authored rest keeps its authored rest while its toggle is concealed');
    assert.equal(result.image.hidden, false);
    assert.match(result.image.linkClass, /(?:^| )brand(?: |$)/, 'the editor link carries the saved anchor class');
    assert.equal(result.image.height, '58px', 'the author height sizes the image over the editor default');
    assert.equal(result.image.radius, '50%');
    console.log('Editor canvas paints the front end resting state.');
} finally {
    await browser.close();
}
