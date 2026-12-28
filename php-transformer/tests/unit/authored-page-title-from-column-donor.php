<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A page whose prose provides the new-page column also provides evidence
// for a title. Unrelated landing pages without titles should not veto it.
$style = '<style>body,p,h1{margin:0}.prose{width:580px;margin-left:310px}@media(max-width:1023px){.prose{width:90%;margin-left:5%}}</style>';
$page = static fn(string $title, string $body): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><header><nav><a href="/">Home</a><a href="/guide/">Guide</a><a href="/cards/">Cards</a><a href="/samples/">Samples</a></nav></header><main>' . $body . '</main><footer><p>Footer</p></footer></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Pottery Studio', '<img src="kiln.png" alt="Kiln">'),
    'guide/index.html' => $page('Glazing Guide', '<h1>Glazing Guide</h1><div class="prose"><p>Let the first coat dry before applying the next one.</p></div>'),
    'cards/index.html' => $page('Cards', '<img src="cards.png" alt="Cards">'),
    'samples/index.html' => $page('Samples', '<img src="samples.png" alt="Samples">'),
)))->toArray()['source_reports']['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$authored = $templates['authored-page'] ?? '';
if (!str_contains($authored, ',310px)')) throw new RuntimeException('Expected the new page to use the prose donor’s column.');
if (!str_contains($authored, '<!-- wp:post-title') && !str_contains($authored, '<!-- wp:template-part {"slug":"authored-title"')) {
    throw new RuntimeException('Expected a native title in the column borrowed from a titled page.');
}
echo "authored-page-title-from-column-donor: passed\n";
