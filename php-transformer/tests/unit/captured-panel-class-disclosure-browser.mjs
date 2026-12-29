import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');

// The saved blocks with their render metadata on the block root, as the theme's
// render filter publishes it, the compiled author CSS and the theme's scripts.
const page = execFileSync('php', ['-r', `
require $argv[1] . '/vendor/autoload.php';
$fixture = require $argv[1] . '/tests/fixtures/captured-panel-class-disclosure.php';
$result = $fixture['compile']($fixture['html'], $fixture['component']);
$html = preg_replace_callback('/<!-- wp:button (\\{.*?\\}) -->\\s*<div/s', static function (array $match): string {
    $attributes = '';
    foreach (json_decode($match[1], true)['metadata']['blocksEngineRuntimeAttributes'] ?? array() as $name => $value) $attributes .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
    return '<div' . $attributes;
}, $result['serialized_blocks']);
$css = '';
foreach ($result['assets'] as $asset) if ('css' === ($asset['kind'] ?? '') && !str_contains($asset['path'], 'editor-')) $css .= $asset['content'];
$script = '';
foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $operation) {
    if ('theme_bootstrap' !== ($operation['kind'] ?? '')) continue;
    $source = $operation['canonical_payload'] ?? $operation['payload']['data'] ?? '';
    if (str_contains($source, 'replayPanelClassToggles')) $script = Automattic\\BlocksEngine\\PhpTransformer\\WordPressSitePlan\\PanelClassToggleRuntime::script();
}
echo json_encode(array('html' => '<!doctype html><style>' . $css . '</style>' . $html, 'script' => $script));
`, fileURLToPath(new URL('../..', import.meta.url)).replace(/\/$/, '')], { encoding: 'utf8' });
const { html, script } = JSON.parse(page);

const browser = await chromium.launch();
try {
    for (const edited of [false, true]) {
        const tab = await browser.newPage();
        await tab.setContent(html);
        const button = tab.locator('#toggle button');
        if (edited) await button.evaluate((element) => { element.textContent = 'All guides'; });
        if (script) await tab.addScriptTag({ content: script });
        const read = async () => ({
            shown: await tab.locator('#topics > details:visible').count(),
            expanded: await button.getAttribute('aria-expanded'),
            label: (await button.textContent()).trim(),
        });
        const closed = { shown: 2, expanded: 'false', label: edited ? 'All guides' : 'Show every topic' };
        const open = { shown: 6, expanded: 'true', label: edited ? 'All guides' : 'Show fewer topics' };
        await button.click();
        assert.deepEqual(await read(), open, 'a press reveals every item');
        await button.press('Enter');
        assert.deepEqual(await read(), closed, 'a second press hides them again');
        await tab.close();
    }
} finally {
    await browser.close();
}
console.log('OK: captured-panel-class-disclosure-browser passed');
