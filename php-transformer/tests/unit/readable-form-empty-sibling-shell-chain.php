<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Empty status and alert regions beside a form's only container lower to no
// block, so they must not split one retained wrapper chain: the root and grid
// wrappers stay one nested pair holding every cell, exactly as without them.
// Inside one field item, an empty error slot must not fold the item's wrapper
// into its control frames. Both wrappers are ordinary containers (a class, a
// data hook, an inline custom property), so they lower to native groups.

/** @return array<string, mixed> The form's fallback finding, with the page markup under `page`. */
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
            return $fallback + array('page' => (string) ($result['serialized_blocks'] ?? ''));
        }
    }
    throw new RuntimeException('Form must lower to readable blocks.');
}

/** @param list<array<string, mixed>> $blocks @return array<string, mixed> The block whose own class list or any layout-shell wrapper holds `$class`. */
function empty_sibling_chain_block(array $blocks, string $class): array
{
    foreach ($blocks as $block) {
        $classes = explode(' ', (string) ($block['attrs']['className'] ?? ''));
        foreach ($block['attrs']['wrappers'] ?? array() as $wrapper) {
            $classes = array_merge($classes, explode(' ', (string) ($wrapper['attributes']['class'] ?? '')));
        }
        if (in_array($class, $classes, true)) {
            return $block;
        }
        $found = empty_sibling_chain_block($block['innerBlocks'] ?? array(), $class);
        if (array() !== $found) {
            return $found;
        }
    }
    return array();
}

/** @param array<string, mixed> $block */
function empty_sibling_chain_is_group(array $block, string $class): bool
{
    return 'core/group' === ($block['blockName'] ?? null)
        && in_array($class, explode(' ', (string) ($block['attrs']['className'] ?? '')), true);
}

/**
 * The root wraps the grid, which keeps every cell. When the form composes a
 * binding slot, the page owns the root and the readable form is the grid
 * slot alone; the root then wraps that slot in the page markup.
 *
 * @param array<string, mixed> $finding
 */
function empty_sibling_chain_assert_pair(array $finding, string $case, int $cells = 3): void
{
    $readable = $finding['readable_blocks'];
    $cols = empty_sibling_chain_block($readable, 'cols');
    if (! empty_sibling_chain_is_group($cols, 'cols') || $cells !== count($cols['innerBlocks'] ?? array())) {
        throw new RuntimeException($case . ': the grid wrapper must be one native group keeping every cell.');
    }
    $root = empty_sibling_chain_block($readable, 'root');
    if (array() !== $root) {
        if (! empty_sibling_chain_is_group($root, 'root') || 1 !== count($root['innerBlocks'] ?? array()) || $cols !== $root['innerBlocks'][0]) {
            throw new RuntimeException($case . ': the root wrapper must be a native group directly around the grid.');
        }
        return;
    }
    if (1 !== preg_match('/<!-- wp:group \{[^}]*"className":"root[ "][^>]*-->\s*<div[^>]*>\s*<!-- wp:group \{[^}]*"className":"cols[ "]/', $finding['page'])) {
        throw new RuntimeException($case . ': the page must keep the root wrapper directly around the grid slot.');
    }
}

$withoutLive = empty_sibling_chain_finding('');
if (array() === empty_sibling_chain_block($withoutLive['readable_blocks'], 'root')) {
    throw new RuntimeException('Without live regions the readable form holds the root wrapper.');
}
empty_sibling_chain_assert_pair($withoutLive, 'no regions');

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
    empty_sibling_chain_assert_pair($finding, $case);
}

// A field item whose control frames sit beside an empty error slot: the
// item's wrapper (its grid placement) stays a block of its own above them.
$item = '<div class="cell" style="grid-column:span 6"><label for="f-phone">Phone</label></div>'
    . '<div class="cell phone" style="grid-column:span 6"><div><div class="box"><span class="prefix"><button type="button" aria-label="Country code">+1</button></span>'
    . '<input id="f-phone" name="phone" type="tel"></div></div><div class="err"></div></div>';
$finding = empty_sibling_chain_finding('<div role="status"></div>', $item);
empty_sibling_chain_assert_pair($finding, 'field item');
$cell = empty_sibling_chain_block($finding['readable_blocks'], 'phone');
if (! empty_sibling_chain_is_group($cell, 'phone') || in_array('box', explode(' ', (string) ($cell['attrs']['className'] ?? '')), true)
    || array() === empty_sibling_chain_block($cell['innerBlocks'] ?? array(), 'box')) {
    throw new RuntimeException('Field item: the item wrapper must not fold into its control frames.');
}

echo "Readable form empty sibling shell chain passed\n";
