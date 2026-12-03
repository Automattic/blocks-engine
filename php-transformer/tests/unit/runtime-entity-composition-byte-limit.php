<?php
declare(strict_types=1);

ini_set('memory_limit', '1G');
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) { ++$failures; fwrite(STDERR, "FAIL: {$message}\n"); }
};
$collection = static fn (array $entities): array => array('kind' => 'entity_collection', 'type' => 'widgets', 'source_path' => 'index.html', 'payload' => array('schema' => 'example/widgets/v1', 'entities' => $entities));

// A list holding an entity no record can carry is dropped with a finding
// instead of failing the plan; nothing oversized reaches the record store.
$factored = RuntimeDeclarations::factor(array($collection(array(array('id' => 'small'), array('id' => 'large', 'text' => str_repeat('x', RuntimeDeclarations::MAX_PAYLOAD_BYTES + 1))))));
$assert(array() === $factored['declarations'] && array() === $factored['entity_records'] && 1 === count($factored['diagnostics']), 'factor drops a list whose entity no record can carry.');

// Representable entities move into bounded entity records without loss.
$bounded = array(array('id' => 'small'), array('id' => 'one', 'text' => str_repeat('x', 3000000)), array('id' => 'two', 'text' => str_repeat('y', 3000000)));
$factored = RuntimeDeclarations::factor(array($collection($bounded)));
$assert(RuntimeEntityManifest::SCHEMA === ($factored['declarations'][0]['payload']['schema'] ?? null) && array() === $factored['diagnostics'], 'Representable entities move into an entity manifest.');
$assert($bounded === RuntimeEntityManifest::resolve($factored['declarations'][0]['payload'], $factored['entity_records']), 'Factoring preserves representable entities.');

// A binding whose own anchor block no record can carry drops its entity.
$screened = RuntimeEntityManifest::screenEntities(array(array('id' => 'huge', 'bindings' => array(array('schema' => 'generic/block-binding/v1', 'role' => 'commerce_collection', 'source_path' => 'index.html', 'search_block_markup' => str_repeat('x', RuntimeDeclarations::MAX_PAYLOAD_BYTES), 'occurrence' => 1)))), 'example/widgets/v1', 'index.html');
$assert(array() === $screened['entities'] && 'runtime_entity_exceeds_byte_limit' === ($screened['diagnostics'][0]['reason_code'] ?? null), 'An entity whose anchor block exceeds a record is dropped.');

// Collections listing the same block each carry its anchor record; the
// compiler combines their records and every entity still resolves whole.
$shared = static fn (string $id): array => array('id' => $id, 'bindings' => array(array('schema' => 'generic/block-binding/v1', 'role' => 'commerce_collection', 'source_path' => 'shop.html', 'search_block_markup' => '<!-- wp:group --><div class="wp-block-group">Listing</div><!-- /wp:group -->', 'occurrence' => 1)));
$products = RuntimeEntityManifest::fromEntities('example/products/v1', array($shared('product')));
$grids = RuntimeEntityManifest::fromEntities('example/grids/v1', array($shared('grid')));
try {
    $assert(array(RuntimeDeclarations::canonical($shared('grid'))) === RuntimeEntityManifest::resolve(RuntimeDeclarations::canonical($grids['payload']), array_merge($products['records'], $grids['records'])), 'Collections sharing an anchor block combine their records.');
} catch (InvalidArgumentException $error) {
    $assert(false, 'Collections sharing an anchor block combine their records: ' . $error->getMessage());
}

// Recompose a real compiler envelope. A product listed in many collections
// binds each listing's whole block, and each listing binds every member: the
// product's anchors together exceed one record, though each listing fits.
$files = array();
foreach (array('index.html', 'shop.html', 'sale.html') as $page => $path) {
    $html = '<main>';
    for ($listing = 0; $listing < 4; ++$listing) $html .= '<p>' . str_repeat("Listing {$page}-{$listing} neutral content. ", 17000) . '</p>';
    $files[$path] = $html . '</main>';
}
$envelope = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
$binding = static fn (string $path, string $anchor): array => array('schema' => 'generic/block-binding/v1', 'role' => 'commerce_collection', 'source_path' => $path, 'search_block_markup' => $anchor, 'occurrence' => 1);
$anchors = array(); $listed = array(); $entities = array();
foreach ($envelope['source_reports']['wordpress_site_plan']['pages'] as $page) {
    preg_match_all('/<!-- wp:paragraph.*?<!-- \/wp:paragraph -->/s', $page['canonical_block_markup'], $paragraphs);
    foreach ($paragraphs[0] as $anchor) {
        $anchors[] = $anchor;
        $listed[] = $binding($page['source_path'], $anchor);
        $entities[] = array('id' => 'member-' . count($entities), 'bindings' => array($binding($page['source_path'], $anchor)));
    }
}
array_unshift($entities, array('id' => 'listed-everywhere', 'bindings' => $listed));
$assert(12 === count($anchors) && strlen(RuntimeDeclarations::canonicalJson($listed)) > RuntimeDeclarations::MAX_PAYLOAD_BYTES, 'The listed product binds more than 5 MiB of listing markup.');
$envelope['source_reports']['compiled_site']['runtime_declarations'] = array($collection($entities));
$envelope['source_reports']['compiled_site']['runtime_records'] = array();
$envelope['source_reports']['compiled_site']['runtime_entity_records'] = array();
try {
    $composed = (new WordPressSitePlan())->fromResult($envelope);
    WordPressSitePlan::assertValid($composed);
    $assert(array() === array_filter($composed['diagnostics'], static fn (array $row): bool => 'runtime_entity_dropped' === ($row['code'] ?? null)), 'No listed product is dropped.');
    $kept = array();
    foreach (RuntimeDeclarations::materialize($composed['runtime_declarations'], $composed['runtime_records']) as $declaration) {
        if ('widgets' !== ($declaration['type'] ?? null)) continue;
        $kept = RuntimeEntityManifest::SCHEMA === $declaration['payload']['schema'] ? RuntimeEntityManifest::resolve($declaration['payload'], $composed['runtime_entity_records']) : $declaration['payload']['entities'];
    }
    $byId = array_column($kept, null, 'id');
    $assert($anchors === array_column($byId['listed-everywhere']['bindings'] ?? array(), 'search_block_markup'), 'The listed product resolves with every listing anchor whole.');
    $assert($anchors[5] === ($byId['member-5']['bindings'][0]['search_block_markup'] ?? null), 'A listing member resolves with its listing anchor.');
    $stored = strlen(RuntimeDeclarations::canonicalJson($composed['runtime_entity_records']));
    $assert($stored < 2 * strlen(implode('', $anchors)), "Each listing anchor is stored once, not once per member ({$stored} bytes).");
} catch (InvalidArgumentException $error) {
    $assert(false, 'Composition remains valid: ' . $error->getMessage());
}
// Oversized metadata degrades to a dropped declaration with a finding; the
// declaration count bound still fails closed.
$oversized = array(array('kind' => 'dependency', 'capability' => 'widget', 'source_path' => 'index.html', 'payload' => array('schema' => 'example/metadata/v1', 'text' => str_repeat('x', RuntimeDeclarations::MAX_TOTAL_DECLARATION_BYTES - 128))));
$factored = RuntimeDeclarations::factor($oversized);
$assert(array() === $factored['declarations'] && 'runtime_declaration_dropped' === ($factored['diagnostics'][0]['code'] ?? null), 'Oversized metadata is dropped with a finding.');
try {
    RuntimeDeclarations::normalizeForComposition(array_fill(0, 101, $collection(array(array('id' => 'small')))));
    $assert(false, 'The declaration count bound fails closed.');
} catch (InvalidArgumentException $error) {
    $assert(str_contains($error->getMessage(), 'bounded ordered collection'), 'The declaration count bound fails closed: ' . $error->getMessage());
}
if ($failures) exit(1);
echo "runtime entity composition byte limit passed\n";
