<?php
declare(strict_types=1);

/**
 * Core's text-colour format saves a transparent background. It must not land
 * on an inline element whose own class paints one (#10428).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$tag = static function (string $background): string {
    $html = '<!doctype html><html><head><style>body{background:#0d2b29;color:#fff}.track{display:grid;grid-template-columns:repeat(4,1fr)}'
        . '.bar{display:flex;padding:12px;' . $background . 'color:#0d2b29}</style></head>'
        . '<body><main><h1>Plan</h1><div class="track"><span class="bar" style="grid-column:2 / 4"><b>Weeks 3 to 4</b></span></div></main></body></html>';
    $plan = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray()['source_reports']['wordpress_site_plan'];

    return 1 === preg_match('/<(?:span|mark)\b[^>]*>(?=<b>)/', implode("\n", array_column($plan['pages'], 'canonical_block_markup')), $match) ? $match[0] : '';
};

$painted = $tag('background:#ffb9ca;');
if ( ! str_contains($painted, 'bar') || str_contains($painted, 'background-color') || ! str_contains($painted, 'color:var(--wp--preset--color--') ) {
    throw new RuntimeException('The class background stays visible and the colour still follows its preset: ' . $painted);
}
$unpainted = $tag('');
if ( ! str_contains($unpainted, 'has-inline-color') ) {
    throw new RuntimeException('Without a class background the colour is the editable text-colour format: ' . $unpainted);
}
echo "Inline colour keeps a class background passed.\n";
