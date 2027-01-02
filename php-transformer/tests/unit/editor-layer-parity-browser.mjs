import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
const wordpress = process.env.WORDPRESS_ROOT || path.join(process.env.RUNNER_TEMP || '.', 'wordpress');
const root = fileURLToPath(new URL('../..', import.meta.url));
const setup = JSON.parse(execFileSync('php', ['-r', `
require $argv[1] . '/vendor/autoload.php';
$packages = require $argv[2] . '/wp-includes/assets/script-loader-packages.php';
$scripts = array();
$add = static function (string $handle) use (&$add, &$scripts, $packages): void {
    if ( isset($scripts[$handle]) ) return;
    $vendor = array('react' => array(), 'react-dom' => array('react'), 'react-jsx-runtime' => array('react'), 'moment' => array(), 'lodash' => array(), 'wp-polyfill' => array());
    $package = preg_replace('/^wp-/', '', $handle);
    foreach ( $vendor[$handle] ?? $packages[$package . '.js']['dependencies'] as $dependency ) $add($dependency);
    $scripts[$handle] = 'wp-includes/js/dist/' . ( isset($vendor[$handle]) ? 'vendor/' . $handle : $package ) . '.min.js';
};
$add('react-dom');
$add('wp-block-library');
$input = (new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\Generators\\AuthoredInputBlockGenerator())->definition('fixture');
echo json_encode(array('scripts' => array_values($scripts), 'input' => $input));
`, root, wordpress], { encoding: 'utf8' }));

// Use the real block library for both save markup and canvas markup. Pin the
// transport classes that the transformer puts on the corresponding blocks.
const fill = 'blocks-engine-synthetic-image-figure-fill';
const backdrop = 'blocks-engine-editor-image-backdrop';
const cover = 'blocks-engine-image-covering-layer';
const image = (className, alt = 'Backdrop') => ['image', { className, alt, url: 'http://editor.test/photo.svg' }];
const group = (className, ...children) => ['group', { className }, children];
const text = ['paragraph', { className: 'words', content: 'Editable words' }];
const foreground = group('foreground', text);
const cases = [
    ['positioned fill host', [group('layer', image('photo ' + fill + ' blocks-engine-layer-fill-image')), foreground]],
    ['important fill position', [image('photo ' + fill + ' blocks-engine-important-position-fill-image'), foreground], '.stage>figure{position:absolute!important}.stage .photo img{pointer-events:none}'],
    ['behind later content', [image('photo blocks-engine-behind-content-image'), foreground], '.stage .photo{z-index:-1}'],
    ['covering layer', [image('photo blocks-engine-covered-fill-image'), group('foreground ' + cover, text,
        ['buttons', { className: 'controls' }, [['button', { text: 'Action', url: '#action' }]]],
        ['paragraph', { className: 'link', content: '<a href="#detail">Details</a>' }],
        [setup.input.block_json.name, { type: 'email', className: 'field' }], image('badge', 'Badge'))]],
    ['image-only backdrop', [group('layer ' + backdrop, group('media', image('photo'))), foreground]],
    ['size container', [group('layer ' + backdrop, group('media', image('photo'))), foreground], '.media{container-type:size;overflow:clip}'],
    ['scroll effect and negative margin', [group('layer ' + backdrop, group('media', image('photo'))), foreground], '.media{height:340px;margin-top:-40px}.stage .photo{position:sticky;top:0;transform:translateY(24px)}'],
    // Two overlapping pictures within the same device layout, not separate
    // captured device islands (which intentionally keep their editor rules).
    ['overlapping images within a device', [group('layer ' + backdrop, image('photo lower-photo', 'Covered photo'), image('photo')), foreground], '@media(min-width:500px){.stage .lower-photo{z-index:-1}}', 'Covered photo'],
];
const fixtureCss = `
body{margin:0;font:16px/24px sans-serif}
.stage{position:relative;isolation:isolate;margin:0;width:420px;height:240px}
.stage figure,.stage p{margin:0}
.stage :is(.layer,.foreground,.photo){position:absolute;inset:0}
.stage .layer{overflow:clip}
.stage .foreground{z-index:1}
.stage .media{position:relative;height:100%}
.stage .photo img{display:block;width:100%;height:100%;object-fit:cover}
.stage .photo{width:100%;height:100%;z-index:0}
.stage .words{position:absolute;top:50px;left:80px;width:max-content}
.stage :is(.controls,.link,.field,.badge){position:absolute;top:100px;width:max-content}
.stage .controls{left:80px}.stage .link{left:160px}.stage .field{top:144px;left:80px}
.stage .badge{left:350px}.stage .badge img{width:36px;height:24px}
`;
const core = ['block-library/style.min.css', 'block-editor/content.min.css']
    .map(file => readFileSync(path.join(wordpress, 'wp-includes/css/dist', file), 'utf8')).join('\n');
const frontend = readFileSync(path.join(wordpress, 'wp-includes/css/dist/block-library/style.min.css'), 'utf8');
const engine = markup => JSON.parse(execFileSync('php', ['-r', `
require $argv[1] . '/vendor/autoload.php';
$markup = stream_get_contents(STDIN);
$support = new Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\Style\\EngineSupportCss();
$css = array_merge($support->beforeAuthorCss($markup), array_map(static fn ($rule) => $rule->css, $support->deviceVisibilityCss($markup)));
echo json_encode(implode("\\n", $css) . Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\ThemeBootstrap::EDITOR_CORE_IMAGE_INTERACTION_CSS . Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\ThemeBootstrap::EDITOR_LINK_INTERACTION_CSS);
`, root], { input: markup, encoding: 'utf8' }));
const svg = '<svg xmlns="http://www.w3.org/2000/svg" width="420" height="240"><rect width="420" height="240" fill="slateblue"/></svg>';

export async function runLayers(names = cases.map(([name]) => name)) {
    const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
    try {
        const context = await browser.newContext({ viewport: { width: 1000, height: 800 } });
        await context.route('http://editor.test/**', route => route.request().url().endsWith('.svg')
            ? route.fulfill({ contentType: 'image/svg+xml', body: svg })
            : route.fulfill({ contentType: 'text/html', body: '<!doctype html><div id="root"></div>' }));
        const page = await context.newPage();
        const published = await context.newPage();
        page.setDefaultTimeout(5000);
        await page.goto('http://editor.test/');
        for (const file of ['components/style.min.css', 'block-editor/style.min.css']) {
            await page.addStyleTag({ content: readFileSync(path.join(wordpress, 'wp-includes/css/dist', file), 'utf8') });
        }
        for (const script of setup.scripts) await page.addScriptTag({ path: path.join(wordpress, script) });
        await page.evaluate(input => {
            wp.blockLibrary.registerCoreBlocks();
            wp.blocks.unstable__bootstrapServerSideBlockDefinitions({ [input.name]: input });
        }, setup.input.block_json);
        await page.addScriptTag({ content: setup.input.assets['index.js'] });
        const canvas = page.frameLocator('iframe[name="editor-canvas"]');
        const selected = async (block, label) => {
            const id = await block.getAttribute('data-block');
            await page.waitForFunction(id => wp.data.select('core/block-editor').getSelectedBlockClientId() === id, id, { timeout: 3000 }).catch(error => { throw new Error(label, { cause: error }); });
        };
        const replaceImage = async imageBlock => {
            const replace = page.locator('#toolbar').getByRole('button', { name: 'Replace' });
            await replace.click();
            const field = page.locator('.block-editor-media-flow__url-input input');
            const edit = page.locator('.block-editor-media-flow__url-input').getByRole('button', { name: /edit/i });
            await edit.click();
            await field.fill('http://editor.test/replaced.svg');
            await field.press('Enter');
            await imageBlock.locator('img[src$="replaced.svg"]').waitFor();
            await page.keyboard.press('Escape');
            await page.locator('.block-editor-media-flow__url-input').waitFor({ state: 'hidden' });
        };
        for (const [name, children, extra = '', covered] of cases.filter(([name]) => names.includes(name))) {
            const markup = await page.evaluate(tree => {
                const make = ([type, attributes, inner = []]) => wp.blocks.createBlock(type.includes('/') ? type : `core/${type}`, attributes, inner.map(make));
                return wp.blocks.serialize([make(tree)]);
            }, group('stage', ...children));
            const support = engine(markup);
            await published.setContent(`<style>${frontend}${support}${fixtureCss}${extra}</style>${markup}`);
            await page.bringToFront();
            await page.evaluate(({ markup, css }) => {
                const { createElement: h, createRoot, useState } = wp.element;
                const { BlockEditorProvider, BlockCanvas, BlockToolbar, __experimentalListView: ListView } = wp.blockEditor;
                wp.data.dispatch('core/block-editor').clearSelectedBlock();
                window.editorRoot ??= createRoot(document.querySelector('#root'));
                function Editor() {
                    const [blocks, setBlocks] = useState(() => wp.blocks.parse(markup));
                    return h(BlockEditorProvider, { useSubRegistry: false, value: blocks, onInput: setBlocks, onChange: setBlocks, settings: { hasFixedToolbar: true } },
                        h('aside', { style: { position: 'absolute', top: 0, right: 0, width: 360 } },
                            h('div', { id: 'toolbar' }, h(BlockToolbar)),
                            h('div', { id: 'list' }, h(ListView, { isExpanded: true }))),
                        h('div', { style: { width: 600 } }, h(BlockCanvas, { height: '480px', styles: [{ css }] })),
                        h(wp.components.Popover.Slot));
                }
                window.editorRoot.render(h(Editor));
            }, { markup, css: `${core}${support}${fixtureCss}${extra}` });
            const geometry = locator => locator.evaluate(node => {
                const stage = node.closest('.stage').getBoundingClientRect();
                const { x, y, width, height } = node.getBoundingClientRect();
                return [x - stage.x, y - stage.y, width, height];
            });
            for (const selector of ['figure:has(img[alt="Backdrop"])', 'img[alt="Backdrop"]', '.words', ...(covered ? [`img[alt="${covered}"]`] : [])]) {
                const expected = await geometry(published.locator(selector));
                const actual = await geometry(canvas.locator(selector));
                assert.ok(expected[2] && expected[3] && actual.every((value, i) => Math.abs(value - expected[i]) <= 1), `${name} ${selector}: canvas ${actual}, page ${expected}`);
            }
            const photo = canvas.locator('[data-type="core/image"]').filter({ has: canvas.getByAltText('Backdrop') });
            if (covered) {
                const upper = await geometry(canvas.getByAltText('Backdrop'));
                const lower = await geometry(canvas.getByAltText(covered));
                assert.deepEqual(upper, lower, `${name}: the upper image covers the entire lower image`);
                assert.ok(await canvas.getByAltText(covered).evaluate(node => {
                    const { x, y } = node.getBoundingClientRect();
                    return node.ownerDocument.elementFromPoint(x + 15, y + 80)?.getAttribute('alt') === 'Backdrop';
                }), `${name}: the upper image still intercepts a click over the lower one`);
            }
            await canvas.getByAltText('Backdrop').click({ position: { x: 15, y: 80 } });
            await selected(photo, `${name}: exposed photo selects its image block`);
            await replaceImage(photo);
            if (covered) {
                const editTarget = canvas.locator('[data-type="core/image"]').filter({ has: canvas.getByAltText(covered) });
                const editId = await editTarget.getAttribute('data-block');
                const row = page.locator(`#list [data-block="${editId}"]`);
                await row.locator('.block-editor-list-view-block-select-button').click();
                await selected(editTarget, `${name}: covered image is selectable from List View`);
                await replaceImage(editTarget);
            }
            if (name === 'covering layer') {
                const input = canvas.locator('input.field');
                await input.click();
                await selected(input, 'the overlaid input keeps its click');
                assert.ok(await input.evaluate(el => el.ownerDocument.activeElement === el), 'input keeps focus');
                await page.keyboard.type('ada@example.test');
                assert.equal(await input.inputValue(), 'ada@example.test');
                await page.keyboard.press('Escape');
                await canvas.getByAltText('Badge').click();
                await selected(canvas.locator('.badge'), 'the upper image keeps its click');
                await page.keyboard.press('Escape');
                const button = canvas.locator('.controls [contenteditable]');
                await button.click();
                await selected(button.locator('xpath=ancestor-or-self::*[@data-type="core/button"][1]'), 'the overlaid button keeps its click');
                await page.keyboard.type('!');
                assert.match(await button.textContent(), /!/);
                await page.keyboard.press('Escape');
                const link = canvas.locator('.link');
                // The editor intentionally makes anchor text hit its editable
                // paragraph instead of navigating. Click at the anchor itself.
                const linkText = await link.getByText('Details').boundingBox();
                assert.ok(linkText);
                await page.mouse.click(linkText.x + linkText.width / 2, linkText.y + linkText.height / 2);
                await selected(link, 'clicking over the link selects its editable paragraph');
                await page.keyboard.type('!');
                assert.match(await link.textContent(), /!/);
                await page.keyboard.press('Escape');
            }
            const paragraph = canvas.locator('.words');
            await paragraph.click();
            await selected(paragraph, `${name}: foreground click selects text`);
            assert.ok(await paragraph.evaluate(node => node === node.ownerDocument.activeElement && node.contains(node.ownerDocument.getSelection().anchorNode)), `${name}: text gets the caret`);
            await page.keyboard.type('!');
            assert.match(await paragraph.textContent(), /!/, `${name}: typing edits the foreground`);
        }
    } finally {
        await browser.close();
    }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    await runLayers();
    console.log('editor layer parity passed');
}
