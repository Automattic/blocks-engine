<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A source that restyles itself states one selector again in a later rule.
// Final theme stylesheets drop a declaration the later rule always overrides,
// and keep every one that can still decide a value.
$markup = '<main><h1 class="title">Title</h1><p class="lede"><b>Lede</b></p><p class="note">Note</p><p class="tip">Tip</p></main>';
$cases = array(
    'an earlier value under a settled later one goes' => array('.title{letter-spacing:7px;color:#a10000}.title{letter-spacing:3px}', array(), array('7px')),
    'other rules between the two change nothing'      => array('.title{letter-spacing:7px}h1{letter-spacing:5px}.title{letter-spacing:3px}', array('5px'), array('7px')),
    'a later rule for every width covers a narrow one' => array('@media (max-width:600px){.title{letter-spacing:7px}}.title{letter-spacing:3px}', array(), array('7px')),
    'a list goes only when every arm is restated'     => array('.title,.lede{letter-spacing:7px}.title{letter-spacing:3px}', array('7px'), array()),
    'a later rule for some widths does not cover all' => array('.title{letter-spacing:7px}@media (max-width:600px){.title{letter-spacing:3px}}', array('7px'), array()),
    'a later value a browser may not parse'           => array('.title{color:#a10000}.title{color:color-mix(in oklab,#00a100 50%,#0000a1)}', array('#a10000'), array()),
    'an earlier important value'                      => array('.title{letter-spacing:7px!important}.title{letter-spacing:3px}', array('7px'), array()),
    'a later rule a browser may reject whole'         => array('.title{letter-spacing:7px}.title,.lede:has(b){letter-spacing:3px}', array('7px'), array()),
    'another layer'                                   => array('@layer one,two;@layer two{.title{letter-spacing:7px}}@layer one{.title{letter-spacing:3px}}', array('7px'), array()),
    'another specificity'                             => array('main .title{letter-spacing:7px}.title{letter-spacing:3px}', array('7px'), array()),
);
$failures = array();
foreach ($cases as $label => [$source, $kept, $dropped]) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body>' . $markup . '</body></html>',
        'site.css' => $source,
    )))->toArray();
    $css = '';
    foreach ($result['source_reports']['wordpress_site_plan']['assets'] as $asset) {
        if ('css' === ($asset['kind'] ?? null) && str_contains((string) ($asset['source_path'] ?? $asset['path'] ?? ''), 'site.css')) $css .= $asset['content'] . "\n";
    }
    if ('' === $css) $failures[] = "{$label}: no author stylesheet was published";
    foreach ($kept as $value) if (!str_contains($css, $value)) $failures[] = "{$label}: {$value} must survive\n{$css}";
    foreach ($dropped as $value) if (str_contains($css, $value)) $failures[] = "{$label}: {$value} never applies and must not ship\n{$css}";
}
if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));
echo "Site plan stylesheets drop declarations a later rule always overrides\n";
