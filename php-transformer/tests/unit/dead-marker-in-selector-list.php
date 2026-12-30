<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DeadElementMarkers;

// One projected rule lists every control it styles inside `:is()`. A control
// that was replaced must leave the list without taking the others with it.
$dead = '.blocks-engine-control-aaaaaaaaaaaa-0';
$live = '.blocks-engine-control-bbbbbbbbbbbb-0';
$link = '>:where(.wp-block-button__link)';
$cases = array(
    'a dead arm leaves the live one' => array(":is(:where($dead):not(.x),:where($live):not(.x))$link", ":is(:where($live):not(.x))$link"),
    'only dead arms match nothing' => array(":is(:where($dead):not(.x),$dead)$link", null),
    'a heavier dead arm keeps the specificity' => array(":is(#a$dead,$live)$link", ":is(#a$dead,$live)$link"),
    'a negated list is left as authored' => array("a:not(:is($dead,.y))", "a:not(:is($dead,.y))"),
    'a dead element beside the list still drops the selector' => array(":is($live,.y) $dead", null),
    'a zero-weight list prunes as before' => array(":where($dead,$live)$link", ":where($live)$link"),
);
foreach ($cases as $case => [$selector, $expected]) {
    $actual = DeadElementMarkers::withoutDead($selector, array(substr($live, 1) => true));
    if ($actual !== $expected) throw new RuntimeException("$case: " . var_export($actual, true));
}

echo "Dead marker in a selector list passed\n";
