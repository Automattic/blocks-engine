<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A table's text colour from its class becomes the block's own preset, on the
// inner `<table>` where core saves it, so a colour set on a group around the
// table is stopped by a control the owner can see. A colour a hover rule
// changes stays with the class, which the preset would mask.
$table = static fn(string $class): string => '<table class="' . $class . '"><thead><tr><th>Stay</th><th>Price</th></tr></thead><tbody><tr><td>One night</td><td>29</td></tr></tbody></table>';
$html = '<!doctype html><html><head><style>
body{color:#212529;background:#fff}h2{color:#165525}
.rates{width:100%;color:#165525}
.plain{width:100%;color:#212529}
.live{color:#165525}.live:hover{color:#212529}
</style></head><body><main><section><h2>Prices</h2>' . $table('rates') . $table('plain') . $table('live') . '</section></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$palette = array_column($plan['theme']['design_system']['palette'], 'color', 'slug');

preg_match_all('/<!-- wp:table (\{.*?\}) -->\s*<figure class="([^"]*)"[^>]*><table([^>]*)>/s', implode('', array_column($plan['pages'], 'canonical_block_markup')), $tables, PREG_SET_ORDER);
$found = array();
foreach ($tables as [, $json, $figure, $tag]) {
    $slug = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['textColor'] ?? null;
    $saved = null === $slug ? !str_contains($tag, 'has-text-color') : str_contains($tag, 'has-text-color') && str_contains($tag, "has-$slug-color");
    if (!$saved || str_contains($figure, 'has-text-color')) throw new RuntimeException("The colour must be saved on the inner table only: $json $figure $tag");
    $found[] = null === $slug ? null : strtolower($palette[$slug]);
}
if (array('#165525', '#212529', null) !== $found) throw new RuntimeException('Each static class colour must be the table\'s own preset: ' . json_encode($found));

echo "table text color preset binding: ok\n";
