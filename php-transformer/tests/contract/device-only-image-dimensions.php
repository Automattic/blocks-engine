<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// The same selector matches both variants in the reconciled source tree.
// Its desktop occurrence is later, but cannot win inside the phone island.
$html = <<<'HTML'
<!doctype html><html><head><title>Profile-sized images</title>
<style>.frame img{display:block;width:100%;height:100%}</style>
<style media="not all" data-blocks-engine-capture-source-media="all" data-blocks-engine-capture-device-style="mobile">.frame{width:120px;height:80px}</style>
<link rel="stylesheet" href="desktop.css" media="not all" data-blocks-engine-capture-source-media="all" data-blocks-engine-capture-device-style="desktop tablet">
<script data-blocks-engine-capture-device-selection=""></script>
</head><body><main>
<section data-blocks-engine-capture-device-only="mobile"><div class="frame"><img src="small.png" alt="Small" width="120" height="80"></div></section>
<section data-blocks-engine-capture-device-only="desktop"><div class="frame"><img src="large.png" alt="Large" width="170" height="113"></div></section>
</main></body></html>
HTML;

$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $html, 'desktop.css' => '.frame{width:170px;height:113px}'),
))->toArray();
$markup = $result['serialized_blocks'];
foreach (array('Small' => 'width:120px;height:80px', 'Large' => 'width:170px;height:113px') as $alt => $size) {
    if (1 !== preg_match('/<img\b[^>]*alt="' . $alt . '"[^>]*style="' . $size . '"/', $markup)) {
        throw new RuntimeException('The ' . $alt . ' image must keep its own device dimensions: ' . $size);
    }
}
