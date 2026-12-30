<?php
declare(strict_types=1);

/**
 * Generated stylesheets that address each element by its own attribute value
 * (`:is(#hook,[data-segment="s-17"])` inside a media query) cost selector
 * evaluations per element, not per element times rule (#8557).
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) {
        throw new RuntimeException($message);
    }
};
$evaluations = array();
foreach ( array( 30, 60 ) as $count ) {
    $css = '.tile{position:absolute;padding:4px;background:#eee}';
    $body = '';
    for ( $i = 0; $i < $count; ++$i ) {
        foreach ( array( '(max-width:599px)' => 10, '(min-width:600px)' => 20 ) as $media => $width ) {
            $css .= '@media ' . $media . '{:is(#fluid-hook,[data-segment="s-' . $i . '"]){width:' . ($width + $i) . 'px !important;left:' . $i . 'px !important}}';
        }
        $body .= '<div class="tile" data-segment="s-' . $i . '"><p>Tile ' . $i . '</p></div>';
    }
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>';
    $compiler = new ArtifactCompiler();
    $result = $compiler->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $assert(substr_count((string) ($result['serialized_blocks'] ?? ''), 'Tile ') === $count, 'Every tile is converted.');
    $metrics = $compiler->htmlAnalysisCacheMetrics();
    $evaluations[$count] = (int) ($metrics['source_selector_match_hits'] ?? 0) + (int) ($metrics['source_selector_match_misses'] ?? 0);
}
// Before, each tile evaluated every tile's rules: about 18 x count^2 lookups
// (16,000 at 30 tiles, quadrupling with twice the tiles).
$assert($evaluations[30] > 0 && $evaluations[30] < 50 * 30 && $evaluations[60] < 3 * $evaluations[30], 'Selector evaluations must grow with tiles, not tiles times rules: ' . json_encode($evaluations));
echo 'attribute-value-subject-scans: selector evaluations ' . json_encode($evaluations) . PHP_EOL;
