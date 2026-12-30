<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A layout shell replaces editable Groups with one generated block, so a run
// folds only when folding can meet the budget it exceeds. A mixed run (divs
// above a region) is charged against the document budget like any other.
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

// Within the document budget, or (20) so deep that levels no fold can remove
// already pass it: a shell would buy nothing, so every box stays a Group.
foreach (array(5, 8, 12, 20) as $levels) {
    $result = $transform($mixed($levels));
    $app = $result['blocks'][0] ?? array();
    if (str_contains($result['serialized_blocks'], 'layout-shell')
        || 'app' !== ($app['attrs']['anchor'] ?? '')
        || 'view' !== ($app['innerBlocks'][0]['attrs']['anchor'] ?? '')
        || 'page' !== ($app['innerBlocks'][0]['innerBlocks'][0]['attrs']['anchor'] ?? '')
        || $levels + 4 !== $depth($result['blocks'])) {
        throw new RuntimeException('A mixed run that needs no shell, or gains nothing from one, must keep its native Groups at ' . $levels . ' levels.');
    }
}
// Over the document budget, which folding meets: the run still folds.
$result = $transform($mixed(17));
if (! str_contains($result['serialized_blocks'], 'layout-shell') || 20 < $depth($result['blocks'])) {
    throw new RuntimeException('A branch over the document budget must still fold into it.');
}

// Depth is measured over the document. One run could fold into the budget, but
// boxes that each hold copy of their own keep another branch over it, so the
// fold buys nothing: neither branch gets a shell.
$nest = static function (string $name, int $levels, string $beside = ''): string {
    $inner = '<p>Leaf</p>';
    for ($i = $levels; $i > 0; --$i) $inner = '<div id="' . $name . '-' . $i . '">' . $beside . $inner . '</div>';
    return $inner;
};
$run = $nest('run', 21);
$result = $transform($run . $nest('stuck', 21, '<p>Copy</p>'));
if (str_contains($result['serialized_blocks'], 'layout-shell')
    || 'run-1' !== ($result['blocks'][0]['attrs']['anchor'] ?? '')
    || 'run-2' !== ($result['blocks'][0]['innerBlocks'][0]['attrs']['anchor'] ?? '')) {
    throw new RuntimeException('A run must stay native when another branch keeps the document over its depth budget.');
}
$result = $transform($nest('run', 30) . $nest('stuck', 21, '<p>Copy</p>'));
if (22 !== $depth($result['blocks'])) {
    throw new RuntimeException('A run must fold where keeping it would make the document deeper than it has to be.');
}
$result = $transform($run . $nest('near', 19, '<p>Copy</p>'));
if (1 !== substr_count($result['serialized_blocks'], '/layout-shell {') || 20 < $depth($result['blocks'])) {
    throw new RuntimeException('A run must fold when that brings the document within its depth budget.');
}
// A branch over the budget even when folded keeps its Groups, so it is as deep
// as those Groups make it. A run no deeper than that gains nothing either.
$result = $transform($nest('run', 25) . str_replace('<p>Leaf</p>', $nest('stuck', 21, '<p>Copy</p>'), $nest('deep', 6)));
if (str_contains($result['serialized_blocks'], 'layout-shell') || 28 !== $depth($result['blocks'])) {
    throw new RuntimeException('A run must stay native when a branch that keeps its Groups is deeper.');
}

// An ancestor fold saves the branching Group inside the shell, not as part of
// it. Its level makes the budget unreachable, so keep the ancestors native.
$branchingGroup = '<div id="display-shelves"><p>Today’s selection</p>' . $nest('shelf', 18, '<p>Fresh bread</p>') . '</div>';
$result = $transform(str_replace('<p>Leaf</p>', $branchingGroup, $nest('case', 4)));
if (str_contains($result['serialized_blocks'], '/layout-shell ') || 24 !== $depth($result['blocks'])) {
    throw new RuntimeException('The reachability estimate must count the branching Group retained by an ancestor fold.');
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
