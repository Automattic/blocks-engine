<?php
/**
 * The selector pruner knows the evidence by its words: names, element types in
 * any case, and the beginnings a script completes.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner;

$failures = 0;
$pruner = new UnreachableSelectorPruner(array(
    '<html><body><SECTION class="card 12-col _x"><h2 title="a">T</h2></SECTION></body></html>',
    'el.className = "tab-" + n; x = `9_pane_${i}`; y = "-"; make("custom-box");',
), true);
foreach ( array(
    '.card' => true, '.12-col' => true, '._x' => true, '.absent' => false, '.car' => false,
    'section .card' => true, 'h2.card' => true, 'h3.card' => false, 'custom-box' => true, 'box' => false,
    '.tab-7' => true, '.pane_2' => true, '.ab-7' => false, '.pane' => false, '.h2' => false,
) as $selector => $reachable ) {
    if ( $reachable !== $pruner->reachable($selector) ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $selector . ' should be ' . ( $reachable ? 'reachable' : 'unreachable' ) . "\n");
    }
}
if ( $failures > 0 ) {
    exit(1);
}
echo "selector evidence words ok\n";
