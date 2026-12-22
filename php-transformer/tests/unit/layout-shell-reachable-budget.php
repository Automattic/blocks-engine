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

// The document ratio: folding a run of two around branches of single-child
// boxes no shell can take leaves the ratio exceeded, so it buys nothing.
$stuck = '';
for ($i = 0; $i < 6; ++$i) {
    $branch = '<p>Copy</p>';
    for ($j = 0; $j < 7; ++$j) $branch = '<header id="bar-' . $i . '-' . $j . '">' . $branch . '</header>';
    $stuck .= $branch;
}
$result = $transform('<div id="outer"><div id="inner">' . $stuck . '</div></div>');
if (4.0 >= $result['source_reports']['editability_report']['metrics']['wrapper_to_content_ratio']) {
    throw new RuntimeException('The ratio fixture must exceed the wrapper budget.');
}
if (str_contains($result['serialized_blocks'], 'layout-shell')) {
    throw new RuntimeException('A run must stay native when folding cannot bring the document within the wrapper ratio.');
}
// Folding the same run around fewer such boxes meets the ratio: it folds.
$near = '<div id="item-0"><header><header><p>Copy</p></header></header></div><div id="item-1"><header><header><p>Copy</p></header></header></div>';
$near = str_replace(array('<header><header>', '</header></header>'), array('<header id="a"><header id="b"><header id="c">', '</header></header></header>'), $near);
if (! str_contains($transform('<div id="outer"><div id="inner">' . $near . '</div></div>')['serialized_blocks'], 'layout-shell')) {
    throw new RuntimeException('A run must fold when that brings the document within the wrapper ratio.');
}
echo "Layout shell reachable budget passed\n";
