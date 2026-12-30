<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A fixed background is sized and positioned against the viewport and does not
// scroll with its box. An <img> filling the box can do neither, so an empty
// photo host with one keeps the photo as its own native group background.

$photo = 'https://example.com/photo.png';
$base = '.photo{padding-bottom:35vh;background-size:cover;background-position:center center;background-repeat:no-repeat}';

if ( in_array('--browser', $argv, true) ) {
    // Block markup as WordPress renders it: core's background support prints
    // the group's background attributes as inline declarations.
    $render = static function (string $markup): string {
        return (string) preg_replace_callback('/<!-- wp:group (\{.*?\}) -->\s*<div /s', static function (array $match): string {
            $background = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR)['style']['background'] ?? null;
            if ( null === $background ) {
                return $match[0];
            }
            $css = "background-image:url('" . $background['backgroundImage']['url'] . "')";
            foreach ( array( 'backgroundPosition' => 'position', 'backgroundRepeat' => 'repeat', 'backgroundSize' => 'size', 'backgroundAttachment' => 'attachment' ) as $key => $property ) {
                $css .= isset($background[$key]) ? ';background-' . $property . ':' . $background[$key] : '';
            }
            return '<div style="' . $css . '" ';
        }, $markup);
    };
    $pages = array();
    foreach ( array(
        'fixed'        => $base . '.photo{background-attachment:fixed}',
        'fixed-wide'   => $base . '@media(min-width:1200px) and (min-height:900px){.photo{padding-bottom:45vh;background-attachment:fixed}}',
        'scroll-small' => $base . '.photo{background-attachment:fixed}@media(max-width:900px){.photo{background-attachment:scroll}}',
        'scroll'       => $base,
    ) as $name => $css ) {
        $css = 'body{margin:0}' . $css;
        $html = '<main><div class="photo" style="background-image:url(\'' . $photo . '\')"></div></main>';
        $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>' . $css . '</style></head><body>' . $html . '</body></html>')->toArray();
        $styles = implode('', array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));
        $pages[$name] = array(
            'source' => '<!doctype html><style>' . $css . '</style>' . $html,
            'native' => '<style>' . $styles . '</style>' . $render((string) $result['serialized_blocks']),
        );
    }
    echo json_encode($pages, JSON_THROW_ON_ERROR);
    return;
}

/** @return array{0: array<string, mixed>, 1: string} the block owning .photo, and the whole output */
$convert = static function (string $css, string $inline = '', string $inner = '', string $attributes = '') use ($photo): array {
    $inline = '' !== $inline ? $inline : "background-image:url('" . $photo . "')";
    $html = '<style>' . $css . '</style><main><div class="head"><div class="photo" ' . $attributes . ' style="' . $inline . '">' . $inner . '</div>'
        . '<div class="back"><a href="/posts">Back to all posts</a></div></div><h1>Post title</h1><p>Text.</p></main>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $find = static function (array $blocks) use (&$find): ?array {
        foreach ( $blocks as $block ) {
            if ( in_array('photo', preg_split('/\s+/', (string) ($block['attrs']['className'] ?? '')) ?: array(), true) ) {
                return $block;
            }
            $match = $find($block['innerBlocks'] ?? array());
            if ( null !== $match ) {
                return $match;
            }
        }
        return null;
    };
    $block = $find($result['blocks'] ?? array());
    if ( null === $block ) {
        throw new RuntimeException('No block carries the photo host: ' . ($result['serialized_blocks'] ?? ''));
    }
    return array( $block, (string) ($result['serialized_blocks'] ?? '') );
};
$same = static function (mixed $expected, mixed $actual, string $message): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException($message . ' Expected ' . json_encode($expected) . ', got ' . json_encode($actual));
    }
};
$background = static function (array $block): array {
    return $block['attrs']['style']['background'] ?? array();
};
// The host folds into the image figure, or keeps its box around the image.
$image = static function (array $block): array {
    $candidate = 'core/group' === $block['blockName'] ? ($block['innerBlocks'][0] ?? $block) : $block;
    return array( $candidate['blockName'], isset($block['attrs']['style']['background']) );
};
$native = array(
    'backgroundImage'      => array( 'url' => $photo ),
    'backgroundRepeat'     => 'no-repeat',
    'backgroundSize'       => 'cover',
    'backgroundPosition'   => 'center center',
);
$fixed = $native + array( 'backgroundAttachment' => 'fixed' );

// Fixed at every viewport.
[ $block, $output ] = $convert($base . '.photo{background-attachment:fixed}');
$same('core/group', $block['blockName'], 'A fixed photo stays on its host.');
$same($fixed, $background($block), 'A fixed photo is a native fixed group background.');
$same(true, str_contains($output, 'Back to all posts'), 'The sibling link stays.');

// Fixed only inside a media query: the author rule keeps deciding.
foreach ( array(
    $base . '@media(min-width:1200px) and (min-height:900px){.photo{padding-bottom:45vh;background-attachment:fixed}}',
    $base . '@media(max-width:600px){.photo{background-attachment:fixed}}',
    $base . '.photo{background-attachment:fixed}@media(max-width:900px){.photo{background-attachment:scroll}}',
) as $css ) {
    [ $block ] = $convert($css);
    $same('core/group', $block['blockName'], 'A conditionally fixed photo stays on its host.');
    $same($native, $background($block), 'A conditional attachment is left to the author rule.');
}

// The shorthand and inline styles state it too.
[ $block ] = $convert('.photo{height:300px}', 'background:url(' . $photo . ') no-repeat fixed center / cover');
$same('core/group', $block['blockName'], 'An inline fixed shorthand stays on its host.');
$same(array( 'backgroundPosition' => 'center' ) + $fixed, array( 'backgroundPosition' => $background($block)['backgroundPosition'] ?? null ) + $background($block), 'An inline fixed shorthand maps every longhand.');
[ $block ] = $convert($base, "background-image:url('" . $photo . "');background-attachment:fixed");
$same($fixed, $background($block), 'An inline fixed longhand is native.');

// Not fixed: the image block stays as it was.
foreach ( array(
    $base,
    $base . '.photo{background-attachment:scroll}',
    $base . '.photo{background-attachment:fixed}.photo{background-attachment:scroll}',
    $base . '@media(min-width:900px){.photo{background-attachment:scroll}}',
    $base . '@media print{.photo{background-attachment:fixed}}',
) as $css ) {
    [ $block ] = $convert($css);
    $same(array( 'core/image', false ), $image($block), 'A scrolling photo stays an image: ' . $css);
}
// An inline shorthand resets a rule's attachment at every width.
[ $block ] = $convert($base . '@media(min-width:900px){.photo{background-attachment:fixed}}', 'background:url(' . $photo . ') center / cover no-repeat');
$same(array( 'core/image', false ), $image($block), 'An inline shorthand resets the attachment.');

// Only an image block can hold the photo's link or its text alternative.
$link = '<a href="/posts/one" aria-label="Post one" style="position:absolute;inset:0"></a>';
[ $block, $output ] = $convert($base . '.photo{position:relative;background-attachment:fixed}', '', $link);
$same(array( 'core/image', false ), $image($block), 'A linked photo stays an image.');
$same(true, str_contains($output, 'href="/posts/one"'), 'A linked photo keeps its link.');
[ $block, $output ] = $convert($base . '.photo{background-attachment:fixed}', '', '', 'role="img" aria-label="Harbour at dawn"');
$same(array( 'core/image', false ), $image($block), 'A labelled photo stays an image.');
$same(true, str_contains($output, 'alt="Harbour at dawn"'), 'A labelled photo keeps its text alternative.');

// One group background cannot hold a second layer.
[ $block ] = $convert($base . '.photo{background-attachment:fixed}', 'background-image:linear-gradient(red,blue),url(' . $photo . ')');
$same(array( 'core/image', false ), $image($block), 'A layered photo stays an image.');

echo "Fixed background image contract passed.\n";
