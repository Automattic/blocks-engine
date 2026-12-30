import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

// A generated block whose edit function returns an element without block props
// is not a block to the canvas: a click on it selects the group around it, so
// the owner never reaches its settings. Each block here is rendered by the
// WordPress block editor itself and clicked with the mouse.

const wordpress = process.env.WORDPRESS_ROOT;
assert.ok(wordpress, 'Set WORDPRESS_ROOT to a read-only WordPress distribution');
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
const options = [{ value: 'a', label: 'First' }, { value: 'b', label: 'Second' }];
// `target` is what the owner clicks; `inner` blocks fill a container.
const cases = [
  { name: 'select without a label', generator: 'AuthoredSelect', attributes: { className: 'pick', options }, target: 'select.pick' },
  { name: 'select in its label', generator: 'AuthoredSelect', attributes: { label: 'Size', labelClassName: 'pick', options }, target: 'label.pick select' },
  { name: 'input without a label', generator: 'AuthoredInput', attributes: { type: 'text', className: 'pick' }, target: 'input.pick' },
  { name: 'input in its label', generator: 'AuthoredInput', attributes: { type: 'text', label: 'Name', labelClassName: 'pick' }, target: 'label.pick input' },
  { name: 'progress indicator', generator: 'AuthoredInput', attributes: { tagName: 'progress', className: 'pick', value: '1', max: '2' }, target: 'progress.pick' },
  { name: 'textarea without a label', generator: 'AuthoredTextarea', attributes: { className: 'pick' }, target: 'textarea.pick' },
  { name: 'textarea in its label', generator: 'AuthoredTextarea', attributes: { label: 'Message', labelClassName: 'pick' }, target: 'label.pick textarea' },
  { name: 'button', generator: 'AuthoredButton', attributes: { text: 'Open', className: 'pick', type: 'button' }, target: 'button.pick' },
  { name: 'form', generator: 'AuthoredNativeForm', attributes: { className: 'pick' }, target: 'form.pick', inner: true },
  { name: 'choice group', generator: 'CapturedChoiceGroup', attributes: { className: 'pick' }, target: 'div.pick', inner: true },
  { name: 'copy button', generator: 'CopyToClipboard', attributes: { className: 'pick', label: 'Copy', copyText: 'text' }, target: 'button.pick' },
  { name: 'description list', generator: 'DescriptionList', attributes: { className: 'pick', groups: [{ terms: [{ content: 'Term' }], descriptions: [{ content: 'Meaning' }] }] }, target: 'dl.pick' },
  { name: 'theme toggle', generator: 'ThemeToggle', attributes: { className: 'pick', lightLabel: 'Light', darkLabel: 'Dark' }, target: 'button.pick' },
  { name: 'theme mode buttons', generator: 'ThemeToggle', attributes: { groupClassName: 'pick', selectionButtons: [{ mode: 'light', ariaLabel: 'Light' }, { mode: 'dark', ariaLabel: 'Dark' }] }, target: 'div.pick' },
  { name: 'carousel', generator: 'AuthoredCarousel', attributes: { ariaLabel: 'Photos' }, target: '.blocks-engine-authored-carousel-editor strong' },
];

const setup = JSON.parse(execFileSync('php', ['-r', `
require $argv[1] . '/vendor/autoload.php';
$blocks = array();
foreach ( array_unique(json_decode($argv[3], true)) as $generator ) {
    $class = 'Automattic\\\\BlocksEngine\\\\PhpTransformer\\\\HtmlToBlocks\\\\Generators\\\\' . $generator . 'BlockGenerator';
    $definition = (new $class())->definition('CapturedChoiceGroup' === $generator ? 'fixture/captured-choice-group' : 'fixture');
    $blocks[$generator] = array('json' => $definition['block_json'], 'script' => $definition['assets']['index.js']);
}
// Editor packages in dependency order, as WordPress registers them.
$packages = require $argv[2] . '/wp-includes/assets/script-loader-packages.php';
$scripts = array();
$add = static function (string $handle) use (&$add, &$scripts, $packages): void {
    if ( isset($scripts[$handle]) ) return;
    $scripts[$handle] = false;
    $vendor = array('react' => array(), 'react-dom' => array('react'), 'react-jsx-runtime' => array('react'), 'moment' => array(), 'lodash' => array(), 'wp-polyfill' => array());
    $package = preg_replace('/^wp-/', '', $handle);
    foreach ( $vendor[$handle] ?? $packages[$package . '.js']['dependencies'] as $dependency ) $add($dependency);
    unset($scripts[$handle]);
    $scripts[$handle] = '/wp-includes/js/dist/' . ( isset($vendor[$handle]) ? 'vendor/' . $handle : $package ) . '.min.js';
};
$add('react-dom');
$add('wp-block-library');
echo json_encode(array('blocks' => $blocks, 'scripts' => array_values($scripts)));
`, root, wordpress, JSON.stringify(cases.map(({ generator }) => generator))], { encoding: 'utf8' }));

const canvasCss = readFileSync(path.join(wordpress, 'wp-includes/css/dist/block-editor/content.min.css'), 'utf8');
const css = canvasCss + 'body{margin:20px}.wp-block-group{padding:20px}.pick{padding:12px}select.pick,input.pick,textarea.pick{width:200px;height:60px}';

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
try {
  const page = await browser.newPage({ viewport: { width: 1000, height: 700 } });
  await page.route('**/*', route => route.request().url() === 'http://editor.test/'
    ? route.fulfill({ contentType: 'text/html', body: '<!doctype html><html><body><div id="root"></div></body></html>' })
    : route.abort());
  await page.goto('http://editor.test/');
  for (const script of setup.scripts) await page.addScriptTag({ path: path.join(wordpress, script) });
  await page.evaluate(() => wp.blockLibrary.registerCoreBlocks());
  for (const { json, script } of Object.values(setup.blocks)) {
    // WordPress registers block.json first; the script adds edit and save.
    await page.evaluate(settings => wp.blocks.unstable__bootstrapServerSideBlockDefinitions({ [settings.name]: settings }), json);
    await page.addScriptTag({ content: script });
  }
  await page.evaluate(css => {
    const { createElement, createRoot, useState } = wp.element;
    function Editor() {
      const [blocks, setBlocks] = useState([]);
      window.setBlocks = setBlocks;
      return createElement(wp.blockEditor.BlockEditorProvider, { useSubRegistry: false, value: blocks, onInput: setBlocks, onChange: setBlocks },
        createElement(wp.blockEditor.BlockCanvas, { height: '600px', styles: [{ css }] }));
    }
    createRoot(document.getElementById('root')).render(createElement(Editor));
  }, css);
  const canvas = page.frameLocator('iframe[name="editor-canvas"]');

  const results = [];
  for (const { name, generator, attributes, target, inner } of cases) {
    const type = setup.blocks[generator].json.name;
    await page.evaluate(({ type, attributes, inner }) => {
      const { createBlock } = wp.blocks;
      const paragraph = () => createBlock('core/paragraph', { content: 'Text' });
      wp.data.dispatch('core/block-editor').clearSelectedBlock();
      window.setBlocks([createBlock('core/group', {}, [paragraph(), createBlock(type, attributes, inner ? [paragraph()] : [])])]);
    }, { type, attributes, inner });
    const box = await canvas.locator(target).first().boundingBox();
    // Containers and lists are clicked on their own padding, not a child.
    const point = inner || ['dl.pick', 'div.pick'].includes(target) ? { x: 4, y: 4 } : { x: box.width / 2, y: box.height / 2 };
    await page.mouse.click(box.x + point.x, box.y + point.y);
    await page.waitForTimeout(100);
    results.push([name, await page.evaluate(() => wp.data.select('core/block-editor').getSelectedBlock()?.name ?? null), type]);
    await page.keyboard.press('Escape');
  }
  assert.deepEqual(results.filter(([, selected, type]) => selected !== type), [], 'a click on a generated block selects that block');

  // Backspace in the field that is the block itself edits its text.
  await page.evaluate(type => window.setBlocks([wp.blocks.createBlock(type, { type: 'email', className: 'pick' })]), 'fixture/authored-input');
  await canvas.locator('input.pick').click();
  await page.keyboard.type('ab');
  await page.keyboard.press('Backspace');
  assert.deepEqual(await page.evaluate(() => wp.data.select('core/block-editor').getBlocks().map(({ name, attributes }) => [name, attributes.value])),
    [['fixture/authored-input', 'a']], 'Backspace in an email field removes a character and keeps the block');
} finally {
  await browser.close();
}
console.log('generated block editor selection passed');
