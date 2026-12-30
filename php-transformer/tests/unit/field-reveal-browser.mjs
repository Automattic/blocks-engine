import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');

// The saved blocks with their render metadata on the block root, as the theme's
// render filter publishes it, the compiled author CSS and the theme's script. A
// plain form stands in for the search block, which only WordPress renders.
const { html, script } = JSON.parse(execFileSync('php', ['-r', `
require $argv[1] . '/vendor/autoload.php';
$fixture = require $argv[1] . '/tests/fixtures/field-reveal.php';
$result = $fixture['compile']($fixture['html']);
$html = preg_replace_callback('/<!-- wp:(?:button|group) (\\{.*?\\}) -->\\s*<(div|header)/s', static function (array $match): string {
    $attributes = '';
    foreach (json_decode($match[1], true)['metadata']['blocksEngineRuntimeAttributes'] ?? array() as $name => $value) $attributes .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
    return '<' . $match[2] . $attributes;
}, $result['serialized_blocks']);
$html = preg_replace('/<!-- wp:search .*?\\/-->/s', '<form><input type="search" name="s"></form>', $html);
$css = '';
foreach ($result['assets'] as $asset) if ('css' === ($asset['kind'] ?? '') && !str_contains($asset['path'], 'editor-')) $css .= $asset['content'];
$script = Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\Generators\\FieldRevealRuntime::script();
echo json_encode(array('html' => '<!doctype html><style>' . $css . '</style>' . $html, 'script' => $script));
`, fileURLToPath(new URL('../..', import.meta.url)).replace(/\/$/, '')], { encoding: 'utf8' }));

const browser = await chromium.launch();
try {
    const tab = await browser.newPage();
    await tab.setContent(html);
    await tab.addScriptTag({ content: script });
    const button = tab.locator('.find button');
    const read = () => tab.evaluate(() => ({
        width: document.querySelector('.clip').getBoundingClientRect().width,
        name: getComputedStyle(document.querySelector('.name')).opacity,
        focused: document.activeElement === document.querySelector('input'),
    }));
    const rest = { width: 8, name: '1', focused: false }, open = { width: 250, name: '0', focused: true };
    assert.deepEqual(await read(), rest);
    await button.click();
    assert.deepEqual(await read(), open, 'a press shows and focuses the field');
    await button.evaluate(element => element.click());
    assert.deepEqual(await read(), open, 'a second press leaves it shown');
    await tab.locator('h1').click();
    assert.deepEqual(await read(), rest, 'a press elsewhere hides it');
    await button.press('Enter');
    assert.deepEqual(await read(), open, 'the keyboard shows it too');
} finally {
    await browser.close();
}
console.log('OK: field-reveal-browser passed');
