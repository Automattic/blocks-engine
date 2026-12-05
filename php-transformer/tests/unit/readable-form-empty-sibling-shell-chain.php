<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Empty status and alert regions beside a form's only container lower to no
// block, so they must not split one retained wrapper chain into two shells:
// the form lowers exactly as it does without them. Inside one field item, an
// empty error slot must not fold the item's wrapper into its control frames.

/** @return array<string, mixed> The form's fallback finding. */
function empty_sibling_chain_finding(string $siblings, ?string $cells = null): array
{
    $field = static fn (string $name): string => '<div class="cell" style="grid-column:span 6"><label for="f-' . $name . '">' . ucfirst($name) . '</label><input id="f-' . $name . '" name="' . $name . '"></div>';
    $html = '<style>.root{position:relative}.cols{display:grid;grid-template-columns:repeat(12,1fr);gap:16px}.slot{margin:0}.box{display:flex;border:1px solid}.prefix{display:flex}</style>'
        . '<form method="post" action="#"><div class="root" data-part="root"><div class="cols" style="--columns:12">'
        . ($cells ?? $field('first') . $field('last')) . '<div class="cell" style="grid-column:span 12"><button type="submit">Send</button></div>'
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

// A field item whose control frames sit beside an empty error slot: the
// item's wrapper (its grid placement) stays a shell of its own above them.
$item = '<div class="cell" style="grid-column:span 6"><label for="f-phone">Phone</label></div>'
    . '<div class="cell phone" style="grid-column:span 6"><div><div class="box"><span class="prefix"><button type="button" aria-label="Country code">+1</button></span>'
    . '<input id="f-phone" name="phone" type="tel"></div></div><div class="err"></div></div>';
$readable = empty_sibling_chain_finding('<div role="status"></div>', $item)['readable_blocks'];
if (array('root', 'cols') !== empty_sibling_chain_wrapper_classes(empty_sibling_chain_shell($readable, 'root'))) {
    throw new RuntimeException('Field item: the root and grid wrappers must still share one shell.');
}
$cell = empty_sibling_chain_shell($readable, 'phone');
if (array('cell phone') !== empty_sibling_chain_wrapper_classes($cell)) {
    throw new RuntimeException('Field item: the item wrapper must not fold into its control frames: ' . json_encode(empty_sibling_chain_wrapper_classes($cell)));
}

echo "Readable form empty sibling shell chain passed\n";
