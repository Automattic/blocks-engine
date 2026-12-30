<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DeclarationAddressedClasses;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// A shared footer's metadata item has the same author rules on every route.
// An editor restatement compacts every selector that hides an element on the
// route into one `:is()` list, and each route hides different elements, so
// the item's marker sits beside different sibling selectors on each route.
// The item matches through its own alternative either way: only the list's
// weight can change its rule. Routes whose siblings weigh the same must give
// the item one address (one footer part, one class), and a sibling that
// raises the list's weight must not. A sibling the matcher cannot evaluate
// (`:fullscreen`) still has a weight.
$address = static function (string $marker, string $siblings): string {
    $own = ':where(.' . $marker . '):not(.be-c-0)';
    $author = $own . '{display:none;opacity:.7}' . $own . ':not(.be-c-0):after{content:" ·"}';
    $editor = ':root .editor-styles-wrapper .wp-block-group:has(>figure.wp-block-image):is(' . $own . ',' . $siblings . '){display:block!important}';
    $replacements = (new DeclarationAddressedClasses())->replacements(array(
        array('stylesheet_placement' => 'author', 'stylesheet_target' => 'both', 'content' => $author),
        array('stylesheet_placement' => 'after-author', 'stylesheet_target' => 'editor', 'content' => $editor),
    ));
    return $replacements[$marker] ?? throw new RuntimeException('The marker gets an address: ' . $marker);
};

$first = $address('blocks-engine-semantic-aaaaaaaaaaaa-0', '#sample-stamp.sample-grid,.sample-list :is(.sample-cats,.sample-date),:where(.blocks-engine-attribute-111111111111-0):not(.be-c-0)');
$second = $address('blocks-engine-semantic-bbbbbbbbbbbb-0', '#sample-stamp.sample-grid,.sample-grid :is(.sample-author,.sample-date),.sample-card .sample-tag,.sample-player:fullscreen .sample-icon,:where(.blocks-engine-attribute-222222222222-0):not(.be-c-0)');
$heavier = $address('blocks-engine-semantic-cccccccccccc-0', '#sample-stamp #sample-banner.sample-grid,.sample-list :is(.sample-cats,.sample-date)');
$unlisted = $address('blocks-engine-semantic-dddddddddddd-0', '.sample-list .sample-cats');
$assert($first === $second, 'Sibling selectors of the same weight do not enter the marker address: ' . $first . ' / ' . $second);
$assert($first !== $heavier, 'A sibling that raises the list weight changes the marker address.');
$assert($first !== $unlisted, 'Without its heavier siblings the list weighs less, so the address changes.');
$fullscreen = $address('blocks-engine-semantic-eeeeeeeeeeee-0', '.sample-player:fullscreen .sample-icon');
$threeClasses = $address('blocks-engine-semantic-ffffffffffff-0', '.sample-player.is-fullscreen .sample-icon');
$assert($fullscreen === $threeClasses && $fullscreen !== $unlisted, 'An unsupported bare pseudo-class contributes the same weight as a class.');
$twoStates = $address('blocks-engine-semantic-999999999999-0', '.sample-player:hover:focus');
$assert($twoStates === $threeClasses, 'Each consecutive pseudo-class contributes its own weight.');
fwrite(STDOUT, "declaration-address-list-sibling-weight contract passed\n");
