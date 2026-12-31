// A page's editor shows the shared header, but Core makes the blocks inside it
// `inert`, so a click on them must select the header part itself. The part's
// own box must not take clicks: in a pinned full-page layer it stretches over
// the page's content (#5920).
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');

const root = new URL('../..', import.meta.url).pathname;
// Prints the editor script and the editor styles the theme bootstrap adds.
const code = String.raw`
require $argv[1] . '/vendor/autoload.php';
$page = static fn (string $title): string => '<header><a href="index.html">Home</a> <a href="about.html">About</a></header><main><h1>' . $title . '</h1></main>';
$plan = (new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $page('Home'), 'about.html' => $page('About'))))->toArray()['source_reports']['wordpress_site_plan'];
$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
$literals = static function (string $before) use ($bootstrap): array {
    preg_match_all('/' . preg_quote($before, '/') . "('(?:[^'\\\\]++|\\\\.)*+')/s", $bootstrap, $found);
    return array_map(static fn (string $literal): string => eval('return ' . $literal . ';'), $found[1]);
};
echo json_encode(array('scripts' => $literals("wp_add_inline_script( 'wp-block-editor', "), 'css' => implode("\n", $literals("\$settings['styles'][] = array( 'css' => "))));
`;
const theme = JSON.parse(execFileSync('php', ['-r', code, root], { encoding: 'utf8' }));
assert.match(theme.css, /blocks-engine-shell-transport/, 'the theme styles the shared header in the editor');

// Core's canvas rules (content.css, WordPress 7.2).
const coreCss = '.block-editor-block-list__layout .block-editor-block-list__block{position:relative;pointer-events:auto}'
    + '.block-editor-block-list__layout .block-editor-block-list__block.is-editing-disabled{pointer-events:none}';
const authorCss = 'body{margin:0}h1{margin:0;padding-top:200px;height:60px}.bar{height:40px}'
    + '.pinned{position:absolute!important;inset:0;height:100vh;display:grid;z-index:50}'
    // As the compiled editor stylesheet writes an authored `pointer-events:none`.
    + ':root .editor-styles-wrapper .pinned:not([contenteditable]){pointer-events:none}';
const block = (id, name, inner, { tag = 'div', classes = '', disabled = false, inert = false } = {}) =>
    `<${tag} id="block-${id}" data-block="${id}" data-type="${name}" tabindex="${disabled ? -1 : 0}"${inert ? ' inert="true"' : ''}`
    + ` class="block-editor-block-list__block block-editor-block-list__layout ${disabled ? 'is-editing-disabled ' : ''}${classes}">${inner}</${tag}>`;
const header = (locked, classes = 'bar', linkLocked = locked) => block('header', 'core/group', block('link', 'core/paragraph', '<a>About</a>', { tag: 'p', disabled: linkLocked, inert: linkLocked }), { tag: 'header', classes, disabled: locked, inert: locked });
const part = inner => block('part', 'core/template-part', inner, { classes: 'wp-block-template-part blocks-engine-shell-transport' });
const content = block('content', 'core/group', block('title', 'core/heading', 'Title', { tag: 'h1' }));

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
    const page = await browser.newPage({ viewport: { width: 800, height: 600 } });
    // Clicks each element and reports the block that takes the focus, which
    // is how Core selects a block. `inner` arrives after the part, as a
    // part's blocks do.
    const selected = async (canvas, inner) => {
        await page.setContent(`<style>${coreCss}</style><style>${authorCss}</style><style>${theme.css}</style><div class="editor-styles-wrapper block-editor-block-list__layout">${canvas}</div>`);
        await page.evaluate(({ scripts }) => {
            const filters = [];
            window.wp = {
                hooks: { addFilter: (name, namespace, callback) => { if ('editor.BlockListBlock' === name) filters.push(callback); } },
                element: { createElement: () => null, useEffect: effect => { effect(); }, useState: value => [value, () => {}] },
                data: { useSelect: () => false, subscribe: () => {}, select: () => null },
                compose: { createHigherOrderComponent: hoc => hoc },
            };
            scripts.forEach(script => new Function(script)());
            document.querySelectorAll('[data-block]').forEach(node => filters.forEach(filter => filter('BlockListBlock')({ clientId: node.dataset.block, name: node.dataset.type, attributes: {} })));
        }, theme);
        await page.evaluate(html => { document.getElementById('block-part').innerHTML = html; }, inner);
        const result = {};
        for (const [name, selector] of [['link', '#block-link a'], ['title', '#block-title']]) {
            await page.evaluate(() => document.activeElement.blur());
            const box = await page.evaluate(target => {
                const range = document.createRange();
                range.selectNodeContents(document.querySelector(target));
                const rect = range.getBoundingClientRect();
                return { x: rect.x + 5, y: rect.y + rect.height / 2 };
            }, selector);
            await page.mouse.click(box.x, box.y);
            result[name] = await page.evaluate(() => document.activeElement.dataset.block || null);
        }
        return result;
    };
    const pinned = block('layer', 'core/group', part(''), { classes: 'pinned', disabled: true });

    assert.deepEqual(await selected(part('') + content, header(true)), { link: 'part', title: 'title' }, 'page editor: a click on the header selects the header part');
    assert.deepEqual(await selected(pinned + content, header(true)), { link: 'part', title: 'title' }, 'page editor: a pinned header is selected by its content, and the page beneath its layer stays clickable');
    assert.equal((await selected(part('') + content, header(true, 'pinned'))).title, 'title', 'page editor: a part whose own block is the click-through layer leaves the page beneath clickable');
    assert.deepEqual(await selected(part('') + content, header(false)), { link: 'link', title: 'title' }, 'editable header: a click selects the block inside the header');
    assert.deepEqual(await selected(pinned + content, header(false)), { link: 'link', title: 'title' }, 'editable header: a pinned header behaves the same');

    // A template's editor: only the outermost block is inert, until the part is selected.
    assert.equal((await selected(part('') + content, header(true, 'bar', false))).link, 'part', 'template editor: the first click selects the header part');
    await page.evaluate(() => document.getElementById('block-part').classList.add('is-selected'));
    await page.click('#block-link', { position: { x: 5, y: 5 } });
    assert.equal(await page.evaluate(() => document.activeElement.dataset.block), 'link', 'template editor: the next click selects the block inside the header');

    // Core marks the outermost block inert again once the part is deselected.
    assert.equal(await page.evaluate(async () => {
        const node = document.getElementById('block-header');
        node.setAttribute('inert', 'true');
        await new Promise(done => setTimeout(done));
        return node.inert;
    }), false, 'the header stays clickable after it is deselected');
    console.log('shell transport editor click passed');
} finally {
    await browser.close();
}
