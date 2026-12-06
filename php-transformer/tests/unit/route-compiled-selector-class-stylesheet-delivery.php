<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// A compiled source selector puts its `be-m-<hash>` class on the elements it
// matched, in their block markup only. A shared sheet every route links then
// carries each route's compiled rules; a route's copy leaves out the rules
// for compiled classes only other routes' markup names, as it does for any
// authored class, so a contact page no longer downloads the home hero's rules
// (issue #8044, page_weight). Compiled classes shared markup names stay.
$css = '.be-m-3a1ad7a9b6{position:relative;min-height:min(92svh,900px);display:grid}.be-m-0e3f745d4e{display:flex;gap:12px}'
    . '.be-m-77aa00bb11{font-weight:700}.be-m-0e3f745d4e:not(be-m-0e3f745d4e){margin:0}';
for ($i = 0; $i < 60; ++$i) $css .= '.be-m-3a1ad7a9b6 .hero-' . $i . '{padding:' . $i . 'px;border:1px solid #c9a24d;letter-spacing:' . ($i / 100) . 'px}';
$document = static fn(string $source, string $path, string $markup): array => array(
    'source_path' => $source,
    'post_type' => 'page',
    'route' => array('path' => $path),
    'reconciliation_identity' => 'page:' . $source,
    'canonical_block_markup' => $markup,
    'document_metadata' => array('root_attributes' => array()),
);
$hero = '<!-- wp:group {"className":"be-m-3a1ad7a9b6"} --><div class="wp-block-group be-m-3a1ad7a9b6">';
for ($i = 0; $i < 60; ++$i) $hero .= '<p class="hero-' . $i . '">' . $i . '</p>';
$hero .= '</div><!-- /wp:group -->';
$documents = array(
    'index.html' => $document('index.html', '/', $hero),
    'contact.html' => $document('contact.html', '/contact.html', '<!-- wp:list {"className":"be-m-0e3f745d4e"} --><ul class="wp-block-list be-m-0e3f745d4e"><li>Mail</li></ul><!-- /wp:list -->'),
);
$assets = array(array(
    'kind' => 'css',
    'source_path' => 'assets/style.css',
    'target_path' => 'assets/website/assets/style.css',
    'path' => 'assets/website/assets/style.css',
    'content' => $css,
    'stylesheet_instances' => array(array('source_path' => 'index.html'), array('source_path' => 'contact.html')),
));
$shared = '<!-- wp:template-part {"slug":"header"} /--><!-- wp:paragraph {"className":"be-m-77aa00bb11"} --><p class="be-m-77aa00bb11">Brand</p><!-- /wp:paragraph -->';
$specialized = RouteStylesheetDeliveries::specialize($assets, $documents, $shared, array(), $shared);
$byTarget = array_column($specialized, null, 'target_path');
$deliveries = $byTarget['assets/website/assets/style.css'][RouteStylesheetDeliveries::FIELD] ?? array();
$assert($css === $byTarget['assets/website/assets/style.css']['content'], 'The shared sheet stays whole for the frame fallback');
$target = $deliveries['contact.html'] ?? null;
$assert(is_string($target) && isset($byTarget[$target]), 'The contact route is delivered its own copy of the sheet');
$copy = (string) $byTarget[$target]['content'];
$assert(!str_contains($copy, 'be-m-3a1ad7a9b6'), 'The contact copy ships no rule for a compiled class only the home markup names: ' . substr($copy, 0, 200));
$assert(str_contains($copy, '.be-m-0e3f745d4e{'), 'The contact copy keeps the compiled rules for its own content');
$assert(str_contains($copy, '.be-m-77aa00bb11{'), 'The contact copy keeps compiled rules for classes shared markup names');
$assert(!isset($deliveries['index.html']), 'The home route, which carries every rule it matches, keeps the shared sheet');
echo "Route compiled-selector class stylesheet delivery passed\n";
