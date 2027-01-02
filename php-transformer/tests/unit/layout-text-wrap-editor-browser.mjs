import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || '../../tools/visual-parity/node_modules/playwright/index.mjs');
let wordpress = process.env.WORDPRESS_ROOT || path.join(process.env.RUNNER_TEMP || '.', 'wordpress');
if (!process.env.WORDPRESS_ROOT && !existsSync(path.join(wordpress, 'wp-includes/assets/script-loader-packages.php'))) {
    // The Cook gate installs Playwright but does not provision WordPress core.
    const work = mkdtempSync(path.join(tmpdir(), 'layout-wrap-wordpress-'));
    process.once('exit', () => rmSync(work, { recursive: true, force: true }));
    const archive = path.join(work, 'wordpress.tar.gz');
    execFileSync('curl', ['-fsSL', '--max-time', '120', '-o', archive, 'https://wordpress.org/wordpress-7.0.4.tar.gz']);
    execFileSync('tar', ['-xzf', archive, '-C', work]);
    wordpress = path.join(work, 'wordpress');
}
const root = fileURLToPath(new URL('../..', import.meta.url));
// Gutenberg's list-item RichText wrapper becomes the only occupied grid
// track unless the authored items are represented by separate blocks.
const cases = [
    {
        name: 'a list item with two authored grid children',
        markup: '<ol class="schedule"><li><b>10:00</b><span class="description">A long description that wraps in the second track of the schedule.</span></li><li><b>11:00</b><span class="description">A shorter description.</span></li></ol>',
        css: '.schedule{width:440px;padding:0;margin:0;list-style:none}.schedule li{display:grid;grid-template-columns:100px 1fr;gap:20px;padding:10px 0}',
        boxes: ['.schedule', '.schedule li', '.schedule b', '.schedule .description'],
    },
    {
        name: 'a responsive grid item whose anchor has a focusable carrier',
        markup: '<ul class="dates"><li><time>Jun 12</time><h3>Workshop</h3><p class="details">Bring a camera and a notebook.<br>Eight places left.</p><a class="reserve" href="/reserve" aria-label="Reserve a place for Jun 12">Reserve a place</a></li></ul>',
        css: '.dates{width:640px;padding:0;margin:0;list-style:none}.dates li{display:grid;grid-template-columns:100px 1fr 160px;gap:12px;align-items:center}.dates h3,.dates p{margin:0}.reserve{display:inline-block;background:#fac;padding:8px;text-align:center}@media(max-width:1100px){.details{grid-row:2;grid-column:2}.dates time{grid-row:1/3}.dates .reserve{grid-column:3;grid-row:1/3}}',
        boxes: ['.dates', '.dates li', '.dates time', '.dates .details', '.dates .reserve'],
    },
];
const php = String.raw`
require $argv[1] . '/vendor/autoload.php';
$packages = require $argv[2] . '/wp-includes/assets/script-loader-packages.php';
$scripts = array();
$add = static function (string $handle) use (&$add, &$scripts, $packages): void {
    if (isset($scripts[$handle])) return;
    $vendor = array('react' => array(), 'react-dom' => array('react'), 'react-jsx-runtime' => array('react'), 'moment' => array(), 'lodash' => array(), 'wp-polyfill' => array());
    $package = preg_replace('/^wp-/', '', $handle);
    foreach ($vendor[$handle] ?? $packages[$package . '.js']['dependencies'] as $dependency) $add($dependency);
    $scripts[$handle] = 'wp-includes/js/dist/' . (isset($vendor[$handle]) ? 'vendor/' . $handle : $package) . '.min.js';
};
$add('react-dom');
$add('wp-block-library');
$cases = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$compiled = array();
foreach ($cases as $case) {
    $html = '<!doctype html><html><head><title>Layout</title><link rel="stylesheet" href="style.css"></head><body><main>' . $case['markup'] . '</main></body></html>';
    $result = (new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $html,
        'style.css' => 'body{margin:0;font:20px/24px sans-serif}main{margin:0}' . $case['css'],
    )));
    $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
    $markup = $plan['pages'][0]['canonical_block_markup'];
    $editor = $published = '';
    $writes = array_column($plan['writes'], 'payload', 'target_path');
    foreach (Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap::documentStylesheets($plan, 'index.html') as $sheet) {
        $text = $writes[$sheet['target_path']]['data'] . "\n";
        if ('' !== $sheet['media'] && 'all' !== $sheet['media']) $text = '@media ' . $sheet['media'] . '{' . $text . '}';
        if ('frontend' !== $sheet['stylesheet_target']) $editor .= $text;
        if ('editor' !== $sheet['stylesheet_target']) $published .= $text;
    }
    $compiled[] = array('markup' => $markup, 'editor' => $editor, 'published' => $published, 'blocks' => $result->sourceReports['companion_plugin_payload']['blocks'] ?? array());
}
echo json_encode(array('scripts' => array_values($scripts), 'cases' => $compiled), JSON_THROW_ON_ERROR);
`;
const setup = JSON.parse(execFileSync('php', ['-r', php, root, wordpress], { input: JSON.stringify(cases), encoding: 'utf8' }));
const core = file => readFileSync(path.join(wordpress, 'wp-includes/css/dist', `${file}.min.css`), 'utf8');
const shared = core('block-library/style');
const editorCore = shared + core('block-library/editor') + core('block-editor/content');
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
const differences = [];
try {
    const context = await browser.newContext({ viewport: { width: 1000, height: 800 } });
    await context.route('http://editor.test/**', route =>
        route.fulfill({ contentType: 'text/html', body: '<!doctype html><div id="root"></div>' }));
    const published = await context.newPage();
    await published.goto('http://editor.test/');
    for (const [i, { name, boxes }] of cases.entries()) {
        const { markup, editor, published: css, blocks } = setup.cases[i];
        const page = await context.newPage();
        await page.goto('http://editor.test/');
        await page.addStyleTag({ content: core('block-editor/style') + 'body{margin:0}iframe{width:1000px}' });
        for (const script of setup.scripts) await page.addScriptTag({ path: path.join(wordpress, script) });
        await page.evaluate(() => wp.blockLibrary.registerCoreBlocks());
        for (const { block_json: definition, assets } of blocks) {
            await page.evaluate(def => wp.blocks.unstable__bootstrapServerSideBlockDefinitions({ [def.name]: def }), definition);
            if (assets['index.js']) await page.addScriptTag({ content: assets['index.js'] });
        }
        await published.setContent(`<!doctype html><style>${shared}${css}</style>${markup}`);
        await page.evaluate(({ markup, css }) => {
            const { createElement: h, createRoot, useState } = wp.element;
            const { BlockEditorProvider, BlockCanvas } = wp.blockEditor;
            function Editor() {
                const [blocks, setBlocks] = useState(() => wp.blocks.parse(markup));
                return h(BlockEditorProvider, { value: blocks, onInput: setBlocks, onChange: setBlocks },
                    h(BlockCanvas, { height: '800px', styles: [{ css }] }));
            }
            createRoot(document.querySelector('#root')).render(h(Editor));
        }, { markup, css: editorCore + editor });
        const canvas = page.frameLocator('iframe[name="editor-canvas"]');
        const measure = async surface => {
            await surface.locator(boxes[0]).waitFor({ timeout: 5000 });
            return surface.locator('body').evaluate(async (body, selectors) => {
                const doc = body.ownerDocument;
                await doc.fonts.ready;
                const origin = body.querySelector(selectors[0]).getBoundingClientRect();
                const rect = ({ x, y, width, height }) => [x - origin.x, y - origin.y, width, height];
                return { viewport: doc.defaultView.innerWidth, boxes: selectors.map(selector => [...body.querySelectorAll(selector)].map(node => {
                    const result = [rect(node.getBoundingClientRect())];
                    // Equal block heights alone don't prove the same words wrap.
                    if (node.matches('.description, .details, .reserve')) {
                        const walker = doc.createTreeWalker(node, NodeFilter.SHOW_TEXT);
                        for (let text = walker.nextNode(); text; text = walker.nextNode()) {
                            for (const word of text.data.matchAll(/\S+/g)) {
                                const range = doc.createRange();
                                range.setStart(text, word.index);
                                range.setEnd(text, word.index + word[0].length);
                                result.push(...[...range.getClientRects()].map(rect));
                            }
                        }
                    }
                    return result;
                })) };
            }, boxes);
        };
        const expected = await measure(published);
        const actual = await measure(canvas);
        assert.equal(actual.viewport, 1000, 'the editor iframe is itself 1000 px wide');
        assert.equal(expected.viewport, 1000);
        const matches = (a, b) => a.length === b.length && a.every((value, j) =>
            Array.isArray(value) ? matches(value, b[j]) : Math.abs(value - b[j]) <= 1);
        for (const [j, selector] of boxes.entries()) {
            assert.ok(expected.boxes[j].length, `${name}: missing published ${selector}`);
            if (!matches(actual.boxes[j], expected.boxes[j])) {
                differences.push(`${name}: ${selector} canvas ${JSON.stringify(actual.boxes[j])}, page ${JSON.stringify(expected.boxes[j])}`);
            }
        }
        await page.close();
    }
    assert.deepEqual(differences, []);
    console.log('layout text wrap editor parity passed');
} finally {
    await browser.close();
}
