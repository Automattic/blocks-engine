<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A background paints beneath its element's own ::before and ::after. Once a
// painted hero becomes core/cover, its background is the cover's positioned
// image (and overlay span), which follows the authored ::before in tree order
// and would paint over a positioned decoration. The cover must keep the media
// below the generated content, inside a stacking context the cover owns.

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( $condition ) {
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
};

$compile = static function (string $pseudoRule): array {
    $html = '<style>.hero{position:relative;display:flex;flex-direction:column;min-height:400px;overflow:hidden;background:#fff url(https://example.com/hero.png) center/cover no-repeat}'
        . $pseudoRule
        . '.hero-copy{position:relative;z-index:1}</style>'
        . '<main class="hero"><div class="hero-copy"><h1>Public services</h1><p>A proposal for the town</p></div></main>';
    $result = (new ArtifactCompiler())->compileFragment($html, 'src')->toArray();
    $css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $result['assets']));

    return array( (string) $result['serialized_blocks'], $css );
};

$class = 'blocks-engine-cover-under-generated-content';

[$markup, $css] = $compile('.hero::before{content:"";position:absolute;width:300px;aspect-ratio:1;right:-10%;top:50%;background:url(https://example.com/rings.svg) center/contain no-repeat;opacity:.4}');
$assert(str_contains($markup, '<!-- wp:cover'), 'The painted hero converts to a cover.');
$assert(str_contains($markup, $class), 'A cover whose source generates a ::before box is marked.');
$assert(str_contains($css, ':root .wp-block-cover.' . $class . '{isolation:isolate}'), 'The cover owns the stacking context its media is stacked in.');
$assert(str_contains($css, ':root .wp-block-cover.' . $class . '>.wp-block-cover__image-background'), 'The cover image is stacked below the generated content.');
$assert(str_contains($css, ':root .wp-block-cover.' . $class . '>.wp-block-cover__background'), 'The cover overlay is stacked below the generated content.');
$assert(1 === preg_match('/' . preg_quote(':root .wp-block-cover.' . $class, '/') . '>[^{]*\{z-index:-1\}/', $css), 'The cover media paints at z-index:-1.');

[$markup] = $compile('.hero::before{content:none;position:absolute}');
$assert(! str_contains($markup, $class), 'A ::before rule that generates no box adds no stacking.');

[$markup] = $compile('');
$assert(! str_contains($markup, $class), 'A cover without generated content keeps core stacking.');

if ( $failures > 0 ) {
    exit(1);
}

echo "cover generated content stack order: ok\n";
