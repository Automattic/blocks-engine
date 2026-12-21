<?php
declare(strict_types=1);

/**
 * A shared shell keeps the stylesheets most of its members load for the
 * landmark: a style source that names one of the landmark's ids. Capture node
 * ids (`data-blocks-engine-node-id="n12"`) are route-local evidence, not ids a
 * stylesheet can select. When they were read as ids, two routes whose node ids
 * happened to occur inside a minified stylesheet (`--Button1234-color` contains
 * `n12`) made that stylesheet a "landmark stylesheet" only they load, and the
 * entry route, whose node ids did not occur in it, lost the shared footer.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$page = static function (string $title, int $node, string $placement): string {
    return '<!doctype html><html><head><link rel="stylesheet" href="/assets/site.css"><style>.site-footer{padding:24px;background:#f4f4f4}body :where(.site-footer){' . $placement . '}</style></head><body>'
        . '<header><p class="brand">Brand</p><nav><a href="/">Home</a><a href="/about/">About</a><a href="/terms/">Terms</a></nav></header>'
        . '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main>'
        . '<footer id="site-footer" class="site-footer" data-blocks-engine-node-id="n' . $node . '"><p data-blocks-engine-node-id="n' . ($node + 1) . '">&copy; 2035 by Example.</p>'
        . '<a class="button" href="/terms/" data-blocks-engine-node-id="n' . ($node + 2) . '">Terms</a></footer></body></html>';
};
$files = array(
    'assets/site.css' => '.button{--Button1234-color:#123456;color:var(--Button1234-color)}',
    'index.html' => $page('Welcome', 40, 'min-height:0px;position:relative'),
    'about/index.html' => $page('About', 12, 'margin-top:0%;position:relative'),
    'terms/index.html' => $page('Terms', 12, 'margin-bottom:0%;position:relative'),
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];

$footers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)));
$assert(1 === count($footers), 'One footer part serves every route: ' . json_encode(array_column($footers, 'slug')));
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], '<footer'), $page['source_path'] . ' keeps no footer in its content.');
}
foreach (ThemeTemplates::rendered($plan['templates']) as $template) {
    if (!in_array($template['slug'], array('front-page', 'page', 'index'), true)) continue;
    $assert(str_contains($template['content'], '"slug":"footer"'), $template['slug'] . ' binds the footer part.');
}

echo "Shared footer ignores capture node ids when picking landmark stylesheets: passed\n";
