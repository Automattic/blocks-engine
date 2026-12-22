<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedControlRouteGates;

$first = ':root:not(.be-r-12345678,.be-r-abcdef01)';
$second = ':root:not(.be-r-abcdef01)';
$sequence = static fn(string $root): string => ":where($root) .action{color:red}:where($root) .action:hover{color:blue}";
$barrier = '.action{color:green}';
$different = ":where($second) .action{color:green}";
$css = $sequence($first) . $sequence($second) . $barrier . $sequence($first) . $different;
$expected = $sequence("$first,$second") . $barrier . $sequence($first) . $different;
if (SharedControlRouteGates::fold($css) !== $expected) {
    throw new RuntimeException('Only adjacent identical sequences can share their alternative root conditions.');
}
