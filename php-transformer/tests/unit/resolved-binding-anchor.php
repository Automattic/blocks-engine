<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><body><main><p><img src="product.png" alt="Product"></p></main></body></html>',
    'product.png' => array('content' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true), 'mime_type' => 'image/png'),
)))->toArray()['source_reports']['wordpress_site_plan'];
$image = array_column($plan['assets'], null, 'source_path')['product.png'];
$token = WordPressSitePlan::TOKEN_PREFIX . $image['token'] . '}}';
$url = 'https://example.test/wp-content/uploads/product.png';
$context = array('theme_uri' => 'https://example.test/wp-content/themes/site', 'attachment_resolutions' => array($image['token'] => array('id' => 42, 'url' => $url)));
$price = '<!-- wp:paragraph --><p>Price</p><!-- /wp:paragraph -->';
$alternate = str_replace('wp:paragraph', 'wp:core/paragraph', $price);
$original = $plan['pages'][0]['canonical_block_markup'];
$originalBlockCount = count((new BlockMarkupIndex($original))->ranges());
$binding = static fn(string $search, int $occurrence): array => array(
    'schema' => 'generic/block-binding/v1', 'role' => 'price', 'source_path' => 'index.html',
    'search_block_markup' => $search, 'occurrence' => $occurrence,
);

// A block delimiter splits captured image HTML. The probe comment's closing
// '>' gives the attachment class rewrite an img tag in innerContent that isn't
// there in the unmarked document. The image ID and URL still resolve normally.
$splitImage = '<!-- wp:image --><img src="' . $token . '" ' . $price . 'alt="Product"><!-- /wp:image -->';
$resolvedImage = '<!-- wp:image {"id":42} --><img src="' . $url . '" ' . $price . 'alt="Product"><!-- /wp:image -->';

$failures = array();
foreach (array('same count', 'extra copy', 'missing copy') as $case) {
    try {
        $candidate = $plan;
        if ('missing copy' === $case) {
            // The standalone parser preserves the full document as freeform
            // after an invalid delimiter, but normalizes the isolated anchor.
            $search = str_replace('Price', 'Total', $alternate);
            $canonical = '<!-- wp:invalid {bad} /-->' . $price . $search;
            $expected = str_replace($token, $url, $original . $canonical);
            $occurrence = 1;
        } else {
            $prefix = 'extra copy' === $case ? $alternate : '';
            $canonical = $price . $prefix . $splitImage;
            $expected = WordPressSitePlanResolver::resolveMarkup($original, array($token => $url), $context['attachment_resolutions']) . $price . ('' === $prefix ? '' : $price) . $resolvedImage;
            $search = $price;
            $occurrence = 2;
        }
        $canonical = $original . $canonical;
        $candidate['pages'][0]['canonical_block_markup'] = $canonical;
        $candidate['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($canonical);
        $entities = array(array('id' => 'product-1', 'bindings' => array($binding($search, $occurrence))));
        // Prove the resolver keeps a working binding, even when its match count
        // changes, and distinguish losing one binding from losing the last one.
        if ('missing copy' === $case) $entities[] = array('id' => 'product-2', 'bindings' => array($binding($price, 1)));
        else $entities[0]['bindings'][] = $binding($price, 1);
        $payload = array('schema' => 'generic/products/v1', 'entities' => $entities);
        if ('extra copy' === $case) {
            $manifest = RuntimeEntityManifest::fromEntities($payload['schema'], $entities);
            $payload = $manifest['payload'];
            $candidate['runtime_entity_records'] = $manifest['records'];
        }
        $candidate['runtime_declarations'] = RuntimeDeclarations::normalizeList(array(array(
            'kind' => 'entity_collection', 'type' => 'products', 'source_path' => 'data/products.json', 'payload' => $payload,
        )));
        $candidate['plan_identity'] = WordPressSitePlan::planIdentity($candidate);
        $resolved = (new WordPressSitePlanResolver())->resolve($candidate, $context);
        $assert($expected === $resolved['pages'][0]['resolved_block_markup'], 'Resolution must not change the page to accommodate a binding.');
        $assert($candidate['plan_identity'] === $resolved['plan_identity'], 'Resolution must retain the canonical plan identity.');
        $entities = ('extra copy' === $case ? $resolved['runtime_entity_resolution'][0] : $resolved['runtime_declarations'][0]['payload'])['entities'];
        $bindings = $entities[0]['bindings'];
        $working = $binding($price, 1);
        $working['position'] = array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => $originalBlockCount + ('missing copy' === $case ? 1 : 0), 'offset' => strpos($expected, $price), 'length' => strlen($price));
        $retained = 'missing copy' === $case ? $entities[1]['bindings'][0] : $bindings[count($bindings) - 1];
        $assert(RuntimeDeclarations::canonical($working) === RuntimeDeclarations::canonical($retained), 'The working offset must keep exactly its result.');
        $findings = array_values(array_filter($resolved['diagnostics'], static fn(array $row): bool => 'runtime_binding_resolved_anchor_detached' === $row['code']));
        if ('same count' === $case) {
            $moved = $bindings[0];
            $assert(2 === count($bindings) && 2 === $moved['occurrence'] && $price === $moved['search_block_markup'] && array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => $working['position']['block_index'] + 2, 'offset' => strrpos($expected, $price), 'length' => strlen($price)) == $moved['position'], 'The second exact block must be recovered with its resolved position.');
            $assert(array() === $findings, 'Recovery is not an error.');
        } else {
            $assert(array_is_list($bindings) && ('missing copy' === $case ? 0 : 1) === count($bindings) && 'product-1' === $entities[0]['id'], 'Only the detached binding must be dropped.');
            $assert(1 === count($findings) && 'error' === $findings[0]['severity'] && 'index.html' === $findings[0]['source_path'] && 'product-1' === $findings[0]['entity_id'] && 'core/paragraph' === $findings[0]['block_name'], 'The finding must identify the detached anchor.');
        }
    } catch (Throwable $error) {
        $failures[] = $case . ': ' . $error->getMessage();
    }
}
if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));
echo "resolved-binding-anchor passed\n";
