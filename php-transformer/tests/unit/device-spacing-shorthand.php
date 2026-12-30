<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = <<<'HTML'
<!doctype html><html lang="en"><head><title>Bakery</title>
<style>section{margin:0}.catalog{margin-bottom:11px;background:#eee}</style>
<style data-blocks-engine-capture-device-style="desktop mobile" data-blocks-engine-capture-source-media="all" media="not all">.catalog{margin-block-start:24px}</style>
<style data-blocks-engine-capture-device-style="tablet" data-blocks-engine-capture-source-media="all" media="not all">.catalog{margin-block-start:7px}</style>
<style data-blocks-engine-capture-device-visibility="">[data-blocks-engine-capture-device-document]{display:none!important}
html:not([data-blocks-engine-capture-selected-document]) [data-blocks-engine-capture-device-document="desktop"]{display:contents!important}</style>
<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop");</script>
</head><body><div data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope=""><main><section class="catalog"><h2>Weekend breads</h2><p>Fresh from the oven.</p></section></main></div></body></html>
HTML;

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
if (1 !== preg_match('/<!-- wp:group (\{(?:(?!-->).)*"catalog\b(?:(?!-->).)*\}) -->/', $markup, $match)) {
    fwrite(STDERR, "FAIL: the catalog section must become a group.\n");
    exit(1);
}
$attrs = json_decode($match[1], true);
$margin = $attrs['style']['spacing']['margin'] ?? array();
if (isset($margin['top']) || '11px' !== ($margin['bottom'] ?? null) || preg_match('/\bblocks-engine-zero-core-group-margin(?:-[rbl]*t[rbl]*)?(?=\s|$)/', $attrs['className'] ?? '')) {
    fwrite(STDERR, "FAIL: the device-dependent top margin must stay in CSS without losing the invariant bottom margin.\n");
    exit(1);
}

echo "device spacing shorthand: passed\n";
