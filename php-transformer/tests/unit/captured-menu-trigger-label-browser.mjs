import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
const { chromium } = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');

// The saved blocks with their dialog shells and button render metadata, as the
// theme's render filters publish them, and the theme's dialog script.
const pages = JSON.parse(execFileSync('php', ['-r', `
require $argv[1] . '/vendor/autoload.php';
require $argv[1] . '/tests/fixtures/render-core-dialogs.php';
$compile = require $argv[1] . '/tests/fixtures/captured-menu-trigger-label.php';
$definition = (new Automattic\\BlocksEngine\\PhpTransformer\\WordPress\\CapturedDialogBlockContract())->definition('custom/captured-dialog');
$pages = array();
foreach (array('swap' => '{"closed":"☰","opened":"×"}', 'plain' => null, 'malformed' => '{"closed":"☰","opened":["×"]}') as $name => $label) {
    $result = $compile($label);
    $blocks = preg_replace_callback('/<!-- wp:button (\\{.*?\\}) -->\\s*<div(.*?)<button/s', static function (array $match): string {
        $runtime = json_decode($match[1], true)['metadata']['blocksEngineRuntimeAttributes'] ?? array();
        $write = static fn (array $names): string => implode('', array_map(static fn (string $name): string => ' ' . $name . '="' . htmlspecialchars($runtime[$name], ENT_QUOTES) . '"', array_filter($names, static fn (string $name): bool => isset($runtime[$name]))));
        return str_replace($match[0], '<!-- wp:button ' . $match[1] . ' --><div' . $write(array_diff(array_keys($runtime), array('aria-label', 'aria-controls'))) . $match[2] . '<button' . $write(array('aria-label')), $match[0]);
    }, $result['serialized_blocks']);
    $css = '';
    foreach ($result['assets'] as $asset) if ('css' === ($asset['kind'] ?? '') && !str_contains($asset['path'], 'editor-')) $css .= $asset['content'];
    // WordPress renders the navigation; its links are what the panel holds.
    $blocks = preg_replace('/<!-- wp:navigation \\{.*?<!-- \\/wp:navigation -->/s', '<nav id="links" class="wp-block-navigation links"><a href="#work">Work</a><a href="#about">About</a></nav>', $blocks);
    $html = preg_replace('/<!--.*?-->/s', '', render_core_dialogs($blocks));
    $pages[$name] = array('html' => '<!doctype html><meta charset="utf-8"><style>' . $css . $definition['assets']['style.css'] . '</style>' . $html, 'script' => $definition['view_js']);
}
echo json_encode($pages);
`, fileURLToPath(new URL('../..', import.meta.url)).replace(/\/$/, '')], { encoding: 'utf8' }));

const browser = await chromium.launch();
try {
    for (const [name, resting, opened] of [['swap', '☰', '×'], ['swap', 'Site menu', 'Site menu'], ['plain', '☰', '☰'], ['malformed', '☰', '☰']]) {
        const tab = await browser.newPage({ viewport: { width: 390, height: 800 } });
        await tab.setContent(pages[name].html);
        const button = tab.locator('#toggle button');
        // An owner's own label is not the observed one, so it stays as written.
        if ('Site menu' === resting) await button.evaluate((element) => { element.textContent = 'Site menu'; });
        await tab.addScriptTag({ content: pages[name].script });
        const read = async () => [(await button.textContent()).trim(), await button.getAttribute('aria-expanded'), await button.getAttribute('aria-label')];
        const accessible = 'plain' === name ? null : 'Menu';
        assert.deepEqual(await read(), [resting, 'false', accessible], `${name}: resting`);
        for (const close of ['button', 'escape', 'link', 'button']) {
            await button.click();
            assert.deepEqual(await read(), [opened, 'true', accessible], `${name}: open`);
            if ('button' === close) await button.click();
            else if ('escape' === close) await tab.keyboard.press('Escape');
            else await tab.locator('#links a[href="#about"]').click();
            await tab.waitForFunction(() => document.querySelector('#toggle button').getAttribute('aria-expanded') === 'false');
            await tab.waitForTimeout(50);
            assert.deepEqual(await read(), [resting, 'false', accessible], `${name}: closed by ${close}`);
        }
        await tab.close();
    }
} finally {
    await browser.close();
}
console.log('OK: captured-menu-trigger-label-browser passed');
