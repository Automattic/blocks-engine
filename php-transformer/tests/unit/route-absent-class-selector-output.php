<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AbsentCarrierSelectors;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AbsentClasses;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;

// Reading a shared sheet once for all its routes (issue #9620) must not
// change one byte of any route's copy. expected.json was recorded from the
// code before that change; BLOCKS_ENGINE_RECORD_ROUTE_COPIES=1 rewrites it.
$fixtures = dirname(__DIR__) . '/fixtures/route-stylesheet-copies/';
$record = '1' === getenv('BLOCKS_ENGINE_RECORD_ROUTE_COPIES');
$selectors = explode("\n", rtrim((string) file_get_contents($fixtures . 'selectors.css'), "\n"));
$spelling = (new ReflectionClassConstant(RouteStylesheetDeliveries::class, 'CLASS_SPELLING'))->getValue();
$actual = array('selectors' => array(), 'routes' => array());

// Each selector alone, under several absent sets, with and without compact
// guards. A predicate and the memoized readings the route copies share
// across sets must both give what the predicate gave before.
$sets = array('x', 'y', 'q', 'x y', 'x q', 'x y z', 'foo', 'xy', 'x-y', 'md\\:x', 'w-1\\/2 a\\(b', 'x y q r s foo', 'missing');
foreach (array('compact' => true, 'plain' => false) as $mode => $compact) {
    $readings = $record ? null : new AbsentClasses($spelling, !$compact);
    // Twice, so the second pass reads only what the first remembered.
    foreach ($record ? $sets : array_merge($sets, $sets) as $names) {
        $set = array_fill_keys(explode(' ', $names), true);
        $predicate = static function (string $text) use ($set, $compact, $spelling): bool {
            if (!$compact) $text = CssSyntaxScanner::withoutComments($text);
            return preg_match_all($spelling, $text, $found) > 0 && array() !== array_intersect_key(array_flip($found[1]), $set);
        };
        $changed = array();
        foreach ($selectors as $line => $selector) {
            $rule = $selector . '{color:red}';
            $output = AbsentCarrierSelectors::withoutArmsRequiring($rule, $predicate, $compact);
            if (null !== $readings && $output !== AbsentCarrierSelectors::withoutArmsRequiring($rule, $readings->select($set), $compact)) {
                throw new RuntimeException("Shared readings changed the {$mode} output of {$selector} without {$names}");
            }
            // Only what a set changes is recorded; a missing line is unchanged.
            if ($output !== $rule) $changed[(string) ($line + 1)] = $output;
        }
        $actual['selectors'][$mode][$names] = $changed;
    }
}

// The copies several routes with different absent sets are delivered of one
// sheet holding every closed selector, with rules only one route needs so
// that each route's copy is worth writing and none is shared.
$css = '@import url("base.css");';
foreach ($selectors as $index => $selector) {
    if ('.p:is(.q,.x' !== $selector) $css .= $selector . '{--rule:' . $index . '}' . ($index % 9 ? '' : '@media (min-width:40em){' . $selector . '{--wide:' . $index . '}}');
}
$carried = array('a' => 'x p r', 'b' => 'y q r foo', 'c' => 'z s xy md:x', 'd' => 'p q r s t u', 'e' => 'x y z x-y w-1/2');
foreach (array_keys($carried) as $route) {
    for ($i = 0; $i < 120; ++$i) $css .= '.own-' . $route . '-' . $i . ':is(.nav,.p:not(:where(.x,.own-' . $route . '-0))){inset:' . $i . 'px;border:1px solid #c9a24d}';
    $css .= ':root.be-r.be-r-' . $route . '1 .p:is(.x,.q),:root:not(.be-r-' . $route . '1) .q{--route:' . $route . '}';
    $css .= '.be-m-000000000' . $route . '/*c*/ .p:is(.q,.be-m-000000000' . $route . '){--compiled:' . $route . '}';
}
$documents = array();
foreach ($carried as $route => $classes) {
    $markup = '<!-- wp:group {"className":"' . $classes . '"} --><div class="wp-block-group ' . $classes . '"></div><!-- /wp:group --><p class="be-m-000000000' . $route . '">x</p>';
    foreach (explode(' ', $classes) as $class) $markup .= '<p class="' . $class . '">x</p>';
    for ($i = 0; $i < 120; ++$i) $markup .= '<p class="own-' . $route . '-' . $i . '">x</p>';
    $source = $route . '/index.html';
    $documents[$source] = array(
        'source_path' => $source,
        'slug' => $route,
        'post_type' => 'page',
        'route' => array('path' => '/' . $route . '/'),
        'reconciliation_identity' => 'page:' . $source,
        'canonical_block_markup' => $markup,
        'document_metadata' => array('root_attributes' => array('class' => 'be-r be-r-' . $route . '1')),
    );
}
$assets = array(array(
    'kind' => 'css',
    'source_path' => 'assets/app.css',
    'target_path' => 'assets/website/assets/app.css',
    'path' => 'assets/website/assets/app.css',
    'content' => $css,
    'stylesheet_instances' => array_map(static fn(string $source): array => array('source_path' => $source), array_keys($documents)),
));
// Records name a class both raw and escaped: neither is reliable anywhere.
$records = '{"a":"u","b":"\u0074 &quot;s&quot;"}';
$delivered = array_column(RouteStylesheetDeliveries::specialize($assets, $documents, '<p class="nav">x</p>' . $records, array(), $records), null, 'target_path');
foreach ($delivered['assets/website/assets/app.css'][RouteStylesheetDeliveries::FIELD] ?? array() as $source => $target) $actual['routes'][$source] = str_replace('}', "}\n", $delivered[$target]['content']);
if (5 !== count(array_unique($actual['routes']))) throw new RuntimeException('Every route is delivered its own copy');

if ($record) {
    file_put_contents($fixtures . 'expected.json', json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    echo "Recorded route copies\n";
    return;
}
$expected = json_decode((string) file_get_contents($fixtures . 'expected.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($expected['selectors'] as $mode => $bySet) {
    foreach ($bySet as $names => $changed) {
        if ($changed !== $actual['selectors'][$mode][$names]) throw new RuntimeException("The {$mode} output without {$names} changed: " . json_encode(array_diff_assoc($actual['selectors'][$mode][$names], $changed) + array_diff_assoc($changed, $actual['selectors'][$mode][$names])));
    }
}
foreach ($expected['routes'] as $source => $content) {
    if ($content !== $actual['routes'][$source]) throw new RuntimeException('The copy delivered to ' . $source . ' changed');
}
if ($expected !== $actual) throw new RuntimeException('Recorded cases are missing');
echo "Route absent class selector output passed\n";
