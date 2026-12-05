<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Empty status and alert regions beside a form's only container lower to no
// block, so they must not split one retained wrapper chain into two shells:
// the form lowers exactly as it does without them.

/** @return list<array<string, mixed>> */
function empty_sibling_chain_readable(string $siblings): array
{
    $field = static fn (string $name): string => '<div class="cell" style="grid-column:span 6"><label for="f-' . $name . '">' . ucfirst($name) . '</label><input id="f-' . $name . '" name="' . $name . '"></div>';
    $html = '<style>.root{position:relative}.cols{display:grid;grid-template-columns:repeat(12,1fr);gap:16px}</style>'
        . '<form method="post" action="#"><div class="root" data-part="root"><div class="cols" style="--columns:12">'
        . $field('first') . $field('last') . '<div class="cell" style="grid-column:span 12"><button type="submit">Send</button></div>'
        . '</div>' . $siblings . '</div></form>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    foreach ($result['fallbacks'] ?? array() as $fallback) {
        if (! empty($fallback['readable_blocks'])) {
            return $fallback['readable_blocks'];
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

$live = '<div role="status"><div style="transition:opacity 350ms;opacity:0"></div></div><div role="alert"></div>';
$withLive = empty_sibling_chain_readable($live);
$withoutLive = empty_sibling_chain_readable('');

$shell = empty_sibling_chain_shell($withLive, 'root');
if (array('root', 'cols') !== empty_sibling_chain_wrapper_classes($shell)) {
    throw new RuntimeException('Empty live regions must not split the root and grid wrappers into separate shells: ' . json_encode(empty_sibling_chain_wrapper_classes($shell)));
}
if (empty_sibling_chain_wrapper_classes(empty_sibling_chain_shell($withoutLive, 'root')) !== empty_sibling_chain_wrapper_classes($shell)) {
    throw new RuntimeException('Empty live regions must lower like their absence.');
}
if (3 !== count($shell['innerBlocks'] ?? array())) {
    throw new RuntimeException('The merged shell must keep every grid cell.');
}

echo "Readable form empty sibling shell chain passed\n";
