<?php
declare(strict_types=1);

/**
 * The route match index holds one parsed document per route, and compose
 * appends the shared chrome to every route, so most elements repeat across
 * routes with the same attributes. Matching must not keep a separate copy of
 * each repeated element's class list and attribute values, nor key each
 * element by its full node path. Generated routes: 32 pages, one deep header
 * and footer with long class lists. Measures heap growth per element over
 * index construction plus matching that reads every element's classes.
 *
 * Construction alone has its own budget: most of a real site's elements are
 * never a match candidate, so indexing one must not memo its attributes or
 * hold a weak map entry and a hash slot per key for it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\RouteSelectorMatchIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

// Captured chrome carries long class lists that mostly repeat between
// elements, plus one element-specific token.
$classes = static fn (string $role, int $i): string => sprintf('chrome-%s-%d ', $role, $i) . implode(' ', array_map(static fn (int $n): string => sprintf('site-chrome-layout-region-token-%02d', $n), range(1, 12)));
$nest = static function (string $role, int $depth, string $leaf) use ($classes): string {
    $open = $close = '';
    for ($i = 0; $i < $depth; ++$i) {
        $open .= '<div class="' . $classes($role, $i) . '" data-role="' . $role . '-' . $i . '">';
        $close = '</div>' . $close;
    }
    return $open . $leaf . $close;
};
$links = '';
for ($i = 0; $i < 40; ++$i) $links .= '<li class="' . $classes('item', $i) . '"><a class="menu-link" href="/recipes/' . $i . '/">Fresh Greens ' . $i . '</a></li>';
$header = $nest('header', 24, '<nav class="site-nav"><ul class="menu">' . $links . '</ul></nav>');
$footer = $nest('footer', 24, '<ul class="menu">' . $links . '</ul><p class="note">Seasonal produce</p>');

$documents = array();
for ($route = 0; $route < 32; ++$route) {
    $body = '';
    for ($i = 0; $i < 30; ++$i) $body .= '<section class="card card-' . $route . '-' . $i . '"><h2 class="card-title">Recipe ' . $i . '</h2><p class="card-text">Greens and grains.</p></section>';
    $documents['recipes/' . $route . '/index.html'] = HtmlSerialization::parseDocument('<html><body>' . $header . '<main class="page">' . $body . '</main>' . $footer . '</body></html>');
}
$elements = 0;
foreach ($documents as $document) $elements += $document->getElementsByTagName('*')->length;

gc_collect_cycles();
memory_reset_peak_usage();
$before = memory_get_usage();
$index = new RouteSelectorMatchIndex($documents);
$constructed = (memory_get_peak_usage() - $before) / $elements;
// An arm with no positive key (a negation) reads the class list of every
// element on every route, as cascade footprints of real stylesheets do.
$matched = 0;
foreach (array_keys($documents) as $owner) {
    foreach (array('div a', ':not(.is-hidden)', 'li a:hover', 'section h2') as $arm) $matched += count($index->matchedElements($arm, $owner) ?? array());
}
$perElement = (memory_get_peak_usage() - $before) / $elements;

$expected = 32 * 80 + $elements + 32 * 80 + 32 * 30;
if ($expected !== $matched) {
    fwrite(STDERR, sprintf("Route match index changed its matches: expected %d, got %d\n", $expected, $matched));
    exit(1);
}
// Per-element copies and node-path keys measured about 3,950 bytes per
// element here (PHP 8.6); shared lists and short keys about 2,350.
// Construction alone measured about 2,100 bytes per element with each
// element's class tokens memoized, a weak map key and key sets; about 770
// with one object-id slot and key lists.
$constructionBudget = 1200;
if ($constructed > $constructionBudget) {
    fwrite(STDERR, sprintf("Route match index construction grew the heap %.0f bytes per element over %d elements, over the %d-byte budget\n", $constructed, $elements, $constructionBudget));
    exit(1);
}
$budget = 3000;
if ($perElement > $budget) {
    fwrite(STDERR, sprintf("Route match index heap growth is %.0f bytes per element over %d elements, over the %d-byte budget\n", $perElement, $elements, $budget));
    exit(1);
}
fwrite(STDOUT, sprintf("Route match index heap budget passed: %.0f bytes per element over %d elements (%.0f to construct)\n", $perElement, $elements, $constructed));
