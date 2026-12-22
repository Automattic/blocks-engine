<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A tile whose height comes only from a percentage padding has no content box
// for its cover photo: the photo must fill the padding box. A tile holding
// just an empty link stretched over it is a linked image, and a captioned one
// is a cover that core's 430px minimum must not floor.
$css = '*{box-sizing:border-box}body{margin:0}.col{width:280px}'
    . '.tile{width:100%;padding-bottom:100%;background-size:cover;background-position:center;overflow:hidden}'
    . '.wide{padding-bottom:75%}.half{width:50%;padding-bottom:66.6667%}.linked{position:relative}'
    . '.frame{position:relative;padding-bottom:75%}.framed{position:absolute;top:0;right:0;bottom:0;left:0;padding:0;display:flex}'
    . '.captioned{position:relative;padding:0 0 75%}.captioned h3{position:absolute;left:8px;bottom:8px;margin:0}';
$paint = 'style="background-image:url(/media/photo.png);background-position:center center;background-repeat:no-repeat"';
$link = static fn (string $href): string => '<a href="' . $href . '" target="_blank" style="position:absolute;top:0;left:0;width:100%;height:100%;display:block"></a>';
$tile = static fn (string $class, string $content = ''): string => '<div class="tile ' . $class . '" role="img" aria-label="Photo ' . $class . '" ' . $paint . '>' . $content . '</div>';
$source = '<!doctype html><html><head><style>' . $css . '</style></head><body><main>'
    . '<div class="col">' . $tile('square') . '</div><div class="col">' . $tile('wide') . '</div><div class="col">' . $tile('half') . '</div>'
    . '<div class="col">' . $tile('linked', $link('/one')) . '</div>'
    . '<div class="col"><div class="frame">' . $tile('framed', $link('/two')) . '</div></div>'
    . '<div class="col">' . $tile('captioned', '<h3>Caption</h3>') . '</div>'
    . '</main></body></html>';

$compile = static fn (string $html): array => (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array( 'index.html' => $html ),
))->toArray();
$result = $compile($source);
$markup = (string) $result['serialized_blocks'];
$styles = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));

if ( in_array('--browser', $argv, true) ) {
    echo json_encode(array( 'source' => $source, 'native' => '<style>' . $styles . '</style>' . $markup ));
    return;
}

$find = static function (array $blocks, string $class) use (&$find): ?array {
    foreach ( $blocks as $block ) {
        if ( in_array($class, explode(' ', (string) ($block['attrs']['className'] ?? '')), true) ) {
            return $block;
        }
        $found = $find($block['innerBlocks'] ?? array(), $class);
        if ( null !== $found ) {
            return $found;
        }
    }
    return null;
};
$assert = static function (bool $condition, string $message) use ($markup): void {
    if ( ! $condition ) {
        throw new RuntimeException($message . "\n" . $markup);
    }
};
$photo = static function (?array $block): array {
    return 'core/image' === ($block['blockName'] ?? '') ? $block : ($block['innerBlocks'][0] ?? array());
};

foreach ( array( 'square' => null, 'wide' => null, 'half' => null, 'linked' => '/one', 'framed' => '/two' ) as $class => $href ) {
    $image = $photo($find($result['blocks'], $class));
    $assert('core/image' === ($image['blockName'] ?? ''), $class . ': the photo must be one native image.');
    $assert('Photo ' . $class === ($image['attrs']['alt'] ?? ''), $class . ': the image must keep the alt text.');
    $assert(! isset($image['attrs']['width']) && ! isset($image['attrs']['height']), $class . ': the tile, not the image, owns the size.');
    $assert($href === ($image['attrs']['href'] ?? null), $class . ': the image must carry the link the tile held.');
    $assert(null === $href || '_blank' === ($image['attrs']['linkTarget'] ?? null), $class . ': the link must keep its target.');
}
$cover = $find($result['blocks'], 'captioned');
$assert('core/cover' === ($cover['blockName'] ?? '') && str_contains((string) $cover['attrs']['className'], 'blocks-engine-cover-source-sized'), 'A captioned ratio box must not take the default cover minimum.');

// Links that are not the photo's own destination stay content.
foreach ( array(
    'a labelled link' => $tile('linked', '<a href="/one" style="position:absolute;inset:0">Read more</a>'),
    'a link that does not cover the tile' => $tile('linked', '<a href="/one" style="position:absolute;top:0;left:0;width:50%;height:100%"></a>'),
    'a link positioned against another box' => $tile('square', $link('/one')),
    'a script trigger' => $tile('linked', $link('#open')),
) as $name => $html ) {
    $other = $compile('<!doctype html><html><head><style>' . $css . '</style></head><body><main><div class="col">' . $html . '</div></main></body></html>');
    $assert(! str_contains((string) $other['serialized_blocks'], '"linkDestination"'), $name . ' must not become the image link.');
}

echo "Ratio box background tile contract passed.\n";
