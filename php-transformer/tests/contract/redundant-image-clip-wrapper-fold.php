<?php
declare(strict_types=1);

/**
 * A design tool wraps each image in a clip, a transition carrier and a second
 * clip, all the same box, and lays an empty overlay its editor drew handles
 * on over the image. Only one of the boxes does anything:
 *
 * - the overlay paints nothing, lets every pointer through and lies in a
 *   parent that clips, so it emits no block and is no sibling of the image;
 * - a transition that names its properties lands on a child no rule sets them on;
 * - a clip a box below repeats on the same box lands on the child between them.
 *
 * Every signal that a box paints, catches a pointer, scrolls, places a
 * positioned box, or is named by a selector keeps it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (! $condition) $failures[] = $message;
};

$css = '.clip{width:100%;height:100%;position:relative;overflow:hidden}.tween{width:100%;height:100%;transition:transform .3s}'
    . '.trim{width:100%;height:100%;overflow:hidden}.crop{position:relative;width:120%}.crop img{display:block;width:100%}'
    . '.spot{height:300px}';
$over = static fn (string $pointer = 'pointer-events:none;', string $attributes = ''): string => '<div class="over"' . $attributes . ' style="position:absolute;top:0;left:0;' . $pointer . 'transform-origin:0 0;transform:scale(1);width:99.9%;height:100%" data-blocks-engine-node-id="o"></div>';
$page = static fn (?string $overlay = null, string $clip = '', string $carrier = '', string $extra = ''): string => '<html lang="en"><head><link rel="stylesheet" href="s.css"></head><body><main data-blocks-engine-node-id="m"><h1>Works</h1>'
    . '<div class="spot" data-blocks-engine-node-id="p"><div class="clip" data-blocks-engine-node-id="w"' . $clip . '><div class="tween" data-blocks-engine-node-id="f"' . $carrier . '><div class="trim" data-blocks-engine-node-id="k">'
    . '<div class="crop" data-blocks-engine-node-id="c"><img src="/a.jpg" alt="A tent" width="480" height="300" data-blocks-engine-node-id="i"></div>' . $extra . '</div></div>' . ($overlay ?? $over()) . '</div></div><p>After</p></main></body></html>';
$box = array(0, 100, 400, 300);
$hidden = array('overflow-x' => 'hidden', 'overflow-y' => 'hidden');
$zero = array('top' => '0px', 'right' => '0px', 'bottom' => '0px', 'left' => '0px');
$still = array('animation-name' => 'none', 'pointer-events' => 'auto', 'transition-property' => 'all');
$nodes = array(
    'm' => array('box' => array(0, 0, 400, 600), 'styles' => $still),
    'p' => array('box' => $box, 'styles' => $still),
    'w' => array('box' => $box, 'styles' => array('position' => 'relative') + $zero + $hidden + $still),
    'f' => array('box' => $box, 'styles' => array('transition-property' => 'transform') + $still),
    'k' => array('box' => $box, 'styles' => $hidden + $still),
    'c' => array('box' => array(0, 100, 480, 300), 'styles' => array('position' => 'relative') + $zero + $still),
    'i' => array('box' => array(0, 100, 480, 300), 'styles' => $still),
    'o' => array('box' => array(0, 100, 399.6, 300), 'styles' => array('position' => 'absolute', 'top' => '0px', 'left' => '0px', 'pointer-events' => 'none', 'transform' => 'matrix(1, 0, 0, 1, 0, 0)') + $still),
);
$with = static function (string $id, array $styles, ?array $only = null) use ($nodes): array {
    if (null === $only) $nodes[$id]['styles'] = $styles + $nodes[$id]['styles'];
    else $nodes[$id]['viewports'] = array('mobile' => array('styles' => $styles));
    return $nodes;
};
$compile = static function (string $html, string $css, ?array $nodes): string {
    $files = array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html), array('path' => 's.css', 'kind' => 'css', 'content' => $css));
    if (null !== $nodes) $files[] = box_tree_fixture_sidecar('index.html', $html, $nodes);
    return (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
};
/** Whether a group holds `$class` without `$other`: the box kept a block of its own. */
$own = static function (string $markup, string $class, string $other): bool {
    preg_match_all('/<div[^>]*class="([^"]*)"/', $markup, $matches);
    foreach ($matches[1] as $names) {
        $names = preg_split('/\s+/', $names);
        if (in_array($class, $names, true) && ! in_array($other, $names, true)) return true;
    }
    return false;
};

$markup = $compile($page(), $css, $nodes);
$assert(! str_contains($markup, 'over'), 'the overlay emits no block: ' . $markup);
$assert(! $own($markup, 'clip', 'tween') && ! $own($markup, 'tween', 'trim') && ! $own($markup, 'trim', 'clip'), 'clip, transition and clip become one group: ' . $markup);
$assert(1 === substr_count($markup, '<img') && $own($markup, 'crop', 'trim'), 'the crop, a box of another size, stays around the image: ' . $markup);

// The overlay.
$paint = array('background-color' => 'rgba(0, 0, 0, 0.4)');
foreach (array(
    'without evidence' => array($page(), $css, null),
    'that paints' => array($page(), $css . '.over{background-color:rgba(0,0,0,.4)}', $with('o', $paint)),
    'that paints at one width' => array($page(), $css . '@media(max-width:600px){.over{background-color:rgba(0,0,0,.4)}}', $with('o', $paint, array('mobile'))),
    'that paints on hover' => array($page(), $css . '.over:hover{background-color:red}', $nodes),
    'with a generated box' => array($page(), $css . '.over::after{content:"";background:red;position:absolute;inset:0}', $nodes),
    'that catches the pointer' => array($page($over('')), $css, $with('o', array('pointer-events' => 'auto'))),
    'that catches it between captured widths' => array($page(), $css . '@media(min-width:700px) and (max-width:800px){.over{pointer-events:auto!important}}', $nodes),
    'in a parent that does not clip' => array($page(), str_replace('position:relative;overflow:hidden', 'position:relative', $css), $with('w', array('overflow-x' => 'visible', 'overflow-y' => 'visible'))),
    'with a name' => array($page($over(attributes: ' role="img" aria-label="Tent"')), $css, $nodes),
    'a link points to' => array($page($over(attributes: ' id="tent"'), '', '', '<a href="#tent">Tent</a>'), $css, $nodes),
) as $case => $input) $assert(str_contains($compile(...$input), 'over'), 'an overlay ' . $case . ' stays');

// A rule that counts the overlay among its siblings, matching now or only without it.
$note = $over() . '<p class="note">Note</p>';
foreach (array('.tween:only-child', '.tween:last-child', '.tween:not(:last-child)', '.clip > .tween + div', '.over + .note', '.tween + .note', '.note:nth-child(3)', '.clip:has(.over)', '.clip:has(> :nth-child(2))', '.clip > :only-child', '[data-shown] > :only-child', 'main :last-child') as $selector) {
    $assert(str_contains($compile($page($note, ' data-shown="1"'), $css . $selector . '{outline:3px solid red}', $nodes), 'over'), 'an overlay ' . $selector . ' counts stays');
}
$assert(! str_contains($compile($page(), $css . '.clip + .note{color:red}.other:last-child,.other > :only-child,[data-other]:not(.x) > :first-child{color:red}', $nodes), 'over'), 'a rule about other siblings does not keep the overlay');

// The clip.
$scroll = array('overflow-x' => 'auto', 'overflow-y' => 'auto');
$wide = $nodes;
$wide['k']['box'] = array(0, 100, 400, 260);
foreach (array(
    'around a box that does not clip' => array($page(), str_replace('.trim{width:100%;height:100%;overflow:hidden}', '.trim{width:100%;height:100%}', $css), $with('k', array('overflow-x' => 'visible', 'overflow-y' => 'visible'))),
    'that scrolls' => array($page(), str_replace('position:relative;overflow:hidden', 'position:relative;overflow:auto', $css), $with('w', $scroll)),
    'with rounded corners' => array($page(), $css . '.clip{border-radius:12px}', $with('w', array('border-radius' => '12px'))),
    'around a smaller clip' => array($page(), $css . '.trim{height:260px}', $wide),
    'trimming a shadow' => array($page(), $css . '.trim{box-shadow:0 0 9px red}', $with('k', array('box-shadow' => 'rgb(255, 0, 0) 0px 0px 9px 0px'))),
    'that stacks around another order' => array($page(), $css . '.clip{z-index:1}.tween{position:relative;z-index:2}', $with('w', array('z-index' => '1'))),
    'that isolates' => array($page(), $css . '.clip{isolation:isolate}', $with('w', array('isolation' => 'isolate'))),
    'with its own language' => array($page(clip: ' lang="fr"'), $css . '.clip:lang(fr){quotes:none}', $nodes),
    'a child selector reads' => array($page(), $css . '.spot > .clip > .tween{outline-offset:1px}.clip > .tween > .trim{color:red}.spot > .tween{color:blue}', $nodes),
) as $case => $input) $assert($own($compile(...$input), 'clip', 'trim'), 'a clip ' . $case . ' keeps a box of its own');

// The transition.
foreach (array(
    'of every property' => array($page(), str_replace('transition:transform .3s', 'transition:all .3s', $css), $with('f', array('transition-property' => 'all'))),
    'without a property' => array($page(), str_replace('transition:transform .3s', 'transition:.3s', $css), $with('f', array('transition-property' => 'all'))),
    'of an inherited property' => array($page(), str_replace('transition:transform .3s', 'transition:color .3s', $css), $with('f', array('transition-property' => 'color'))),
    'of a property a state of the child sets' => array($page(), $css . '.trim:hover{transform:scale(1.1)}', $nodes),
    'over a child with its own' => array($page(), $css . '.trim{transition:opacity 1s}', $with('k', array('transition-property' => 'opacity'))),
) as $case => $input) $assert($own($compile(...$input), 'tween', 'trim'), 'a transition ' . $case . ' keeps its box');

// The child would take the wrapper's place among the wrapper's siblings.
$beside = str_replace('</div></div><p>After', '</div><p class="note">Note</p></div><p>After', $page(''));
foreach (array('.trim:only-child', '.trim:last-child', '.trim + .note', '.trim ~ .note') as $selector) {
    $assert($own($compile($beside, $css . $selector . '{outline:3px solid red}', $nodes), 'clip', 'trim'), 'a clip above a box ' . $selector . ' reads keeps a box of its own');
}
$badge = $page(extra: '<div class="badge" style="position:absolute;inset:0;background:red" data-blocks-engine-node-id="b"></div>');
$wide['b'] = array('box' => $box, 'styles' => array('position' => 'absolute', 'background-color' => 'rgb(255, 0, 0)') + $zero + $still);
$assert($own($compile($badge, $css . '.trim{height:260px}', $wide), 'clip', 'trim'), 'a larger clip that places a box below it keeps a box of its own');

// A thumbnail box that hides one axis around a background image that does the
// same: the other axis computes to `auto` on both, and nothing overflows.
$thumb = static function (string $inner, array $box, array $styles = array()) use ($compile): string {
    $clip = array('overflow-x' => 'auto', 'overflow-y' => 'hidden');
    $html = '<html lang="en"><head><link rel="stylesheet" href="s.css"></head><body><main><h1>Posts</h1><div class="post">'
        . '<div class="frame" style="height:167px;overflow-y:hidden" data-blocks-engine-node-id="w"><div class="photo" style="background-image:url(/a.jpg);background-size:cover;' . $inner . '" data-blocks-engine-node-id="c"></div></div><p>One</p></div></main></body></html>';
    return $compile($html, '.post{width:300px}', array(
        'w' => array('box' => array(0, 100, 300, 167), 'styles' => $clip),
        'c' => array('box' => $box, 'styles' => $styles + array('background-image' => 'url("/a.jpg")') + $clip),
    ));
};
$assert(! $own($thumb('height:167px;overflow-y:hidden', array(0, 100, 300, 167)), 'frame', 'photo'), 'a clip its image repeats on the same box becomes the image');
foreach (array(
    'around a taller image' => array('height:300px;overflow-y:hidden', array(0, 100, 300, 300)),
    'around an image that does not clip' => array('height:167px', array(0, 100, 300, 167), array('overflow-x' => 'visible', 'overflow-y' => 'visible')),
) as $case => $input) $assert($own($thumb(...$input), 'frame', 'photo'), 'a one-axis clip ' . $case . ' keeps a box of its own');

// A listing of such cards, each picture painted by a class of its own. WordPress
// prints nothing for an image block without a source, so a picture the source
// could not load stays an empty box and every other card keeps its picture.
foreach (array('one card' => array('a'), 'one lost card' => array('lost'), 'the first lost' => array('lost', 'a', 'b'), 'a later one lost' => array('a', 'lost', 'b')) as $case => $cards) {
    $html = '<html lang="en"><head><link rel="stylesheet" href="s.css"></head><body><main>';
    $clips = array();
    foreach ($cards as $index => $name) {
        $html .= '<article><div class="frame" data-blocks-engine-node-id="w' . $index . '"><div class="photo pic-' . $name . '" data-blocks-engine-node-id="c' . $index . '"></div></div><h2>Post ' . $name . '</h2></article>';
        $clip = array('box' => array(0, 300 * $index, 300, 167), 'styles' => array('overflow-x' => 'auto', 'overflow-y' => 'hidden'));
        $clips += array('w' . $index => $clip, 'c' . $index => $clip);
    }
    $markup = $compile($html . '</main></body></html>', 'article{width:300px}.frame,.photo{height:167px;overflow-y:hidden}.photo{background-size:cover}'
        . '.pic-a{background-image:url(/a.jpg)}.pic-b{background-image:url(/b.jpg)}.pic-lost{background-image:url(about:blank#source-failed)}', $clips);
    foreach ($cards as $name) {
        $block = 'lost' === $name ? '/<div class="[^"]*\bframe\b[^"]*\bpic-lost\b[^"]*"><\/div>/' : '/<figure class="[^"]*\bpic-' . $name . '\b[^"]*"><img[^>]* src="[^"]*' . $name . '\.jpg"/';
        $assert(1 === preg_match($block, $markup), $case . ': card ' . $name . ' keeps its box: ' . $markup);
    }
    $assert(0 === preg_match('/<img(?![^>]* src=)/', $markup), $case . ': no image without a source: ' . $markup);
}

if (array() !== $failures) {
    fwrite(STDERR, "redundant-image-clip-wrapper-fold:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
fwrite(STDOUT, "redundant-image-clip-wrapper-fold: OK\n");
