<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// A framework sheet every route links styles source classes conversion
// consumed: their styling moved into block attributes or engine classes, so
// no emitted markup names them, yet source evidence (the source bundle)
// kept their rules in the shared sheet. No route can carry them, so each
// route's copy leaves them out, while classes WordPress renders at runtime
// (`entry-content` from core/post-content) and classes shared markup names
// stay (issue #6145, theme_css_weight).
$css = '.lead{font-size:20px;color:#123456}.entry-content p{margin:0 0 1em}.site-brand{font-weight:700}.lead.ghost-tail{color:red}';
for ($i = 0; $i < 120; ++$i) $css .= '.ghost-' . $i . '{padding:' . $i . 'px;border:1px solid #c9a24d;letter-spacing:' . ($i / 100) . 'px}@media (min-width:640px){.md\:ghost-' . $i . '{margin:' . $i . 'px}}';
$document = static fn(string $source, string $path, string $markup): array => array(
    'source_path' => $source,
    'post_type' => 'page',
    'route' => array('path' => $path),
    'reconciliation_identity' => 'page:' . $source,
    'canonical_block_markup' => $markup,
    'document_metadata' => array('root_attributes' => array()),
);
$documents = array(
    'index.html' => $document('index.html', '/', '<!-- wp:paragraph {"className":"lead"} --><p class="lead">Welcome</p><!-- /wp:paragraph -->'),
    'about/index.html' => $document('about/index.html', '/about/', '<!-- wp:paragraph {"className":"lead"} --><p class="lead">About</p><!-- /wp:paragraph -->'),
);
$assets = array(array(
    'kind' => 'css',
    'source_path' => 'assets/app.css',
    'target_path' => 'assets/website/assets/app.css',
    'path' => 'assets/website/assets/app.css',
    'content' => $css,
    'stylesheet_instances' => array(array('source_path' => 'index.html'), array('source_path' => 'about/index.html')),
));
$shared = '<!-- wp:template-part {"slug":"header"} /--><!-- wp:post-content /--><p class="site-brand">IMB</p>';
$specialized = RouteStylesheetDeliveries::specialize($assets, $documents, $shared, array(), $shared);
$byTarget = array_column($specialized, null, 'target_path');
$deliveries = $byTarget['assets/website/assets/app.css'][RouteStylesheetDeliveries::FIELD] ?? array();
$assert($css === $byTarget['assets/website/assets/app.css']['content'], 'The shared sheet stays whole for the frame fallback');
foreach (array_keys($documents) as $source) {
    $target = $deliveries[$source] ?? null;
    $assert(is_string($target) && isset($byTarget[$target]), $source . ': the route is delivered its own copy of the sheet');
    $copy = (string) $byTarget[$target]['content'];
    $assert(!str_contains($copy, 'ghost-'), $source . ': the copy ships no rule for classes no emitted markup names: ' . substr($copy, 0, 200));
    $assert(str_contains($copy, '.lead{'), $source . ': the copy keeps the rules for its own content');
    $assert(str_contains($copy, '.entry-content p{'), $source . ': the copy keeps rules for classes WordPress renders');
    $assert(str_contains($copy, '.site-brand{'), $source . ': the copy keeps rules for classes shared markup names');
}
echo "Route consumed-class stylesheet delivery passed\n";
