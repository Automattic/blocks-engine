<?php
declare(strict_types=1);

/** What reading shared text costs, counted where the route copies read it. */
final class RouteCopyWork
{
    public static int $scannedBytes = 0;
    public static int $openedArguments = 0;
    public static int $parsedSelectors = 0;

    /** @return array{int,int,int} */
    public static function take(): array
    {
        $work = array(self::$scannedBytes, self::$openedArguments, self::$parsedSelectors);
        self::$scannedBytes = self::$openedArguments = self::$parsedSelectors = 0;
        return $work;
    }
}

// Unqualified calls in these namespaces resolve here, so the production code
// is counted as it is, without a counter of its own.
eval(<<<'PHP'
namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan {
    function preg_match_all(string $pattern, string $subject, &$matches = null, int $flags = 0, int $offset = 0) {
        \RouteCopyWork::$scannedBytes += \strlen($subject);
        return \preg_match_all($pattern, $subject, $matches, $flags, $offset);
    }
    function preg_split(string $pattern, string $subject, int $limit = -1, int $flags = 0) {
        \RouteCopyWork::$scannedBytes += \strlen($subject);
        return \preg_split($pattern, $subject, $limit, $flags);
    }
    function str_contains(string $haystack, string $needle): bool {
        // The shipped scripts' text, not a selector or a route's own copy.
        if (\str_starts_with($haystack, "\nexport function noop")) \RouteCopyWork::$scannedBytes += \strlen($haystack);
        return \str_contains($haystack, $needle);
    }
    function preg_match(string $pattern, string $subject, &$matches = null, int $flags = 0, int $offset = 0) {
        $found = \preg_match($pattern, $subject, $matches, $flags, $offset);
        if ($found && '/\G:{1,2}([\w-]+)\(/A' === $pattern) ++\RouteCopyWork::$openedArguments;
        return $found;
    }
}
namespace Automattic\BlocksEngine\PhpTransformer\Css {
    function preg_match(string $pattern, string $subject, &$matches = null, int $flags = 0, int $offset = 0) {
        if ('//u' === $pattern) ++\RouteCopyWork::$parsedSelectors;
        return \preg_match($pattern, $subject, $matches, $flags, $offset);
    }
}
PHP);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AbsentCarrierSelectors;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AbsentClasses;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;

// One sheet, one set of records and one script serve every route, and each
// route lacks what only the others carry. Reading that shared text must cost
// the same however many routes there are (issue #9620: 20 of the 29 minutes
// a 220-page import took to compose), so an added route adds only its own.
$routes = 48;
$css = '';
for ($i = 0; $i < 300; ++$i) {
    $list = array();
    for ($k = 0; $k < 20; ++$k) $list[] = '.menu-item-' . $k . ':where(.shared-' . ($i + $k) . ',.shared-' . $k . ' h' . ($k % 6 + 1) . ')';
    $css .= '.shared-' . $i . ':is(' . implode(',', $list) . '):not(:where(.shared-0,.shared-1)) p,.own-' . ($i % $routes) . '-' . $i . ' .shared-' . $i . '{padding:' . $i . 'px;border:1px solid #c9a24d;letter-spacing:.1em}';
}
$shared = '';
for ($i = 0; $i < 320; ++$i) $shared .= '<p class="shared-' . $i . '">x</p>';
$records = "\n" . json_encode(array_fill(0, 4000, array('title' => 'Record & more', 'path' => '/a/b/c')));
$script = str_repeat("export function noop() { return document.body.dataset.value; }\n", 2000);
$work = array();
foreach (array(6, $routes) as $count) {
    $documents = array();
    for ($r = 0; $r < $count; ++$r) {
        $source = 'page-' . $r . '/index.html';
        $markup = '';
        for ($i = $r; $i < 300; $i += $routes) $markup .= '<p class="own-' . $r . '-' . $i . '">x</p>';
        $documents[$source] = array(
            'source_path' => $source,
            'slug' => 'page-' . $r,
            'post_type' => 'page',
            'route' => array('path' => '/page-' . $r . '/'),
            'reconciliation_identity' => 'page:' . $source,
            'canonical_block_markup' => $markup,
            'document_metadata' => array('root_attributes' => array()),
        );
    }
    $assets = array(
        array('kind' => 'css', 'source_path' => 'app.css', 'target_path' => 'assets/app.css', 'path' => 'assets/app.css', 'content' => $css, 'stylesheet_instances' => array_map(static fn(string $source): array => array('source_path' => $source), array_keys($documents))),
        array('kind' => 'js', 'source_path' => 'app.js', 'target_path' => 'assets/app.js', 'path' => 'assets/app.js', 'content' => $script),
    );
    RouteCopyWork::take();
    $delivered = (new CssRuleTreeCache())->run(static fn(): array => RouteStylesheetDeliveries::specialize($assets, $documents, $shared . $records, array(), $records));
    if (count($delivered[0][RouteStylesheetDeliveries::FIELD] ?? array()) !== $count) throw new RuntimeException('Every route is delivered a copy');
    $work[$count] = RouteCopyWork::take();
    unset($delivered, $documents);
}
$added = array_map(static fn(int $few, int $many): float => ($many - $few) / ($routes - 6), $work[6], $work[$routes]);
$report = json_encode(array('work' => $work, 'per_added_route' => $added, 'sheet_bytes' => strlen($css), 'records_bytes' => strlen($records)));
if ($added[0] > strlen($css) / 20) throw new RuntimeException('An added route reads the shared text again: ' . $report);
if ($added[1] > 300 / 20) throw new RuntimeException('An added route opens selector arguments naming none of its absent classes: ' . $report);

// A list that loses an alternative is weighed against what is left. More
// distinct alternatives than the shared parse cache holds are still weighed
// once, whichever route drops one.
$css = '';
for ($i = 0; $i < 300; ++$i) {
    $list = array();
    for ($k = 0; $k < 40; ++$k) $list[] = '.item-' . $i . '-' . $k;
    $css .= '.list:is(' . implode(',', $list) . ',.gone-' . ($i % 3) . '){--row:' . $i . '}';
}
$prune = static function (int $count) use ($css): array {
    RouteCopyWork::take();
    $readings = new AbsentClasses('/\.([\w-]+)/', false);
    for ($route = 0; $route < $count; ++$route) AbsentCarrierSelectors::withoutArmsRequiring($css, $readings->select(array('gone-0' => true, 'gone-1' => true, 'gone-2' => true, 'route-' . $route => true)), true);
    return RouteCopyWork::take();
};
$once = $prune(1);
$often = $prune(8);
if ($often[2] > $once[2] * 1.1 || $once[2] < 12000) throw new RuntimeException('Alternatives are weighed again for every route: ' . json_encode(array($once, $often)));

// The readings are bounded: a sheet past the budget is still pruned, and
// what is held (with the last sheet's own class names) stays near it.
$huge = '';
for ($i = 0; $i < 12000; ++$i) $huge .= '.a-' . $i . ':is(.b-' . $i . ',.gone){--row:' . $i . '}';
$readings = new AbsentClasses('/\.([\w-]+)/', false);
$before = memory_get_usage();
$pruned = AbsentCarrierSelectors::withoutArmsRequiring($huge, $readings->select(array('gone' => true)), true);
$held = memory_get_usage() - $before - strlen($pruned);
if (str_replace(',.gone', '', $huge) !== $pruned) throw new RuntimeException('Pruning past the budget changed the output');
if ($held > 32 * 1048576) throw new RuntimeException('Selector readings hold ' . $held . ' bytes');
echo 'Route stylesheet copies scaling passed: ' . $report . ' weighed ' . json_encode(array($once[2], $often[2])) . ' held ' . $held . "\n";
