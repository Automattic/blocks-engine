<?php
declare(strict_types=1);
require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Site builders stack every section in one `minmax(0, 1fr)` grid track and
// place text by percentage margins. A page authored after the import renders
// in the column the captured generic page's body text occupies.
$page = static fn(string $title, string $body): string => '<html><head><title>' . $title . '</title><style>'
    . 'body{margin:0}.stack{display:grid;grid-template-columns:minmax(0, 1fr)}.text{width:25%;margin-left:40%}'
    . '</style></head><body><div class="stack"><header><p>Brand</p></header><main><section class="stack"><h2>' . $title . '</h2><div class="text"><p>' . $body . '</p></div></section></main><footer><p>Footer</p></footer></div></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home', 'Welcome to the studio.'),
    'about/index.html' => $page('About', 'Get in touch with the studio.'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$authored = $templates['authored-page'] ?? '';
if (!str_contains($authored, 'margin-left:clamp(156px,calc(40vw + 0px),576px)') || !str_contains($authored, 'margin-right:clamp(136.5px,calc(35vw + 0px),504px)') || str_contains($templates['page'] ?? '', '576px')) {
    fwrite(STDERR, "FAIL: a single-track grid's text column must inform only the new-page template\n" . json_encode($templates));
    exit(1);
}
echo "single-track-grid-prose-column: passed\n";
