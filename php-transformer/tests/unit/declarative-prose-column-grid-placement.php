<?php
declare(strict_types=1);
require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A page builder sizes its tracks as minmax(0, <n>fr) and places each item by
// its grid-area rather than by source order. The body prose comes first in
// the source but starts at the second column line: 480px in and 960px wide at
// 1440px, then 75% of that track wide (720px) behind a 5% (48px) margin.
$html = '<html><head><style>p{margin:0}.grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr)}.body{grid-area:1/2/2/3;width:75%;margin-left:5%}.aside{grid-area:1/1/2/2}</style></head><body><main><div class="grid"><div class="body"><p>Body prose placed in the wider second track.</p></div><div class="aside"><p>Aside</p></div></div></main></body></html>';
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)));
$templates = array_column($compiled->toWordPressSitePlanView()['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
if (!preg_match('/margin-right:clamp\([^;"]*,192px\);margin-left:clamp\([^;"]*,528px\)/', $templates['page'] ?? '')) {
    fwrite(STDERR, "FAIL: new pages must render in the grid-placed prose column\n" . json_encode($templates));
    exit(1);
}
echo "declarative-prose-column-grid-placement: passed\n";
