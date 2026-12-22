<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A layout shell replaces editable Groups with one generated block, so a run
// folds only when folding can meet the budget it exceeds. A mixed run (divs
// above a region) is charged against a local budget of 8 levels.
$transform = static fn (string $html): array => (new HtmlTransformer())->transform($html)->toArray();
$depth = static function (array $blocks) use (&$depth): int {
    $max = 0;
    foreach ($blocks as $block) $max = max($max, 1 + $depth($block['innerBlocks'] ?? array()));
    return $max;
};
$mixed = static function (int $levels): string {
    $inner = '<p>Leaf</p>';
    for ($i = 0; $i < $levels; ++$i) $inner = '<div id="level-' . $i . '"><p>Sibling</p>' . $inner . '</div>';
    return '<div id="app"><div id="view"><main id="page">' . $inner . '</main></div></div>';
};

// Out of reach: levels no fold can remove already pass 8, and the document
// allows the branch as it is. Every box stays a Group.
foreach (array(8, 12) as $levels) {
    $result = $transform($mixed($levels));
    $app = $result['blocks'][0] ?? array();
    if (str_contains($result['serialized_blocks'], 'layout-shell')
        || 'app' !== ($app['attrs']['anchor'] ?? '')
        || 'view' !== ($app['innerBlocks'][0]['attrs']['anchor'] ?? '')
        || 'page' !== ($app['innerBlocks'][0]['innerBlocks'][0]['attrs']['anchor'] ?? '')
        || $levels + 4 !== $depth($result['blocks'])) {
        throw new RuntimeException('A mixed run that cannot meet its budget must keep its native Groups at ' . $levels . ' levels.');
    }
}
// In reach: folding meets the local budget, so the run still folds.
if (! str_contains($transform($mixed(5))['serialized_blocks'], 'layout-shell')) {
    throw new RuntimeException('A mixed run that folding brings within its budget must fold.');
}
// Over the document budget, which folding meets: the run still folds.
$result = $transform($mixed(17));
if (! str_contains($result['serialized_blocks'], 'layout-shell') || 20 < $depth($result['blocks'])) {
    throw new RuntimeException('A branch over the document budget must still fold into it.');
}

// The document ratio: folding one run of two around many single-child boxes
// a shell cannot reach leaves the ratio exceeded, so it buys nothing.
$stuck = '';
for ($i = 0; $i < 6; ++$i) {
    $stuck .= '<header id="h' . $i . '"><header id="i' . $i . '"><header id="j' . $i . '"><header id="k' . $i . '"><header id="l' . $i . '"><header id="n' . $i . '"><p>Copy</p></header></header></header></header></header></header>';
}
$run = '<div id="outer"><div id="inner"><div id="x"><p>One</p></div><div id="y"><p>Two</p></div></div></div>';
$result = $transform($stuck . $run);
if (4.0 >= $result['source_reports']['editability_report']['metrics']['wrapper_to_content_ratio']) {
    throw new RuntimeException('The ratio fixture must exceed the wrapper budget.');
}
if (str_contains($result['serialized_blocks'], 'layout-shell')) {
    throw new RuntimeException('A run must stay native when folding cannot bring the document within the wrapper ratio.');
}
echo "Layout shell reachable budget passed\n";
