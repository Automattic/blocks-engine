<?php
declare(strict_types=1);

/**
 * A bare <img> is inline content, so its parent's text-align decides where it
 * sits. Wrapping it in a synthesized <figure> replaces that inline box with a
 * block box that fills the line, and the alignment has nothing left to move.
 *
 * Only an alignment that acts on inline content matters here: a block image is
 * positioned by its own box, and shrink-wrapping it would strip the width its
 * auto margins resolve against.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;

$failures = 0;
$passes = 0;
$assert = static function (bool $ok, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $ok ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

$transform = static function (string $html): array {
    $result = ( new HtmlTransformer() )->transform($html, array())->toArray();
    $css = '';
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( is_array($asset) && 'css' === ($asset['kind'] ?? null) ) {
            $css .= (string) ($asset['content'] ?? '');
        }
    }

    return array( (string) ($result['serialized_blocks'] ?? ''), $css );
};

$inlineClass = 'blocks-engine-synthetic-image-figure-inline';
// The figure that replaces an aligned wrapper keeps the wrapper's line.
$lineClass = 'blocks-engine-line-width-image';

// Right-aligned inline image, with the anchor wrapper the source usually has.
list( $right, ) = $transform('<main><div style="text-align:right"><a><img src="/a.jpg" alt="P"></a></div></main>');
$assert(
    str_contains($right, $lineClass) && ! str_contains($right, $inlineClass),
    'a right-aligned inline image keeps the line its alignment moves it on',
    $right
);
list( , $pairCss ) = $transform('<main><div style="text-align:right"><img src="/a.jpg" alt="P"><img src="/b.jpg" alt="Q"></div></main>');
$assert(
    str_contains($pairCss, '.' . $inlineClass . ':where(:not([hidden]):not(svg)){display:contents}'),
    'the inline-level synthetic figure ships its display rule',
    $pairCss
);

// Centered inline image.
list( $center, ) = $transform('<main><div style="text-align:center"><img src="/a.jpg" alt="P"></div></main>');
$assert(
    str_contains($center, $lineClass) && ! str_contains($center, $inlineClass),
    'a centered inline image keeps the line its alignment moves it on',
    $center
);

// Even with left alignment, an inline wrapper must keep its percentage basis.
list( $left, ) = $transform('<main><div style="text-align:left"><a><img src="/a.jpg" alt="P"></a></div></main>');
$assert(
    str_contains($left, $lineClass),
    'an image in a transparent inline wrapper keeps its source sizing basis',
    $left
);

// A block image is positioned by its own box; shrink-wrapping it would break
// the width its auto margins resolve against.
list( $blockImage, ) = $transform('<style>img{display:block;margin:0 auto}</style><main><div style="text-align:center"><img src="/a.jpg" alt="P"></div></main>');
$assert(
    ! str_contains($blockImage, $inlineClass),
    'a block image centered by auto margins keeps its full-width figure',
    $blockImage
);

// An authored <figure> is not synthesized at all.
list( $authored, ) = $transform('<main><figure style="text-align:right"><img src="/a.jpg" alt="P"></figure></main>');
$assert(
    ! str_contains($authored, 'blocks-engine-synthetic-image-figure'),
    'an authored figure is never marked synthetic',
    $authored
);

// The declared value that wins on the emitted image, among unconditional rules.
$leafValue = static function (string $blocks, string $css, string $property): string {
    $document = new DOMDocument();
    @$document->loadHTML('<!doctype html><html><body>' . $blocks . '</body></html>');
    $image = $document->getElementsByTagName('img')->item(0);
    if ( ! $image instanceof DOMElement ) {
        return '';
    }
    $winner = array( -1, -1, -1, '' );
    $order = 0;
    ( new CssStylesheetTransformer() )->visitStyleRules($css, static function (string $prelude, string $body, array $conditions = array()) use ($image, $property, &$winner, &$order): void {
        ++$order;
        $value = SourceDeclarations::parse($body)[$property] ?? null;
        if ( null === $value || array() !== $conditions ) {
            return;
        }
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
            $parsed = CssSelectorMatcher::parse($selector);
            if ( ! CssSelectorMatcher::matches($image, $parsed)['matches'] ) {
                continue;
            }
            $rank = array( (int) str_contains($value, '!important'), CssSelectorMatcher::specificity($parsed), $order );
            if ( $rank > array_slice($winner, 0, 3) ) {
                $winner = array( ...$rank, trim(str_replace('!important', '', $value)) );
            }
        }
    });

    return $winner[3];
};

foreach (require dirname(__DIR__) . '/fixtures/synthetic-inline-image-percentage.php' as $fixture) {
    list($blocks, $css) = $transform('<style>' . $fixture['css'] . '</style>' . $fixture['html']);
    if ( str_starts_with($fixture['name'], 'positioned') ) {
        $assert(str_contains($blocks, $inlineClass), $fixture['name'] . ' uses the transparent inline figure', $blocks);
        // The figure has no box, so the image is the one out-of-flow box. Its
        // own height decides: only an authored fill stretches it.
        $height = str_replace('auto', '', $leafValue($blocks, $css, 'height'));
        $expected = 'positioned fill image' === $fixture['name'] ? '100%' : '';
        $assert($expected === $height, $fixture['name'] . ' keeps the authored image height (' . ('' === $expected ? 'automatic' : $expected) . '), got ' . $height, $css);
    }
    if (in_array($fixture['name'], array('clamped percentage width', 'percentage max-width'), true)) {
        $assert(str_contains($blocks, $inlineClass), $fixture['name'] . ' uses the transparent inline figure', $blocks);
        $assert(str_contains($css, '.' . $inlineClass . ':where(:not([hidden]):not(svg)){display:contents}'), $fixture['name'] . ' ships transparent sizing', $css);
        $assert(str_contains($css, '.' . $inlineClass . ' img{display:inline}'), $fixture['name'] . ' retains an inline image', $css);
    }
}

if ( 0 < $failures ) {
    fwrite(STDERR, "synthetic image figure inline flow FAILED: {$passes} passed, {$failures} failed\n");
    exit(1);
}
echo "synthetic image figure inline flow passed: {$passes} assertions\n";
