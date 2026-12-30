<?php
declare(strict_types=1);

/**
 * A form a provider binds is preserved as one `core/html` block, which takes
 * no class and is replaced wholesale. A site builder wraps it in a component
 * provider that only restates its ancestor's custom properties, around a
 * bare div (#7967):
 *
 *     .host[style="--c1:…"] > .card > div[style="--c1:…"] > div > form
 *
 * The inner provider's values are what it already inherits and the bare div
 * carries nothing, so neither restates anything on the form: both fold, and
 * the binding still finds the form's own markup. A provider setting another
 * value, or a wrapper with a class the form cannot take, keeps its group.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfbf_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-bound-form: {$message}\n");
        exit(1);
    }
}

$vars = '--c1:var(--base);--c2:var(--accent)';
$compile = static function (string $innerStyle, string $bareClass) use ($vars): array {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main id="m"><p>Intro</p>'
        . '<div class="host" style="' . $vars . '" data-hook="provider" data-blocks-engine-node-id="h">'
        . '<div class="card" style="--sx:0px;overflow:visible" data-blocks-engine-node-id="c">'
        . '<div style="' . $innerStyle . '" data-hook="provider" data-blocks-engine-node-id="p">'
        . '<div' . ('' === $bareClass ? '' : ' class="' . $bareClass . '"') . ' data-blocks-engine-node-id="b">'
        . '<form id="order" data-blocks-engine-node-id="f"><input type="text" aria-label="Name"><input type="phone" aria-label="Phone"></form>'
        . '</div></div></div></div><p>Outro</p></main></body></html>';
    $css = ':root{--base:#123;--accent:#456}.card{background:#eee;padding:10px;box-shadow:var(--sx) 0 2px #000}form{color:var(--c1)}';
    $paint = array('background-color' => 'rgb(238, 238, 238)', 'padding-top' => '10px', 'padding-right' => '10px', 'padding-bottom' => '10px', 'padding-left' => '10px');
    $inner = array(10, 110, 780, 100);
    $nodes = array(
        'h' => array('box' => array(0, 100, 800, 120)),
        'c' => array('box' => array(0, 100, 800, 120), 'styles' => $paint),
        'p' => array('box' => $inner),
        'b' => array('box' => $inner),
        'f' => array('box' => $inner),
    );
    return (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    )))->toArray();
};
// The block around the form's `core/html` block, as `[name, attrs]`.
$formParent = static function (array $blocks) use (&$formParent): ?array {
    foreach ($blocks as $block) {
        foreach ($block['innerBlocks'] ?? array() as $child) {
            if ('core/html' === ($child['blockName'] ?? null) && str_contains((string) ($child['innerHTML'] ?? ''), 'id="order"')) {
                return array($block['blockName'], $block['attrs'] ?? array());
            }
        }
        $found = $formParent($block['innerBlocks'] ?? array());
        if (null !== $found) return $found;
    }
    return null;
};
$binding = static function (array $result): string {
    foreach ($result['fallbacks'] ?? array() as $finding) {
        $markup = (string) ($finding['binding']['search_block_markup'] ?? '');
        if (str_contains($markup, 'id="order"')) return $markup;
    }
    return '';
};

// 1. Restated custom properties and a bare div: both fold into the form.
$folded = $compile($vars, '');
$parent = $formParent($folded['blocks']);
rwfbf_assert(null !== $parent, 'the form should stay one core/html block: ' . $folded['serialized_blocks']);
rwfbf_assert(str_contains((string) ($parent[1]['className'] ?? ''), 'card'), 'the form should sit directly in the card: ' . json_encode($parent));
$markup = $binding($folded);
rwfbf_assert('' !== $markup && str_contains((string) $folded['serialized_blocks'], $markup), 'the binding should still find the form markup: ' . $markup);

// 2. A provider setting another value is not restating: it keeps its group.
$distinct = $compile('--c1:var(--accent);--c2:var(--accent)', '');
$parent = $formParent($distinct['blocks']);
rwfbf_assert(null !== $parent && ! str_contains((string) ($parent[1]['className'] ?? ''), 'card'), 'a provider with its own values should keep its group: ' . json_encode($parent));

// 3. A class the form cannot take keeps the wrapper.
$classed = $compile($vars, 'slot');
$parent = $formParent($classed['blocks']);
rwfbf_assert(null !== $parent && str_contains((string) ($parent[1]['className'] ?? ''), 'slot'), 'a classed wrapper should keep its group: ' . json_encode($parent));

echo "restated-wrapper-fold-bound-form: ok\n";
