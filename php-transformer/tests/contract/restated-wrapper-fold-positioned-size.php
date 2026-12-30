<?php
declare(strict_types=1);

/**
 * A wrapper that only places and sizes a child filling it folds: a relative
 * position with its offsets, and a width or height the child takes as
 * `100%`, move onto the child.
 *
 * - The child ends up with the wrapper's size: its own `100%` is excluded.
 * - A child that is placed, sized or spaced by a rule of its own, at any
 *   width, and one the browser sizes itself, keep the wrapper.
 * - Wrappers told apart only by an attribute value keep separate rules.
 * - The wrapper's zero-padding class does not erase the child's padding.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfps_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-positioned-size: {$message}\n");
        exit(1);
    }
}

/** @return array{markup: string, css: string} */
$compile = static function (string $body, string $css, array $nodes): array {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main data-blocks-engine-node-id="m"><p>Intro</p>' . $body . '<p>Outro</p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes + array('m' => array('box' => array(0, 0, 1440, 900)))),
    )))->toArray();
    return array('markup' => (string) $result['serialized_blocks'], 'css' => implode("\n", array_column($result['assets'] ?? array(), 'content')));
};
$pair = static fn (string $id, string $attrs = '', string $name = ''): string => '<div class="slot' . $name . '" data-blocks-engine-node-id="w' . $id . '"' . $attrs . '><div class="fill" data-blocks-engine-node-id="c' . $id . '"' . $attrs . '>'
    . '<p data-blocks-engine-node-id="a' . $id . '">One ' . $id . '</p><p data-blocks-engine-node-id="b' . $id . '">Two ' . $id . '</p></div></div>';
$nodes = static function (string $id, int $width, array $wrapper = array(), array $child = array()): array {
    $box = array(20, 120, $width, 200);
    return array(
        'w' . $id => array('box' => $box, 'styles' => $wrapper + array('width' => $width . 'px', 'height' => '200px')),
        'c' . $id => array('box' => $box, 'styles' => $child + array('width' => $width . 'px', 'height' => '200px')),
        'a' . $id => array(),
        'b' . $id => array(),
    );
};
$kept = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\bslot\b)(?![^"]*\bfill\b)[^"]*"/', $markup);
$folded = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\bslot\b)(?=[^"]*\bfill\b)[^"]*"/', $markup) && ! $kept($markup);

$offset = array('position' => 'relative', 'left' => '20px', 'right' => '-20px', 'top' => '0px', 'bottom' => '0px');
$place = '.slot{position:relative;left:20px}';
$size = '.slot{width:300px}.fill{width:100%}';
foreach (array(
    'offset' => array($place, $offset, array(), true),
    'size' => array($size, array(), array(), true),
    'offset and size' => array($place . $size, $offset, array(), true),
    'offset and size of a grid' => array($place . $size . '.fill{display:grid}', $offset, array('display' => 'grid'), true),
    'child placed on phones' => array($place . '@media(max-width:300px){.fill{position:absolute}}', $offset, array(), false),
    'child offset on phones' => array($place . '@media(max-width:300px){.fill{left:4px}}', $offset, array(), false),
    'child sized on phones' => array($size . '@media(max-width:300px){.fill{width:80px}}', array(), array(), false),
    'child spaced on phones' => array($size . '@media(max-width:300px){.fill{margin-left:8px}}', array(), array(), false),
    'child inline on phones' => array($size . '@media(max-width:300px){.fill{display:inline-block}}', array(), array(), false),
    'child with a ratio' => array($size . '.fill{aspect-ratio:2}', array(), array(), false),
) as $case => [$css, $wrapper, $child, $expectFold]) {
    $markup = $compile($pair('1'), $css, $nodes('1', 300, $wrapper, $child))['markup'];
    rwfps_assert($expectFold ? $folded($markup) : $kept($markup), "{$case} should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}

// The child's `100%` spares the folded element, so the wrapper's size applies.
$sized = $compile($pair('1'), $size, $nodes('1', 300));
rwfps_assert(1 === preg_match('/\.fill[^{},]*:not\(\.(blocks-engine-attribute-[\w-]+)\)[^{}]*\{width:100%\}/', $sized['css'], $spared)
    && 1 === preg_match('/class="[^"]*\bslot\b[^"]*\b' . $spared[1] . '\b/', $sized['markup']), 'the child size should spare the folded child: ' . $sized['css']);

// Two wrappers of one class, sized by an attribute value their children also
// have, keep their own size.
$two = $compile(
    $pair('1', ' data-size="small"') . $pair('2', ' data-size="large"'),
    '.slot[data-size="small"]{width:300px}.slot[data-size="large"]{width:500px}.fill{width:100%}',
    $nodes('1', 300) + $nodes('2', 500)
);
rwfps_assert($folded($two['markup']), 'both sized wrappers should fold: ' . $two['markup']);
preg_match_all('/<div[^>]*class="([^"]*\bslot\b[^"]*)"/', $two['markup'], $lists);
rwfps_assert(2 === count($lists[1]), 'both folded children should remain: ' . $two['markup']);
foreach (array(300, 500) as $index => $width) {
    rwfps_assert(1 === preg_match('/([^{}]*)\{width:' . $width . 'px\}/', $two['css'], $rule), "the {$width}px rule should remain: " . $two['css']);
    preg_match_all('/blocks-engine-attribute-[\w-]+/', $rule[1], $named);
    rwfps_assert(array() !== array_intersect($named[0], explode(' ', $lists[1][$index])) && array() === array_intersect($named[0], explode(' ', $lists[1][1 - $index])), "the {$width}px rule should name only its own child: {$rule[0]} " . $two['markup']);
}

// `*{padding:0}` zeroes the wrapper, not the child that has padding.
$padded = $compile($pair('1', '', ' image'), '*{margin:0;padding:0}.slot{position:relative;left:20px;opacity:.9}.slot .fill{padding:0 0 30px}', $nodes('1', 300, $offset + array('opacity' => '0.9'), array('padding-bottom' => '30px')))['markup'];
rwfps_assert($folded($padded), 'the padded child should fold: ' . $padded);
rwfps_assert(1 === preg_match('/<div[^>]*\bfill\b[^>]*>/', $padded, $tag) && ! str_contains($tag[0], 'blocks-engine-zero-core-group-padding'), 'the wrapper zero padding should not reach the padded child: ' . $padded);

echo "restated-wrapper-fold-positioned-size: ok\n";
