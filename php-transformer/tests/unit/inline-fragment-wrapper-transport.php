<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Wrappers around inline-only text have a native form: nested Groups that save
// every tag, id and class, around one editable paragraph per inline run.
// Each row lists the wrappers as tag, id and class, then the paragraph texts.
$cases = array(
    'div chain around sibling runs' => array(
        '<div class="band"><div class="track"><span class="item">First</span><span class="item">Second</span></div></div>',
        array(array('div', '', 'band'), array('div', '', 'track')),
        array('First', 'Second'),
    ),
    'painted frame around a flex column' => array(
        '<style>.frame{position:relative;height:430px;padding:12px;background:#c99fa1}.inner{height:100%;display:flex;flex-direction:column;align-items:center;color:#fffcfa}</style><div class="frame" id="card"><div class="inner"><span>Initials</span><span>Caption</span></div></div>',
        array(array('div', 'card', 'frame'), array('div', '', 'inner')),
        array('Initials', 'Caption'),
    ),
    'region around a flex row with one run' => array(
        '<style>.row{display:flex}</style><section id="intro"><div class="row"><span>Only</span></div></section>',
        array(array('section', 'intro', ''), array('div', '', 'row')),
        array('Only'),
    ),
    'region around a flex row with sibling runs' => array(
        '<style>.row{display:flex}</style><section id="intro"><div class="row"><span>First</span><span>Second</span></div></section>',
        array(array('section', 'intro', ''), array('div', '', 'row')),
        array('First', 'Second'),
    ),
    'navigation box between containers' => array(
        '<style>.bar{padding:12px}.links{padding:3px}.row{display:flex}</style><div class="bar"><nav class="links"><div class="row"><span>First</span><span>Second</span></div></nav></div>',
        array(array('div', '', 'bar'), array('nav', '', 'links'), array('div', '', 'row')),
        array('First', 'Second'),
    ),
);
foreach ($cases as $name => [$html, $wrappers, $texts]) {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $blocks = $result['blocks'];
    foreach ($wrappers as [$tag, $id, $class]) {
        $group = $blocks[0] ?? array();
        $opening = (string) ($group['innerContent'][0] ?? '');
        if (1 !== count($blocks)
            || 'core/group' !== ($group['blockName'] ?? '')
            || $tag !== ($group['attrs']['tagName'] ?? 'div')
            || $id !== ($group['attrs']['anchor'] ?? '')
            || ('' !== $class && ! in_array($class, explode(' ', (string) ($group['attrs']['className'] ?? '')), true))
            || ! str_starts_with($opening, '<' . $tag . ' ')
            || ('' !== $id && ! str_contains($opening, ' id="' . $id . '"'))
            || ('' !== $class && 1 !== preg_match('/ class="(?:[^"]* )?' . $class . '[ "]/', $opening))) {
            throw new RuntimeException($name . ': wrapper ' . $tag . ' must stay a native Group with its id and class, got ' . ($group['blockName'] ?? 'nothing') . '.');
        }
        $blocks = $group['innerBlocks'];
    }
    if (array_fill(0, count($texts), 'core/paragraph') !== array_column($blocks, 'blockName')
        || $texts !== array_map(static fn (array $block): string => strip_tags((string) ($block['attrs']['content'] ?? '')), $blocks)) {
        throw new RuntimeException($name . ': every inline run must stay a separate editable paragraph.');
    }
    if (str_contains($result['serialized_blocks'], 'layout-shell')) {
        throw new RuntimeException($name . ': no generated shell may remain.');
    }
}
echo "Inline fragment wrapper transport passed\n";
