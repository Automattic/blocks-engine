<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Empty status and alert regions beside a form's only container lower to no
// block, so they must not split one retained wrapper chain into two shells:
// the form lowers exactly as it does without them.

/** @return array<string, mixed> The form's fallback finding. */
function empty_sibling_chain_finding(string $siblings): array
{
    $field = static fn (string $name): string => '<div class="cell" style="grid-column:span 6"><label for="f-' . $name . '">' . ucfirst($name) . '</label><input id="f-' . $name . '" name="' . $name . '"></div>';
    $html = '<style>.root{position:relative}.cols{display:grid;grid-template-columns:repeat(12,1fr);gap:16px}.slot{margin:0}</style>'
        . '<form method="post" action="#"><div class="root" data-part="root"><div class="cols" style="--columns:12">'
        . $field('first') . $field('last') . '<div class="cell" style="grid-column:span 12"><button type="submit">Send</button></div>'
        . '</div>' . $siblings . '</div></form>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    foreach ($result['fallbacks'] ?? array() as $fallback) {
        if (! empty($fallback['readable_blocks'])) {
            return $fallback;
        }
    }
    throw new RuntimeException('Form must lower to readable blocks.');
}

/** @param list<array<string, mixed>> $blocks @return array<string, mixed> */
function empty_sibling_chain_shell(array $blocks, string $class): array
{
    foreach ($blocks as $block) {
        foreach ($block['attrs']['wrappers'] ?? array() as $wrapper) {
            if (in_array($class, explode(' ', (string) ($wrapper['attributes']['class'] ?? '')), true)) {
                return $block;
            }
        }
        $found = empty_sibling_chain_shell($block['innerBlocks'] ?? array(), $class);
        if (array() !== $found) {
            return $found;
        }
    }
    return array();
}

/** @param array<string, mixed> $block @return list<string> */
function empty_sibling_chain_wrapper_classes(array $block): array
{
    return array_map(static fn (array $wrapper): string => (string) ($wrapper['attributes']['class'] ?? ''), $block['attrs']['wrappers'] ?? array());
}

$withoutLive = empty_sibling_chain_finding('')['readable_blocks'];
$expected = empty_sibling_chain_wrapper_classes(empty_sibling_chain_shell($withoutLive, 'root'));
if (array('root', 'cols') !== $expected) {
    throw new RuntimeException('The root and grid wrappers must share one shell: ' . json_encode($expected));
}

foreach (array(
    // Empty regions outside the layout graph.
    'live regions' => array('<div role="status"><div style="transition:opacity 350ms;opacity:0"></div></div><div role="alert"></div>', false),
    // An empty region with an authored box declaration is a graph spacer.
    'spacer region' => array('<div role="status"><div style="transition:opacity 350ms;opacity:0"></div></div><div role="alert" class="slot"></div>', true),
) as $case => [$siblings, $spacer]) {
    $finding = empty_sibling_chain_finding($siblings);
    $spacers = array_filter($finding['layout_graph']['nodes'] ?? array(), static fn (array $node): bool => str_starts_with((string) $node['id'], 'spacer-'));
    if ($spacer !== (array() !== $spacers)) {
        throw new RuntimeException($case . ': fixture must ' . ($spacer ? '' : 'not ') . 'record a layout spacer.');
    }
    $shell = empty_sibling_chain_shell($finding['readable_blocks'], 'root');
    if ($expected !== empty_sibling_chain_wrapper_classes($shell)) {
        throw new RuntimeException($case . ': empty regions must not split the root and grid wrappers into separate shells: ' . json_encode(empty_sibling_chain_wrapper_classes($shell)));
    }
    if (3 !== count($shell['innerBlocks'] ?? array())) {
        throw new RuntimeException($case . ': the merged shell must keep every grid cell.');
    }
}

echo "Readable form empty sibling shell chain passed\n";
