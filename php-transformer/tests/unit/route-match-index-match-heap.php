<?php
declare(strict_types=1);

/**
 * The route match index keeps the elements each selector arm matches on each
 * route for the whole compose. Sites have thousands of arms and hundreds of
 * routes, so a kept match must cost bytes, not a hash bucket. Distinct routes,
 * so no two share one result.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\RouteSelectorMatchIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

$routes = 24;
$items = 300;
$arms = array();
for ($i = 0; $i < 40; ++$i) $arms[] = "li.item:not(.absent-$i)";
$documents = array();
for ($route = 0; $route < $routes; ++$route) {
    $body = str_repeat('<b></b>', $route + 1);
    for ($i = 0; $i < $items; ++$i) $body .= '<li class="item"><a>x</a></li>';
    $documents["route-$route"] = HtmlSerialization::parseDocument('<html><body>' . $body . '</body></html>');
}
$index = new RouteSelectorMatchIndex($documents);
$read = static function (array $arms) use ($index, $documents): array {
    $results = array();
    foreach (array_keys($documents) as $owner) {
        foreach ($arms as $arm) $results[$owner][$arm] = $index->matchedElements($arm, $owner);
    }
    return $results;
};
// Warm the per-element caches, so only kept matches grow the heap below.
$read(array('li.item:not(.warm)'));

gc_collect_cycles();
$before = memory_get_usage();
foreach (array_keys($documents) as $owner) {
    foreach ($arms as $arm) $index->matchedElements($arm, $owner);
}
gc_collect_cycles();
$perMatch = (memory_get_usage() - $before) / ($routes * $items * count($arms));

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};
// Repeated and interleaved reads return the first read's sets, in order.
$probe = array('li.item', 'li.item::before', 'li.absent', 'li:unknown-state(');
$first = $read($probe);
foreach ($probe as $arm) {
    foreach (array_keys($documents) as $owner) {
        if ($first[$owner][$arm] !== $index->matchedElements($arm, $owner)) $fail("Kept matches of $arm changed on $owner");
    }
}
// html, body and the route's own <b> elements precede the first item.
$expected = array();
for ($i = 0; $i < $items; ++$i) $expected[] = 2 + 3 + 2 * $i;
if ($expected !== array_keys($first['route-2']['li.item'])) $fail('Matched ordinals are wrong');
if (array_map(static fn (int $ordinal): string => $ordinal . '::before', $expected) !== array_keys($first['route-2']['li.item::before'])) $fail('Pseudo-element keys are wrong');
if (array() !== $first['route-2']['li.absent']) $fail('An absent class must match nothing');
if (null !== $first['route-2']['li:unknown-state(']) $fail('An unsupported arm must stay unknown');

printf("%.1f bytes per kept match\n", $perMatch);
if ($perMatch > 16) $fail('Kept matches cost more than 16 bytes each');
