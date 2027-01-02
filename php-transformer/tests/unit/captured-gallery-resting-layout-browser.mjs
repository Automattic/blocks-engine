import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

const {chromium} = await import(process.env.PLAYWRIGHT_MODULE || 'playwright');
const result = JSON.parse(execFileSync('php', ['-r', `
require 'vendor/autoload.php';
$fixture = require 'tests/fixtures/captured-gallery-resting-layout.php';
$r = (new Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactCompiler())->compile($fixture['capture'])->toArray();
$css = ''; foreach ($r['assets'] as $asset) if ('css' === $asset['kind']) $css .= "\\n" . $asset['content'];
// Restate the two relevant render-time projections on the saved block HTML:
// hidden on the inactive Group, and the native tag/attributes on arrow boxes.
$render = static function (array $block) use (&$render): string {
    $html = ''; $child = 0;
    foreach ($block['innerContent'] as $part) $html .= $part ?? $render($block['innerBlocks'][$child++]);
    $meta = $block['attrs']['metadata'] ?? array();
    if (isset($meta['blocksEngineRuntimeAttributes']['hidden'])) return preg_replace('~^<div\\b~', '<div hidden', $html, 1);
    if ('button' !== ($meta['blocksEngineControlTagName'] ?? null)) return $html;
    $attrs = ''; foreach ($meta['blocksEngineControlBox'] as $name => $value) $attrs .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
    return preg_replace('~</div>\\s*$~', '</button>', preg_replace('~^<div\\b[^>]*>~', '<button' . $attrs . '>', $html, 1), 1);
};
$runtime = new Automattic\\BlocksEngine\\PhpTransformer\\WordPress\\Runtime();
$html = implode('', array_map($render, $runtime->parseBlocks($r['serialized_blocks'])));
echo json_encode(array('source' => $fixture['files']['files']['index.html'], 'html' => '<!doctype html><style>' . $css . '</style>' . $html), JSON_THROW_ON_ERROR);
`], {cwd: fileURLToPath(new URL('../..', import.meta.url)), encoding: 'utf8'}));

const browser = await chromium.launch(process.env.CHROMIUM_PATH ? {executablePath: process.env.CHROMIUM_PATH} : {});
try {
    for (const width of [390, 680, 1100, 1600]) {
        const page = await browser.newPage({viewport: {width, height: 800}});
        const measure = async html => {
            await page.setContent(html);
            return page.locator('.exhibit').evaluate(root => {
                const section = root.getBoundingClientRect();
                const rect = node => {
                    const box = node.getBoundingClientRect();
                    return [box.left - section.left, box.top - section.top, box.width, box.height].map(Math.round);
                };
                const nodes = root.querySelectorAll('h1, .caption a, .pager button, .steps button');
                return [section.height, ...Array.from(nodes).filter(node => node.getClientRects().length).map(rect)];
            });
        };
        assert.deepEqual(await measure(result.html), await measure(result.source), `resting section, heading, link and controls at ${width}px`);
        await page.close();
    }
} finally {
    await browser.close();
}
console.log('Captured gallery resting layout passed');
