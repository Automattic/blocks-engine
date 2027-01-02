<?php
/**
 * Judging which custom properties a site reads needs its stylesheets without
 * their unreachable arms, and so does pruning them. Each sheet is worked out
 * once, and a page's own evidence and sheets change no other page's answer.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DeclarationAddressedClasses;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};

$site = '.here{color:red}.gone{color:blue}#absent{top:0}';
$pruner = new UnreachableSelectorPruner(array( '<!doctype html><html><body><p class="here">A</p></body></html>' ), true, array( $site ));
$assert('.here{color:red}#absent{top:0}' === $pruner->prune($site, true), 'absent ids can be kept: ' . $pruner->prune($site, true));
$assert('.here{color:red}' === $pruner->prune($site), 'and dropped from the same text: ' . $pruner->prune($site));
$own = '.here{top:1px}.gone{top:2px}';
$page = $pruner->forPageStylesheets(array( $own ));
$assert('.here{top:1px}' === $page->prune($own, true), 'a page prunes its own sheet: ' . $page->prune($own, true));
$assert('.here{color:red}#absent{top:0}' === $page->prune($site, true), 'and the shared one as before: ' . $page->prune($site, true));
$fragment = new UnreachableSelectorPruner(array( '<p class="here">A</p>' ), true);
$assert('table.here{top:0}' === $fragment->prune('table.here{top:0}'), 'a fragment does not prove that a type is absent');
$assert('' === $pruner->prune('table.here{top:0}'), 'a complete document does');

// The capture's own attributes start like the engine's identities.
$marker = 'blocks-engine-semantic-0123456789ab-3';
$scope = ':where([data-blocks-engine-capture-device-document="desktop"]) ';
$names = (new DeclarationAddressedClasses())->replacements(array( array( 'content' => $scope . '.plain{top:0}' . $scope . ':is(.' . $marker . ',.other){color:red}' . $scope . '.plain{left:0}' ) ));
$assert(array( $marker ) === array_keys($names), 'only the engine identity is addressed: ' . json_encode($names));
$alone = (new DeclarationAddressedClasses())->replacements(array( array( 'content' => $scope . ':is(.' . $marker . ',.other){color:red}' ) ));
$assert($names === $alone, 'rules without one do not change its name');

if ( $failures > 0 ) {
    exit(1);
}
echo "stylesheets pruned once ok\n";
