<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A background-image hero that states no colour of its own inherits its text
// colour from an ancestor. Lowered to core/cover it must keep inheriting
// rather than take core's default white cover text
// (`:where(.wp-block-cover:not(.has-text-color)){color:#fff}`). A hero that
// sets its own colour, at any viewport, keeps it through the author rules.

$inheritClass = 'blocks-engine-cover-inherit-color';
$inheritRule = ':root .wp-block-cover.' . $inheritClass . ':not(.has-text-color){color:inherit}';

$cover = static function (string $css, string $inline = ''): array {
    $html = '<html><head><style>.page{color:#d98282}.hero{min-height:100vh;background:url(https://example.com/bg.png) center/cover no-repeat}' . $css . '</style></head>'
        . '<body class="page"><main class="hero"' . ('' === $inline ? '' : ' style="' . $inline . '"') . '><h1>Services</h1><p>Kicker text</p></main></body></html>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    foreach ( $result['blocks'] ?? array() as $block ) {
        if ( 'core/cover' === ($block['blockName'] ?? null) ) {
            return array( $block['attrs'] ?? array(), (string) json_encode($result, JSON_UNESCAPED_SLASHES) );
        }
    }
    throw new RuntimeException('Hero must convert to a cover.');
};
$classes = static fn (array $attrs): array => preg_split('/\s+/', (string) ($attrs['className'] ?? '')) ?: array();

[ $inherited, $output ] = $cover('');
if ( ! in_array($inheritClass, $classes($inherited), true) || ! str_contains($output, $inheritRule) ) {
    throw new RuntimeException('A cover whose source states no colour must keep the inherited text colour over core\'s white cover text.');
}

foreach ( array(
    'stylesheet colour' => array( '.hero{color:#fff}', '' ),
    'type selector colour' => array( 'main{color:#fff}', '' ),
    'breakpoint colour' => array( '@media (max-width:700px){.hero{color:#fff}}', '' ),
    'inline colour' => array( '', 'color:#fff' ),
) as $case => [ $css, $inline ] ) {
    [ $owned ] = $cover($css, $inline);
    if ( in_array($inheritClass, $classes($owned), true) ) {
        throw new RuntimeException('A cover whose source sets its own colour must not be forced to inherit (' . $case . ').');
    }
}

echo "Cover inherited text colour contract passed.\n";
