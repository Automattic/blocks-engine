<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedNavigationRouteGates;

$assert = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) throw new RuntimeException($message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
};
$marker = 'blocks-engine-navigation-anchor-aaaaaaaaaaaa-0';
$stable = 'blocks-engine-navigation-instance-bbbbbbbbbbbb-0';
$other = 'blocks-engine-navigation-anchor-cccccccccccc-0';
$menu = static fn(string ...$classes): string => '<!-- wp:navigation {"className":"' . $classes[0] . '"} --><!-- wp:navigation-link {"className":"' . ($classes[1] ?? '') . '"} /--><!-- /wp:navigation -->';
// a and b compiled the part's marker; c and d another; e has the part's
// marker in its own content and another in its header; own has no part.
$names = array('a' => 'be-r-0000000a', 'b' => 'be-r-0000000b', 'c' => 'be-r-0000000c', 'd' => 'be-r-0000000d', 'e' => 'be-r-0000000e', 'own' => 'be-r-0000000f', 'own2' => 'be-r-00000010');
$sets = array('be-rs-000000ab' => array('a', 'b'), 'be-rs-000000cd' => array('c', 'd'));
$pages = array();
foreach ($names as $source => $class) {
    foreach ($sets as $set => $members) if (in_array($source, $members, true)) $class .= ' ' . $set;
    $compiled = match (true) {
        in_array($source, array('a', 'b'), true) => $menu($stable, $marker),
        in_array($source, array('c', 'd'), true) => $menu($stable, $other),
        'e' === $source => $menu($stable, $other) . $menu('', $marker),
        default => '<!-- wp:paragraph --><p>Own</p><!-- /wp:paragraph -->',
    };
    $pages[] = array('source_path' => $source, 'canonical_block_markup' => 'e' === $source ? $menu('', $marker) : '', '_projected_source_block_markup' => $compiled, 'document_metadata' => array('root_attributes' => array('class' => 'be-r ' . $class)));
}
$sources = array('a', 'b', 'c', 'd', 'e');
$placements = array(
    'shared_shell' => array('placement' => array('kind' => 'shared_shell'), 'provenance' => array('sources' => array_fill_keys($sources, 'hash'))),
    'inline_shared_shell' => array('placement' => array('kind' => 'inline_shared_shell', 'source_paths' => $sources)),
);
$matching = static function (string $css, array $documents, string $classes) use ($names): array {
    $result = array();
    foreach (array_merge($documents, array(array('source_path' => 'unknown', 'document_metadata' => array('root_attributes' => array('class' => ''))))) as $document) {
        $dom = new DOMDocument();
        $dom->loadHTML('<html class="' . $document['document_metadata']['root_attributes']['class'] . '"><body><nav class="' . $classes . '"><a class="' . $classes . '">x</a></nav></body></html>');
        $anchor = $dom->getElementsByTagName('a')->item(0);
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body) use ($anchor, $document, &$result): void {
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) if (CssSelectorMatcher::matches($anchor, CssSelectorMatcher::parse($selector))['matches']) $result[$body][$document['source_path']] = true;
        });
    }
    return array_map(array_keys(...), $result);
};
foreach ($placements as $kind => $placement) {
    $parts = array($placement + array('slug' => 'header', 'canonical_block_markup' => $menu($stable, $marker)));
    $apply = static function (string $css, string $source = 'files') use ($parts, $pages): array {
        $gates = new SharedNavigationRouteGates($parts, $pages);
        $assets = $gates->stylesheets(array(array('kind' => 'css', 'source' => $source, 'content' => $css)));
        return array($assets[0]['content'], $gates->documents($pages));
    };
    // Copies of one rule: adopting routes take the capture's, never another's.
    [$css, $documents] = $apply(
        ":root:where(:root.be-rs-000000ab) .{$marker}{color:capture}"
        . ":where(:root:is(.be-r-0000000c)) .{$marker}{color:other}"
        . ":root:where(:root:not(.be-rs-000000ab)) .{$marker}{color:rest}"
        . "a.{$marker}:where(:root.be-rs-000000ab,:root.be-rs-000000ab *){color:subject}"
    );
    $assert(array('color:capture' => array('a', 'b', 'c', 'd', 'unknown'), 'color:subject' => array('a', 'b', 'c', 'd', 'unknown'), 'color:rest' => array('e', 'own', 'own2')), array_replace(array('color:capture' => null, 'color:subject' => null, 'color:rest' => null), $matching($css, $documents, $marker)), $kind . ': adopting routes get the rules of the chosen capture only.');
    $assert(false, str_contains($css, 'color:other'), $kind . ': a rule left with no route is dropped.');
    $assert(1, preg_match('/^:root:where\(:root:not\(\.be-rs-[0-9a-f]+\)\) /', $css), $kind . ': one route-set class expresses the gate.');
    // Every route compiled the instance marker, so each keeps its own values.
    $own = ":root:where(:root.be-rs-000000cd) .{$stable}{color:own}";
    $assert($own, $apply($own)[0], $kind . ': a marker every route compiled keeps its gates.');
    $unrelated = ":root:where(:root.be-rs-000000ab) .authored,:where(:root.be-rs-000000ab) .{$other}{color:own}";
    $assert($unrelated, $apply($unrelated)[0], $kind . ': rules naming no marker of the part keep their bytes.');
    $negated = ":root:where(:root.be-rs-000000ab) .authored:not(.{$marker}){color:own}";
    $assert($negated, $apply($negated)[0], $kind . ': an excluded marker is not one the route needs.');
    $editor = ":root:where(:root.be-rs-000000ab) .{$marker}{color:own}";
    $assert($editor, $apply($editor, 'editor-static-state')[0], $kind . ': an editor capture is not widened.');
    // A stylesheet the capture loads and an adopting route does not.
    $gates = new SharedNavigationRouteGates($parts, $pages);
    $assert(null, $gates->copyExclusion(".{$marker} a", array('be-r-0000000c', 'be-r-0000000d')), $kind . ': another capture\'s stylesheet is not copied.');
    $assert(null, $gates->copyExclusion(".{$marker} a", array_values($names)), $kind . ': routes loading the stylesheet need no copy.');
    $excluded = $gates->copyExclusion(".{$marker} a", array('be-r-0000000a', 'be-r-0000000b', 'be-r-0000000c'));
    $assert(array('a', 'b', 'c', 'e', 'own', 'own2'), array_column(array_filter($gates->documents($pages), static fn(array $page): bool => str_contains($page['document_metadata']['root_attributes']['class'], (string) $excluded)), 'source_path'), $kind . ': the copy reaches only the adopting route without the stylesheet.');
}
// The overlay submenu markers follow an adopted menu like its other markers:
// without their rules the menu's toggles stay hidden on the adopting route.
foreach (array(NavigationPatternContext::OVERLAY_SUBMENU_TOGGLES_CLASS, NavigationPatternContext::OVERLAY_ONLY_SUBMENU_ICON_CLASS, NavigationPatternContext::OVERLAY_SUBMENU_TOGGLE_PAINT_CLASS_PREFIX . 'aaaaaaaaaaaa') as $overlay) {
    $routes = array('capture' => $menu($overlay), 'adopter' => $menu('menu'));
    $documents = array();
    foreach (array_keys($routes) as $index => $source) $documents[] = array('source_path' => $source, 'canonical_block_markup' => '', '_projected_source_block_markup' => $routes[$source], 'document_metadata' => array('root_attributes' => array('class' => 'be-r be-r-0000000' . $index)));
    $gates = new SharedNavigationRouteGates(array(array('slug' => 'header', 'canonical_block_markup' => $menu($overlay), 'placement' => array('kind' => 'shared_shell'), 'provenance' => array('sources' => array_fill_keys(array_keys($routes), 'hash')))), $documents);
    $assert(true, null !== $gates->copyExclusion(".wp-block-navigation.{$overlay} button", array('be-r-00000000')), $overlay . ': an adopting route gets the overlay submenu rules.');
}
echo "Shared navigation route gates passed.\n";
