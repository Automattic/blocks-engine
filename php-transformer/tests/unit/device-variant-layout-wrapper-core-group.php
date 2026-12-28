<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

/**
 * A folded device variant's author layout wrapper is a Core Group: the Group
 * carries the variant's device tag itself (core block visibility), so a
 * device tag plus an attribute no script reads is not script state that
 * needs a generated layout shell. Turning those wrappers into Groups must not
 * cost new shells below them either: a chain folds for the depth budget only
 * when its siblings can come within that budget too.
 */

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$runtime = new Runtime();
/** @return list<array<string, mixed>> Every block in `$blocks`, depth first. */
$flatten = static function (array $blocks) use (&$flatten): array {
    $all = array();
    foreach ($blocks as $block) {
        $all[] = $block;
        array_push($all, ...$flatten($block['innerBlocks'] ?? array()));
    }
    return $all;
};

// Desktop and mobile copies of one grid, as a device-folded capture ships them.
$source = '<style>.projects{display:grid;grid-template-columns:1fr 1fr;gap:16px}.project{padding:8px}</style>'
    . '<main><h1>Projects</h1>'
    . '<div class="projects" data-blocks-engine-capture-device-hide="mobile" data-hook="project-grid"><div class="project"><p>Desktop one</p></div><div class="project"><p>Desktop two</p></div></div>'
    . '<div class="projects" data-blocks-engine-capture-device-only="mobile" data-hook="project-grid"><div class="project"><p>Mobile one</p></div><div class="project"><p>Mobile two</p></div></div>'
    . '</main>';
$markup = (new HtmlTransformer())->transform($source)->toArray()['serialized_blocks'];
$assert(! str_contains($markup, 'layout-shell'), 'device variant grids are not generated layout shells. Got: ' . $markup);
$parsed = $runtime->parseBlocks($markup);
$grids = array_values(array_filter($flatten($parsed), static fn (array $block): bool => 'core/group' === ($block['blockName'] ?? null) && str_contains((string) ($block['attrs']['className'] ?? ''), 'projects')));
$assert(2 === count($grids), 'both device variant grids are Core Groups');
$assert(array('mobile' => false) === ($grids[0]['attrs']['metadata']['blockVisibility']['viewport'] ?? null), 'the desktop grid is hidden on mobile through core block visibility');
$assert(array('tablet' => false, 'desktop' => false) === ($grids[1]['attrs']['metadata']['blockVisibility']['viewport'] ?? null), 'the mobile grid is shown on mobile only through core block visibility');
$assert(str_contains(json_encode($grids[0]['innerBlocks']), 'Desktop two') && str_contains(json_encode($grids[1]['innerBlocks']), 'Mobile two'), 'each grid keeps its own items');
$assert('pass' === (new BlockValidityValidator())->validateBlocks($parsed)['status'], 'device variant grids: valid blocks');

// Cards one level past the depth budget. The first card's own paint keeps it
// a Group, so its branch stays at that depth whatever happens to the others:
// folding the other cards' card > body chains into shells lowers nothing.
$card = static fn (string $title, string $extra = ''): string => '<div class="card"' . $extra . '><div class="card-body"><p>' . $title . '</p><p>Details</p></div></div>';
$deep = static function (string $first) use ($card): string {
    $html = '<div class="cards">' . $card('First', $first) . $card('Second') . $card('Third') . '</div>';
    for ($level = 17; $level >= 1; --$level) $html = '<div class="level-' . $level . '"><p>Level ' . $level . '</p>' . $html . '</div>';
    return '<main>' . $html . '</main>';
};
$result = (new HtmlTransformer())->transform($deep(' style="background-color:#eeeeee"'))->toArray();
$markup = $result['serialized_blocks'];
$assert(! str_contains($markup, 'layout-shell'), 'cards whose sibling stays over the depth budget keep native Groups. Got: ' . $markup);
$cards = array_values(array_filter($flatten($runtime->parseBlocks($markup)), static fn (array $block): bool => 'core/group' === ($block['blockName'] ?? null) && 'card' === ($block['attrs']['className'] ?? null)));
$assert(3 === count($cards), 'every card stays a Core Group');
$assert('pass' === (new BlockValidityValidator())->validateBlocks($runtime->parseBlocks($markup))['status'], 'deep cards: valid blocks');

// When every card can fold, folding brings the branch within the budget, so
// the cards still fold.
$result = (new HtmlTransformer())->transform($deep(''))->toArray();
$assert(3 === substr_count($result['serialized_blocks'], '<!-- wp:custom/layout-shell '), 'foldable cards still fold to meet the depth budget');
$assert(20 === ($result['source_reports']['editability_report']['metrics']['max_nesting_depth'] ?? null), 'folded cards are within the depth budget');
// A folded modal is not necessarily empty just because it starts closed.
// Keep its editable children and restore its source box on the front end.
$source = '<style data-blocks-engine-capture-device-visibility="">html:not([data-blocks-engine-capture-selected-document="mobile"]) [data-blocks-engine-capture-device-only="mobile"]{display:none!important}</style>'
    . '<main><div id="pickup-panel" class="pickup-panel" role="dialog" aria-modal="true" tabindex="-1" data-panel-state="closed" data-blocks-engine-capture-device-only="mobile">'
    . '<nav><a href="/bread/">Order bread</a></nav></div></main>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = $result['serialized_blocks'];
$parsed = $runtime->parseBlocks($markup);
$dialogs = array_values(array_filter($flatten($parsed), static fn (array $block): bool => 'pickup-panel' === ($block['attrs']['metadata']['blocksEngineControlBox']['id'] ?? null)));
$assert(! str_contains($markup, 'layout-shell') && 1 === count($dialogs) && 'core/group' === $dialogs[0]['blockName'], 'a device variant dialog is one Core Group');
$box = $dialogs[0]['attrs']['metadata']['blocksEngineControlBox'];
$assert('dialog' === $box['role'] && 'true' === $box['aria-modal'] && '-1' === $box['tabindex'] && 'closed' === $box['data-panel-state'], 'the published box keeps dialog semantics, focus and state hooks');
$assert('mobile' === $box['data-blocks-engine-capture-device-only'] && str_contains($dialogs[0]['attrs']['className'], 'blocks-engine-device-only-mobile'), 'the dialog keeps both its source device hook and the native device visibility class');
$css = implode("\n", array_column($result['assets'], 'content'));
$assert(1 === preg_match('/html:not\(\[data-blocks-engine-capture-selected-document(?:="mobile")?\]\) \.blocks-engine-device-only-mobile[^{}]*\{display:none!important\}/', $css), 'the selected-document rule still hides the dialog outside its device profile');
$assert(str_contains(json_encode($dialogs[0]['innerBlocks']), 'Order bread'), 'the dialog keeps its content');
$assert('pass' === (new BlockValidityValidator())->validateBlocks($parsed)['status'], 'device variant dialog: valid blocks');

echo "Device variant layout wrapper core group passed.\n";
