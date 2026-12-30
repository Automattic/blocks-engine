<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A layout shell replaces editable Groups with one generated block, so a run
// folds for the document's wrapper ratio only when folding can meet it.
$transform = static fn (string $html): array => (new HtmlTransformer())->transform($html)->toArray();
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
