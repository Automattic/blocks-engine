<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/support/ResolvedPlanProjection.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\FontPresetReads;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Contract\ConversionFindingContract;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\BindingAnchors;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentIdentity;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanInput;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentIdentityException;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ValidationException;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetReferenceCanonicalizer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\MissingMediaRecovery;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };
// Stylesheet values equal to a preset read its variable with the source value
// as fallback; this reads such CSS back as the source wrote it.
$sourceCss = static fn(string $css): string => (string) preg_replace('/var\(--wp--preset--[a-z0-9-]+,([^()]*)\)/', '$1', $css);
$eventJson = static fn(array $event): string => '<script type="application/ld+json">' . json_encode($event, JSON_THROW_ON_ERROR) . '</script><main><h1>Event</h1></main>';
$event = static fn(string $start, string $end): array => array('@context' => 'https://schema.org', '@type' => 'Event', 'name' => 'Community gathering', 'description' => 'Neighbors meet for the evening.', 'startDate' => $start, 'endDate' => $end, 'location' => array('@type' => 'Place', 'name' => 'Town Hall', 'address' => array('streetAddress' => '1 Main St', 'addressLocality' => 'Springfield')), 'image' => 'https://example.test/event.jpg');
$eventArtifact = array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<main>Home</main>',
    array('path' => 'events/old.html', 'content' => $eventJson($event('2020-02-01T10:00:00-05:00', '2020-02-01T12:00:00-05:00')), 'metadata' => array('route_path' => '/calendar/old')),
    'events/future.html' => $eventJson(array('@context' => 'https://schema.org', '@graph' => array($event('2032-08-01T10:00:00+02:00', '2032-08-01T11:00:00+02:00')))),
    'events/portable.html' => $eventJson(array_replace($event('2032-08-01T12:00:00+02:00', '2032-08-01T13:00:00+02:00'), array('image' => array('@type' => 'ImageObject', 'url' => '/media/event-image.avif')))),
    'events/minimal.html' => $eventJson(array('@context' => 'https://schema.org', '@type' => 'Event', 'name' => 'Virtual gathering', 'startDate' => '2032-08-02T10:00:00+02:00', 'endDate' => '2032-08-02T11:00:00+02:00')),
    'media/event-image.avif' => 'portable image bytes',
    'events/plain.html' => '<main><h1>Not an event</h1></main>',
    'events/broken.html' => $eventJson($event('2032-02-30T10:00:00+02:00', '2032-02-30T11:00:00+02:00')),
    'events/ambiguous.html' => $eventJson(array('@graph' => array($event('2032-08-01T10:00:00Z', '2032-08-01T11:00:00Z'), $event('2032-08-02T10:00:00Z', '2032-08-02T11:00:00Z')))),
));
$eventResult = (new ArtifactCompiler())->compile($eventArtifact)->toArray();
$eventPlan = $eventResult['source_reports']['wordpress_site_plan'];
$eventDeclarations = array_values(array_filter($eventPlan['runtime_declarations'], static fn(array $row): bool => 'events' === ($row['type'] ?? null)));
$assert(1 === count($eventDeclarations) && 'generic/events/v1' === $eventDeclarations[0]['payload']['schema'], 'Only source-backed Event JSON-LD produces a neutral events collection.');
$eventEntities = array_column($eventDeclarations[0]['payload']['entities'], null, 'source_path');
$assert(4 === count($eventEntities) && '/calendar/old' === $eventEntities['events/old.html']['source_route'] && '/events/future' === $eventEntities['events/future.html']['source_route'], 'Past and upcoming events retain their existing canonical source-page route identities.');
$assert('2020-02-01T10:00:00-05:00' === $eventEntities['events/old.html']['start_date'] && 'Town Hall' === $eventEntities['events/old.html']['venue']['name'] && '1 Main St' === $eventEntities['events/old.html']['venue']['address']['streetAddress'] && 'https://example.test/event.jpg' === $eventEntities['events/old.html']['image'] && 'Neighbors meet for the evening.' === $eventEntities['events/old.html']['description'], 'Event fields preserve offset, description, venue and image evidence.');
$assert(!isset($eventEntities['events/minimal.html']['venue']) && !isset($eventEntities['events/minimal.html']['image']) && 'Virtual gathering' === $eventEntities['events/minimal.html']['name'], 'Dated events without venue or image remain representable without invented optional fields.');
$assert('/media/event-image.avif' === $eventEntities['events/portable.html']['image'], 'Portable source-local image evidence survives event declaration.');
$eventPages = array_column($eventPlan['pages'], null, 'source_path');
$assert('blocks-engine/whole-page-candidate/v1' === ($eventPages['events/future.html']['whole_page_candidates'][0]['schema'] ?? null) && $eventEntities['events/future.html']['id'] === $eventPages['events/future.html']['whole_page_candidates'][0]['entity_id'], 'Source-backed event detail pages carry the canonical ownership candidate without caller-added metadata.');
$eventResolved = (new WordPressSitePlanResolver())->resolve($eventPlan, array('theme_uri' => 'https://example.test/theme'));
$assert($eventPages['events/future.html']['whole_page_candidates'] === array_column($eventResolved['pages'], null, 'source_path')['events/future.html']['whole_page_candidates'], 'Automatically declared event ownership survives canonical resolution.');
$homeEvent = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $eventJson($event('2032-08-01T10:00:00Z', '2032-08-01T11:00:00Z')))))->toArray()['source_reports']['wordpress_site_plan'];
$assert(!isset($homeEvent['pages'][0]['whole_page_candidates']), 'An Event mentioned on the homepage never authorizes provider takeover of the front page.');
$structuredEvent = $event('2032-08-01T10:00:00Z', '2032-08-01T11:00:00Z');
$quarantined = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => '<main>Home</main>'),
    array('path' => 'gathering.html', 'content' => '<main><h1>Community gathering</h1></main>', 'metadata' => array('structured_data' => array(array('type' => 'application/ld+json', 'data' => $structuredEvent)))),
)))->toArray()['source_reports']['wordpress_site_plan'];
$assert(isset(array_column($quarantined['pages'], null, 'source_path')['gathering.html']['whole_page_candidates']), 'Non-executable quarantined JSON-LD metadata supplies event facts after script markup is removed.');
$duplicates = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => '<main>Home</main>'),
    array('path' => 'gathering.html', 'content' => $eventJson($structuredEvent), 'metadata' => array('structured_data' => array(array('type' => 'application/ld+json', 'data' => $structuredEvent)))),
)))->toArray()['source_reports']['wordpress_site_plan'];
$assert(isset(array_column($duplicates['pages'], null, 'source_path')['gathering.html']['whole_page_candidates']), 'The same structured evidence present in markup and metadata is not falsely ambiguous.');
$eventRoutes = array_column($eventPlan['routes'], 'source_path');
$assert(!isset($eventEntities['events/plain.html'], $eventEntities['events/broken.html'], $eventEntities['events/ambiguous.html']) && count($eventRoutes) === count(array_unique($eventRoutes)) && in_array('events/plain.html', $eventRoutes, true) && in_array('events/broken.html', $eventRoutes, true), 'Malformed, ambiguous and non-event documents remain pages without inventing event entities or duplicate route owners.');
$assert(array() === array_filter($eventPlan['runtime_declarations'], static fn(array $row): bool => 'tickets' === ($row['type'] ?? null)), 'Event facts do not invent ticket entities.');
$taxonomyArtifact = require dirname(__DIR__) . '/fixtures/taxonomy/corroborated-category.php';
$taxonomyPlan = (new ArtifactCompiler())->compile($taxonomyArtifact)->toArray()['source_reports']['wordpress_site_plan'];
$fieldNotes = $taxonomyPlan['taxonomy_entities'][0] ?? array();
$assert(1 === count($taxonomyPlan['taxonomy_entities']) && 'category' === ($fieldNotes['taxonomy'] ?? null) && 'Field Notes' === ($fieldNotes['name'] ?? null), 'A captured category collection is recognized from article source metadata and reciprocal category links.');
$archivePresentation = (string) ($fieldNotes['archive']['presentation_markup'] ?? '');
$assert(array('stories/first.html', 'stories/second.html') === ($fieldNotes['membership_source_paths'] ?? null) && '/journal/category/field-notes' === ($fieldNotes['archive']['source_route'] ?? null) && str_contains($archivePresentation, '<!-- wp:query ') && str_contains($archivePresentation, '"inherit":true') && str_contains($archivePresentation, '<!-- wp:query-pagination ') && str_contains($archivePresentation, '<!-- wp:query-no-results -->'), 'Membership retains source route identity and turns captured cards into an inherited query loop with pagination and empty state.');
$nickIndexHtmlArtifact = require dirname(__DIR__) . '/fixtures/taxonomy/nick-index-html-category.php';
$nickIndexHtmlPlan = (new ArtifactCompiler())->compile($nickIndexHtmlArtifact)->toArray()['source_reports']['wordpress_site_plan'];
$nickSpeaking = $nickIndexHtmlPlan['taxonomy_entities'][0] ?? array();
$nickSpeakingMembers = array(
    'website/embracing-the-power-of-blocks/index.html',
    'website/speed-building-a-carousel-block/index.html',
    'website/useful-resources-for-curating-the-wordpress-editing-experience/index.html',
    'website/useful-resources-for-extending-wordpress-blocks/index.html',
    'website/why-i-built-my-wordcamp-us-presentation-out-of-blocks/index.html',
);
sort($nickSpeakingMembers, SORT_STRING);
$assert(
    1 === count($nickIndexHtmlPlan['taxonomy_entities'] ?? array())
    && 'speaking' === ($nickSpeaking['slug'] ?? null)
    && '/writing/category/speaking' === ($nickSpeaking['archive']['source_route'] ?? null)
    && $nickSpeakingMembers === ($nickSpeaking['membership_source_paths'] ?? null),
    'The retained Nick capture href shape with explicit index.html aliases resolves through the compiled source-route table and proves exactly its five reciprocal Speaking members.'
);
$nickHeadAsset = array_values(array_filter($nickIndexHtmlPlan['assets'], static fn(array $asset): bool => 1 === count(array_filter($asset['references'] ?? array(), static fn(array $reference): bool => 'website/writing/category/speaking/index.html' === ($reference['source_path'] ?? null) && 'link:nth-of-type(1)' === ($reference['selector'] ?? null)))));
$assert(
    1 === count($nickHeadAsset)
    && in_array('website/writing/category/speaking/index.html', array_column($nickHeadAsset[0]['scopes'] ?? array(), 'source_path'), true),
    'A proven native archive keeps its page-scoped source head stylesheet as a scoped theme enqueue.'
);
$paginatedTaxonomyArtifact = require dirname(__DIR__) . '/fixtures/taxonomy/corroborated-category.php';
$paginatedTaxonomyArtifact['files'][] = array('path' => 'archives/field-notes-page-two.html', 'content' => '<header><p>Shared header</p></header><main><h1>Field Notes</h1><article><h2><a href="/stories/third">Third story</a></h2><p>Third summary.</p></article><article><h2><a href="/stories/fourth">Fourth story</a></h2><p>Fourth summary.</p></article></main><footer><p>Shared footer</p></footer>', 'metadata' => array('route_path' => '/journal/category/field-notes/page/2'));
foreach (array('third', 'fourth') as $story) $paginatedTaxonomyArtifact['files'][] = array('path' => 'stories/' . $story . '.html', 'content' => '<header><p>Shared header</p></header><article><h1>' . ucfirst($story) . ' story</h1><p>Full story.</p><a href="/journal/category/field-notes">Field Notes</a></article><footer><p>Shared footer</p></footer>', 'metadata' => array('post_type' => 'post'));
$paginatedTaxonomyPlan = (new ArtifactCompiler())->compile($paginatedTaxonomyArtifact)->toArray()['source_reports']['wordpress_site_plan'];
$paginatedTerm = $paginatedTaxonomyPlan['taxonomy_entities'][0] ?? array();
$paginatedPageSources = array_column($paginatedTaxonomyPlan['pages'], 'source_path');
$paginatedSourcePaths = array_column($paginatedTaxonomyPlan['source']['source_documents'] ?? array(), 'source_path');
$assert(array('stories/first.html', 'stories/fourth.html', 'stories/second.html', 'stories/third.html') === ($paginatedTerm['membership_source_paths'] ?? null) && in_array('archives/field-notes-page-two.html', $paginatedSourcePaths, true) && !in_array('archives/field-notes-page-two.html', $paginatedPageSources, true) && !in_array('wordpress-site-plan/routes/journal/category/field-notes/page.html', $paginatedPageSources, true), 'Corroborated page-2 archive members join the base native term, retain source-document provenance, and create neither a page nor a synthetic page ancestor.');
$ambiguousPaginatedArtifact = $paginatedTaxonomyArtifact;
$ambiguousPaginatedArtifact['files'][] = array('path' => 'archives/other-field-notes.html', 'content' => '<header><p>Shared header</p></header><main><h1>Field Notes</h1><article><h2><a href="/stories/first">First story</a></h2><p>First summary.</p></article><article><h2><a href="/stories/second">Second story</a></h2><p>Second summary.</p></article></main><footer><p>Shared footer</p></footer>', 'metadata' => array('route_path' => '/alternate/category/field-notes'));
foreach ($ambiguousPaginatedArtifact['files'] as &$ambiguousFile) if (is_array($ambiguousFile) && str_starts_with((string) ($ambiguousFile['path'] ?? ''), 'stories/')) $ambiguousFile['content'] = str_replace('<a href="/journal/category/field-notes">Field Notes</a>', '<a href="/journal/category/field-notes">Field Notes</a><a href="/alternate/category/field-notes">Field Notes</a>', (string) $ambiguousFile['content']);
unset($ambiguousFile);
$ambiguousPaginatedPlan = (new ArtifactCompiler())->compile($ambiguousPaginatedArtifact)->toArray()['source_reports']['wordpress_site_plan'];
$assert(array() === $ambiguousPaginatedPlan['taxonomy_entities'] && !in_array('archives/field-notes-page-two.html', array_column($ambiguousPaginatedPlan['pages'], 'source_path'), true) && 2 === count(array_filter($ambiguousPaginatedPlan['diagnostics'], static fn(array $row): bool => 'wordpress_site_plan_taxonomy_archive_ambiguous_term' === ($row['code'] ?? null))), 'Duplicate corroborated term claims still reject ambiguous ownership using numbered captures, without materializing those captures.');
$insufficientPaginatedArtifact = $paginatedTaxonomyArtifact;
foreach ($insufficientPaginatedArtifact['files'] as &$insufficientFile) if (is_array($insufficientFile)) {
    if ('archives/field-notes.html' === ($insufficientFile['path'] ?? null)) $insufficientFile['content'] = str_replace('<article><h2><a href="/stories/second">Second story</a></h2><p>Second summary.</p></article>', '', (string) $insufficientFile['content']);
    if ('archives/field-notes-page-two.html' === ($insufficientFile['path'] ?? null)) $insufficientFile['content'] = str_replace(array('/stories/third', '/stories/fourth'), '/stories/first', (string) $insufficientFile['content']);
}
unset($insufficientFile);
$insufficientPaginatedPlan = (new ArtifactCompiler())->compile($insufficientPaginatedArtifact)->toArray()['source_reports']['wordpress_site_plan'];
$assert(1 === count($insufficientPaginatedPlan['taxonomy_entities']) && array('stories/first.html') === $insufficientPaginatedPlan['taxonomy_entities'][0]['membership_source_paths'] && !in_array('archives/field-notes-page-two.html', array_column($insufficientPaginatedPlan['pages'], 'source_path'), true), 'A single distinct reciprocal member proves ownership even when repeated on pagination; pagination is not an ordinary page.');
$declinedPresentationArtifact = $paginatedTaxonomyArtifact;
foreach ($declinedPresentationArtifact['files'] as &$declinedFile) if (is_array($declinedFile)) {
    if ('archives/field-notes.html' === ($declinedFile['path'] ?? null)) $declinedFile['content'] = '<main><h1>Field Notes</h1><nav><a href="/stories/first">First story</a><a href="/stories/second">Second story</a></nav></main>';
    if ('archives/field-notes-page-two.html' === ($declinedFile['path'] ?? null)) $declinedFile['content'] = '<style>.page-two-marker{color:#123456}</style><main><h1>Field Notes</h1><nav><a href="/stories/third">Third story</a><a href="/stories/fourth">Fourth story</a></nav></main>';
}
unset($declinedFile);
$declinedPresentationPlan = (new ArtifactCompiler())->compile($declinedPresentationArtifact)->toArray()['source_reports']['wordpress_site_plan'];
$declinedPageTwoHasResource = (bool) array_filter($declinedPresentationPlan['assets'], static fn(array $asset): bool => in_array('archives/field-notes-page-two.html', array_column($asset['scopes'] ?? array(), 'source_path'), true));
$assert(1 === count($declinedPresentationPlan['taxonomy_entities']) && isset($declinedPresentationPlan['taxonomy_entities'][0]['archive']['presentation_markup']) && !in_array('archives/field-notes.html', array_column($declinedPresentationPlan['pages'], 'source_path'), true) && !in_array('archives/field-notes-page-two.html', array_column($declinedPresentationPlan['pages'], 'source_path'), true) && in_array('wordpress_site_plan_taxonomy_archive_presentation_static', array_column($declinedPresentationPlan['diagnostics'], 'code'), true) && !$declinedPageTwoHasResource, 'A declined presentation keeps its captured markup and static warning without materializing archive or pagination pages.');
foreach (array($paginatedTaxonomyPlan, $ambiguousPaginatedPlan, $insufficientPaginatedPlan, $declinedPresentationPlan) as $paginationRecoveryPlan) {
    $suppression = array_values(array_filter($paginationRecoveryPlan['diagnostics'], static fn(array $row): bool => 'wordpress_site_plan_pagination_suppressed' === ($row['code'] ?? null) && 'archives/field-notes-page-two.html' === ($row['source_path'] ?? null)));
    $assert(1 === count($suppression) && '/journal/category/field-notes/page/2' === $suppression[0]['source_route'] && '/journal/category/field-notes' === $suppression[0]['parent_route'] && 'listing_pagination' === $suppression[0]['reason_code'], 'Successful and declined taxonomy proofs retain auditable pagination suppression.');
}
$assert(1 === count($taxonomyPlan['taxonomy_entities']) && array() !== array_filter($taxonomyPlan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null) && '/stories/first' === ($page['route']['path'] ?? null)), 'The route-runtime regression fixture contains both a taxonomy archive and a nested post route.');
$taxonomyBootstrap = (string) ((array_values(array_filter($taxonomyPlan['writes'], static fn(array $write): bool => 'functions.php' === ($write['target_path'] ?? null)))[0]['payload']['data'] ?? ''));
$assert(array() === array_filter(array("'request'", "'query_vars'", "'parse_query'", "'post_link'", "'term_link'", 'add_rewrite_rule', 'add_rewrite_tag', 'flush_rewrite_rules'), static fn(string $runtime): bool => str_contains($taxonomyBootstrap, $runtime)), 'A public site-plan bootstrap with nested posts and a taxonomy archive emits no route or permalink runtime.');
$assert(!str_contains($taxonomyBootstrap, 'category_base') && !str_contains($taxonomyBootstrap, 'tag_base'), 'The bootstrap never mutates global category/tag bases.');
$categoryTemplate = array_values(array_filter($taxonomyPlan['templates'], static fn(array $template): bool => 'category-field-notes' === ($template['slug'] ?? null)))[0] ?? array();
$sharedMarkup = implode("\n", array_column($taxonomyPlan['template_parts'], 'canonical_block_markup'));
$assert(str_contains((string) ($categoryTemplate['canonical_block_markup'] ?? ''), 'Field Notes') && str_contains((string) ($categoryTemplate['canonical_block_markup'] ?? ''), 'wp:query') && str_contains((string) ($categoryTemplate['canonical_block_markup'] ?? ''), '"slug":"footer"') && str_contains($sharedMarkup, 'Shared footer'), 'Category-specific template retains the shared footer shell and its captured content in the shared part tree.');
$ambiguousTaxonomyArtifact = $taxonomyArtifact;
foreach ($ambiguousTaxonomyArtifact['files'] as &$taxonomyFile) {
    if (is_array($taxonomyFile) && in_array($taxonomyFile['path'] ?? '', array('stories/first.html', 'stories/second.html'), true)) $taxonomyFile['content'] = '<article><h1>' . ('stories/first.html' === $taxonomyFile['path'] ? 'First story' : 'Second story') . '</h1><p>Story body.</p></article>';
}
unset($taxonomyFile);
$ambiguousTaxonomyPlan = (new ArtifactCompiler())->compile($ambiguousTaxonomyArtifact)->toArray()['source_reports']['wordpress_site_plan'];
$assert(array() === $ambiguousTaxonomyPlan['taxonomy_entities'] && 1 === count(array_filter($ambiguousTaxonomyPlan['diagnostics'], static fn(array $row): bool => 'wordpress_site_plan_taxonomy_archive_unproven' === ($row['code'] ?? null))), 'An archive whose articles do not link back remains explicitly unproven.');
$unsupportedSpellingArtifact = require dirname(__DIR__) . '/fixtures/taxonomy/corroborated-category.php';
foreach ($unsupportedSpellingArtifact['files'] as &$spellingFile) if (is_array($spellingFile) && 'archives/field-notes.html' === ($spellingFile['path'] ?? null)) $spellingFile['metadata']['route_path'] = '/journal/category/-field-notes';
unset($spellingFile);
$unsupportedSpellingPlan = (new ArtifactCompiler())->compile($unsupportedSpellingArtifact)->toArray()['source_reports']['wordpress_site_plan'];
$assert(array() === $unsupportedSpellingPlan['taxonomy_entities'] && 1 === count(array_filter($unsupportedSpellingPlan['diagnostics'], static fn(array $row): bool => 'wordpress_site_plan_taxonomy_archive_unsupported_spelling' === ($row['code'] ?? null))), 'A category archive whose route spelling cannot name a canonical term stays an explicit unproven diagnostic instead of constructing an entity the plan would reject.');
$ambiguousTermArtifact = require dirname(__DIR__) . '/fixtures/taxonomy/corroborated-category.php';
foreach ($ambiguousTermArtifact['files'] as $index => $termFile) if (is_array($termFile)) {
    if ('archives/field-notes.html' === ($termFile['path'] ?? null)) $termFile['metadata']['route_path'] = '/one/category/field-notes';
    if (str_starts_with((string) ($termFile['path'] ?? ''), 'stories/')) $termFile['content'] = str_replace('<a href="/journal/category/field-notes">Field Notes</a>', '<a href="/one/category/field-notes">Field Notes</a><a href="/two/category/field-notes">Field Notes</a>', (string) $termFile['content']);
    $ambiguousTermArtifact['files'][$index] = $termFile;
}
$ambiguousTermArtifact['files'][] = array('path' => 'more/field-notes.html', 'content' => '<main><h1>Field Notes</h1><article><h2><a href="/stories/first">First story</a></h2><p>First summary.</p></article><article><h2><a href="/stories/second">Second story</a></h2><p>Second summary.</p></article></main>', 'metadata' => array('route_path' => '/two/category/field-notes'));
$ambiguousTermPlan = (new ArtifactCompiler())->compile($ambiguousTermArtifact)->toArray()['source_reports']['wordpress_site_plan'];
$assert(array() === $ambiguousTermPlan['taxonomy_entities'] && 2 === count(array_filter($ambiguousTermPlan['diagnostics'], static fn(array $row): bool => 'wordpress_site_plan_taxonomy_archive_ambiguous_term' === ($row['code'] ?? null))), 'Two corroborated archives claiming one term slug both stay explicitly unproven instead of failing the whole plan.');
$originTaxonomyFiles = static function (string $backlink, string $sourceUrl = ''): array {
    $artifact = array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<main><h1>Home</h1></main>',
        array('path' => 'archives/field-notes.html', 'content' => '<main><h1>Field Notes</h1><article><h2><a href="/stories/first">First story</a></h2><p>First summary.</p></article><article><h2><a href="/stories/second">Second story</a></h2><p>Second summary.</p></article></main>', 'metadata' => array('route_path' => '/journal/category/field-notes')),
        array('path' => 'stories/first.html', 'content' => '<article><h1>First story</h1><p>Full first story.</p><a href="' . $backlink . '">Field Notes</a></article>', 'metadata' => array('post_type' => 'post')),
        array('path' => 'stories/second.html', 'content' => '<article><h1>Second story</h1><p>Full second story.</p><a href="' . $backlink . '">Field Notes</a></article>', 'metadata' => array('post_type' => 'post')),
    ));
    if ('' !== $sourceUrl) $artifact['provenance'] = array('source_url' => $sourceUrl);
    return $artifact;
};
$foreignBacklinkPlan = (new ArtifactCompiler())->compile($originTaxonomyFiles('https://mirror.example/journal/category/field-notes', 'https://source.example/'))->toArray()['source_reports']['wordpress_site_plan'];
$assert(array() === $foreignBacklinkPlan['taxonomy_entities'] && 1 === count(array_filter($foreignBacklinkPlan['diagnostics'], static fn(array $row): bool => 'wordpress_site_plan_taxonomy_archive_unproven' === ($row['code'] ?? null))), 'An unrelated external origin cannot falsely prove local category membership through a coincidental path.');
$sameOriginBacklinkPlan = (new ArtifactCompiler())->compile($originTaxonomyFiles('https://source.example/journal/category/field-notes', 'https://source.example/'))->toArray()['source_reports']['wordpress_site_plan'];
$assert(1 === count($sameOriginBacklinkPlan['taxonomy_entities']) && 'category' === ($sameOriginBacklinkPlan['taxonomy_entities'][0]['taxonomy'] ?? null), 'Absolute links on the declared source origin still corroborate local category membership.');
$noOriginBacklinkPlan = (new ArtifactCompiler())->compile($originTaxonomyFiles('https://source.example/journal/category/field-notes'))->toArray()['source_reports']['wordpress_site_plan'];
$assert(array() === $noOriginBacklinkPlan['taxonomy_entities'], 'Without a declared source origin, absolute links cannot prove local category membership.');
$throws = static function (callable $callback, string $message) use ($assert): void { try { $callback(); } catch (InvalidArgumentException) { return; } $assert(false, $message); };
$validationFailure = static function (callable $callback) use ($assert): ValidationException { try { $callback(); } catch (ValidationException $exception) { return $exception; } $assert(false, 'Expected a contextual WordPress site plan validation failure.'); };
$writeMap = static function (array $writes): array { $map = array(); foreach ($writes as $write) $map[$write['target_path']] = $write; return $map; };

$artifact = array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<!doctype html><html><head><title>Home title</title><meta CHARSET=utf-8><meta NAME=viewport CONTENT="width=device-width, initial-scale=1"><link REL=stylesheet HREF=assets/site.css integrity=sha256-test crossorigin="" referrerpolicy=no-referrer fetchpriority=high><link rel=preconnect href=https://cdn.example.test/path?x=1&y=2></head><body><header><p>Entry Header</p></header><main><img src="assets/logo.svg" srcset="assets/logo.svg 1x, assets/logo.svg 2x"><h1>Home</h1></main><footer><p>Entry Footer</p></footer><script  SRC=assets/async.js ASYNC crossorigin referrerpolicy="" fetchpriority=""></script><script src=assets/defer.js defer></script><script src=assets/both.js async defer></script><script src=assets/module.js TYPE=module></script><script src=assets/legacy.js nomodule></script><script>window.inline = true;</script></body></html>',
        'nested/about.html' => '<!doctype html><html><head><title>About title</title><link rel="stylesheet" href="../assets/site.css" as="style"></head><body><header><p>Entry Header</p></header><main><img src="../assets/logo.svg"><h1>About</h1></main><footer><p>Entry Footer</p></footer><script src="https://cdn.example.test/external.js" type="module"></script></body></html>',
        'parts/sidebar.html' => '<aside><p>Unbound Sidebar</p></aside>',
        'assets/site.css' => '@font-face{font-family:test;src:url(font.woff2)}main{background:url("logo.svg")}',
        'assets/async.js' => 'window.asyncAsset=true;',
        'assets/defer.js' => 'window.deferAsset=true;',
        'assets/both.js' => 'window.bothAsset=true;',
        'assets/module.js' => 'window.moduleAsset=true;',
        'assets/legacy.js' => 'window.legacyAsset=true;',
        'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
        'assets/font.woff2' => 'font-data',
    ),
);
$first = (new ArtifactCompiler())->compile($artifact)->toArray();
$second = (new ArtifactCompiler())->compile($artifact)->toArray();
$plan = $first['source_reports']['wordpress_site_plan'] ?? array();
$assert(array() !== $plan, 'Compiler emits a complete site plan: ' . json_encode(array($first['source_reports']['wordpress_site_plan_diagnostics'] ?? array(), $first['source_reports']['compiled_site']['template_parts'] ?? array())));
$preReportResult = $first;
unset($preReportResult['source_reports']['conversion_report'], $preReportResult['source_reports']['wordpress_site_plan']);
unset($preReportResult['metrics']['html_document_transform_count'], $preReportResult['metrics']['normalization_count'], $preReportResult['metrics']['analysis_count'], $preReportResult['metrics']['terminal_reduction_count']);
$assert($plan === (new WordPressSitePlan())->fromCompilerResult($preReportResult), 'The compiler pre-report projection retains the final canonical site plan.');
$explicitInput = WordPressSitePlanInput::fromCompilerResult($preReportResult, $preReportResult['source_reports']['core_html_fallback_evidence']);
$explicitInputResult = $preReportResult;
unset($explicitInputResult['source_reports']);
$assert($plan === (new WordPressSitePlan())->fromCompilerInput($explicitInputResult, $explicitInput), 'The compiler plan input carries every plan-required fact without source reports.');
$throws(static fn() => (new WordPressSitePlan())->fromResult($preReportResult), 'Public site-plan projection retains strict canonical conversion-report validation.');
$conflictingFallbackEvidence = $first;
$conflictingFallbackEvidence['source_reports']['core_html_fallback_evidence'] = array('boundary' => 'compiler');
$conflictingFallbackEvidence['source_reports']['conversion_report']['core_html_fallback_evidence'] = array('boundary' => 'public');
$assert(array('boundary' => 'compiler') === ((new WordPressSitePlan())->fromCompilerResult($conflictingFallbackEvidence)['quality']['core_html_fallback_evidence'] ?? null), 'The compiler-result adapter retains direct fallback evidence when public and compiler report fields differ.');
$assert(array('boundary' => 'public') === ((new WordPressSitePlan())->fromResult($conflictingFallbackEvidence)['quality']['core_html_fallback_evidence'] ?? null), 'The public-result adapter retains conversion-report fallback evidence when public and compiler report fields differ.');
$writes = $writeMap($plan['writes']);

$assert(WordPressSitePlan::SCHEMA === ($plan['schema'] ?? null), 'Compiler projects the v2 canonical WordPress site plan.');
$identity = WordPressSitePlan::planIdentity($plan);
$resolvedPlanIdentity = (new WordPressSitePlanResolver())->resolve($plan, array('theme_uri' => 'https://example.test/theme'))['plan_identity'] ?? null;
$assert(WordPressSitePlan::IDENTITY_SCHEMA === ($plan['plan_identity']['schema'] ?? null) && $identity === ($plan['plan_identity'] ?? null) && $identity === $resolvedPlanIdentity && $identity['hash'] === WordPressSitePlan::canonicalHash($plan), 'Plan exposes a self-excluding versioned identity that is retained by resolution.');
$identityMutation = $plan;
$identityMutation['plan_identity']['hash'] = str_repeat('0', 64);
$assert(WordPressSitePlan::planIdentity($identityMutation) !== $identityMutation['plan_identity'], 'Consumers can reject a stale explicit plan identity.');
$assert(isset($writes['style.css'], $writes['theme.json'], $writes['functions.php'], $writes['templates/index.html'], $writes['templates/page.html'], $writes['parts/header.html'], $writes['parts/footer.html'], $writes['parts/sidebar.html']), 'Plan declares the complete block-theme scaffold.');
$assert(str_contains((string) $writes['style.css']['payload']['data'], 'Theme Name:'), 'Theme stylesheet has a recognition header.');
$assert(str_contains((string) $writes['functions.php']['payload']['data'], "\$style['template_part_slugs'] = \$entry[5] ?? array();") && str_contains((string) $writes['functions.php']['payload']['data'], "'wp_template_part' === \$post->post_type") && str_contains((string) $writes['functions.php']['payload']['data'], "'site-editor' === \$screen->base"), 'Theme bootstrap declares post-scoped template-part and postless site-editor style admission.');
$assert(str_contains((string) $writes['functions.php']['payload']['data'], ThemeBootstrap::SOURCE_TEXT_TYPOGRAPHY), 'Theme bootstrap keeps WordPress typography off captured text.');
$textOnlyPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><p>Plain page</p></main>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$textOnlyWrites = $writeMap($textOnlyPlan['writes'] ?? array());
$assert('functions.php' === ($textOnlyPlan['theme']['bootstrap'] ?? null) && str_contains((string) ($textOnlyWrites['functions.php']['payload']['data'] ?? ''), ThemeBootstrap::SOURCE_TEXT_TYPOGRAPHY), 'A source with no assets or scripts still carries the theme text guarantee.');
$templatePartStylePlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>.hero{color:#fff}</style><header class="hero"><h1>Site title</h1><nav><a href="/">Home</a></nav></header><main><p>Page</p></main>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$templatePartStyleWrites = $writeMap($templatePartStylePlan['writes'] ?? array());
$assert(str_contains((string) ($templatePartStyleWrites['functions.php']['payload']['data'] ?? ''), "['header']"), 'Page-owned styles are admitted to an extracted template-part editor from the same source document.');
$quotedPathPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><h1>Home</h1></main>', 'website/press-release/bjarke\'s-"freedom$"-payload/index.html' => '<style media="(min-width:769px)">main{color:#123456}</style><main><h1>Payload</h1></main>', 'website/press/%245m-o\'brien/index.html' => '<style>main{color:#654321}</style><main><h1>Raised</h1></main>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$quotedPathBootstrap = (string) ($writeMap($quotedPathPlan['writes'] ?? array())['functions.php']['payload']['data'] ?? '');
try { token_get_all($quotedPathBootstrap, TOKEN_PARSE); $quotedPathBootstrapParses = '' !== $quotedPathBootstrap; } catch (ParseError) { $quotedPathBootstrapParses = false; }
$assert($quotedPathBootstrapParses, 'A captured page directory containing quote and dollar characters still yields a parseable theme bootstrap.');
$assert(str_contains($quotedPathBootstrap, "'assets/inline/" . hash('sha256', "style\0\0main{color:#123456}") . ".css'"), 'The style enqueue emits the authored asset path as an escaped PHP literal whose URL segments are percent-encoded.');
$assert(str_contains($quotedPathBootstrap, "'assets/inline/" . hash('sha256', "style\0\0main{color:#654321}") . ".css'"), 'A literal percent sequence in a captured file name is emitted as %25 so the server URL-decode round-trips onto the on-disk name.');
$assert(3 === (json_decode((string) $writes['theme.json']['payload']['data'], true)['version'] ?? null), 'Theme configuration is parseable and supported.');
$assert(true === (json_decode((string) $writes['theme.json']['payload']['data'], true)['settings']['spacing']['blockGap'] ?? null), 'Theme configuration opts into blockGap support so core honors per-block spacing.blockGap values instead of its 0.5em fallback.');
$assert(false === (json_decode((string) $writes['theme.json']['payload']['data'], true)['styles']['spacing']['blockGap'] ?? null), 'Theme configuration explicitly disables the global gap so core emits neither the 0.5em fallback nor 0-1-0 global margin rules that would clobber authored child spacing.');
$tokenArtifact = array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<style>body{color:#123456;background-color:#fefefe;font-family:Inter,sans-serif;font-size:18px;line-height:1.5;padding:24px}main{max-width:72rem}h1{color:#123456;font-size:36px}a{color:#123456}button{background-color:#123456;font-family:Inter,sans-serif}.card{color:#123456;transform:translateY(2px)}@media (max-width:600px){body{color:#abcdef}}</style><main><h1>Tokenized</h1><p class="card">Body</p></main>',
    ),
);
$tokenPlan = (new ArtifactCompiler())->compile($tokenArtifact)->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$tokenWrites = $writeMap($tokenPlan['writes'] ?? array());
$tokenTheme = json_decode((string) ($tokenWrites['theme.json']['payload']['data'] ?? ''), true);
$tokenCss = implode("\n", array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), $tokenPlan['assets'] ?? array()));
$assert(!isset($tokenTheme['styles']['color']['text']) && 'var:preset|font-family|body' === ($tokenTheme['styles']['typography']['fontFamily'] ?? null) && 'var:preset|font-size|large' === ($tokenTheme['styles']['elements']['h1']['typography']['fontSize'] ?? null) && 'var:preset|spacing|20' === ($tokenTheme['styles']['spacing']['padding'] ?? null) && '72rem' === ($tokenTheme['settings']['layout']['contentSize'] ?? null), 'Global Styles project deterministic role-named source typography, spacing, and layout presets without overriding conditional source colors.');
$tokenSlugs = array_merge(array_column($tokenTheme['settings']['color']['palette'] ?? array(), 'slug'), array_column($tokenTheme['settings']['typography']['fontFamilies'] ?? array(), 'slug'), array_column($tokenTheme['settings']['typography']['fontSizes'] ?? array(), 'slug'), array_column($tokenTheme['settings']['spacing']['spacingSizes'] ?? array(), 'slug'));
$assert(array() === array_values(array_filter($tokenSlugs, static fn(string $slug): bool => 1 === preg_match('/(?:\d[a-f]|[a-f]\d)/', $slug))), 'Generated preset slugs are already canonical across every projected group before WordPress emits CSS identifiers.');
$assert(2 === count($tokenTheme['settings']['color']['palette'] ?? array()) && str_contains($tokenCss, 'body{color:var(--wp--preset--color--contrast,#123456);font-size:') && str_contains($tokenCss, ':root body.editor-styles-wrapper{color:var(--wp--preset--color--contrast,#123456)') && str_contains($tokenCss, 'main{max-width:72rem}') && str_contains($tokenCss, '.card{color:var(--wp--preset--color--contrast,#123456);transform:translateY(2px)}') && str_contains($tokenCss, '@media (max-width:600px){body{color:#abcdef}}') && str_contains($tokenCss, '@media (max-width:600px){:root body.editor-styles-wrapper{color:#abcdef}}'), 'Theme token projection yields matching body background to Global Styles, retains source-owned conditional text color and other token fallbacks, and carries document-root presentation into the editor.');
$assert($tokenPlan === ((new ArtifactCompiler())->compile($tokenArtifact)->toArray()['source_reports']['wordpress_site_plan'] ?? null) && 1 === preg_match('#^inline/[a-f0-9]{64}\.css$#', (string) ($tokenPlan['theme']['design_token_provenance'][0]['source_path'] ?? '')) && preg_match('/^[a-f0-9]{64}$/', (string) ($tokenPlan['theme']['design_token_provenance'][0]['source_hash'] ?? null)), 'Token projection and source provenance are deterministic.');
$responsiveTypographyArtifact = array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<style>h1{font-size:3.5rem;color:#123456}@media (max-width:768px){h1{font-size:2.2rem}}</style><main><h1>Responsive title</h1></main>',
    ),
);
$responsiveTypographyPlan = (new ArtifactCompiler())->compile($responsiveTypographyArtifact)->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$responsiveTypographyWrites = $writeMap($responsiveTypographyPlan['writes'] ?? array());
$responsiveTypographyTheme = json_decode((string) ($responsiveTypographyWrites['theme.json']['payload']['data'] ?? ''), true);
$responsiveTypographyCss = implode("\n", array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), $responsiveTypographyPlan['assets'] ?? array()));
$assert(!isset($responsiveTypographyTheme['styles']['elements']['h1']['typography']['fontSize']) && 'var:preset|color|contrast' === ($responsiveTypographyTheme['styles']['elements']['h1']['color']['text'] ?? null) && str_contains($responsiveTypographyCss, 'h1{font-size:var(--wp--preset--font-size--medium,3.5rem);color:var(--wp--preset--color--contrast,#123456)}') && str_contains($responsiveTypographyCss, '@media (max-width:768px){h1{font-size:2.2rem}}'), 'Global Styles leave properties with conditional source overrides in authored CSS so responsive selectors retain their cascade while unaffected properties remain projected.');
$frontPageTemplate = ThemeTemplates::rendered($plan)['front-page'];
$indexTemplate = (string) $writes['templates/index.html']['payload']['data'];
$assert(str_contains($frontPageTemplate, '"slug":"header"') && str_contains($frontPageTemplate, '"slug":"footer"') && strpos($frontPageTemplate, '"slug":"header"') < strpos($frontPageTemplate, 'wp:post-content') && strpos($frontPageTemplate, 'wp:post-content') < strpos($frontPageTemplate, '"slug":"footer"'), 'Front-page template wraps post content between extracted header and footer parts.');
$assert(str_contains($indexTemplate, '"slug":"header"') && str_contains($indexTemplate, '"slug":"footer"') && strpos($indexTemplate, '"slug":"header"') < strpos($indexTemplate, 'wp:query') && strpos($indexTemplate, 'wp:query') < strpos($indexTemplate, '"slug":"footer"') && str_contains($indexTemplate, '"perPage":10') && str_contains($indexTemplate, '"inherit":true') && str_contains($indexTemplate, 'wp:post-template') && str_contains($indexTemplate, 'wp:post-title') && str_contains($indexTemplate, 'wp:post-excerpt') && str_contains($indexTemplate, 'wp:post-date') && str_contains($indexTemplate, 'wp:query-pagination') && str_contains($indexTemplate, 'wp:query-no-results') && !str_contains($indexTemplate, 'wp:post-content'), 'Index template is a bounded inherited native Query Loop with post cards, pagination, and no-results behavior.');
$assert(str_contains((string) $writes['templates/page.html']['payload']['data'], '"slug":"header"') && str_contains((string) $writes['templates/index.html']['payload']['data'], '"slug":"footer"') && str_contains($frontPageTemplate, '"slug":"sidebar","area":"uncategorized","tagName":"aside"'), 'Templates bind shared semantic parts with their core-supported area and wrapper tag.');
$sidebarPart = current(array_filter($plan['template_parts'], static fn(array $part): bool => 'sidebar' === ($part['slug'] ?? null)));
$assert('uncategorized' === ($sidebarPart['area'] ?? null) && 'aside' === ($sidebarPart['tag_name'] ?? null) && !str_contains(json_encode($plan['templates']), '"area":"sidebar"') && !str_contains(json_encode($plan['templates']), '"tagName":"sidebar"'), 'Sidebar template parts use WordPress core uncategorized area while retaining an aside wrapper tag.');
$pagesBySource = array(); foreach ($plan['pages'] as $page) $pagesBySource[$page['source_path']] = $page;
$assert(!str_contains((string) ($pagesBySource['index.html']['canonical_block_markup'] ?? ''), 'Entry Header') && !str_contains((string) ($pagesBySource['nested/about.html']['canonical_block_markup'] ?? ''), 'Entry Header'), 'Every proven shared shell is removed from page markup: ' . json_encode($pagesBySource));
$pageOperations = array_values(array_filter($plan['operations'], static fn(array $operation): bool => 'create_page' === ($operation['kind'] ?? null))); $readingOperations = array_values(array_filter($plan['operations'], static fn(array $operation): bool => 'site_reading' === ($operation['kind'] ?? null)));
$assert(count($pageOperations) === count($plan['pages']) && 'index.html' === ($readingOperations[0]['front_page_source_path'] ?? null) && array_keys($plan['operations']) === array_column($plan['operations'], 'order'), 'Plan declares topologically ordered page creation and deterministic front-page desired state.');
$assert(str_contains((string) ($plan['pages'][0]['canonical_block_markup'] ?? ''), '{{wordpress-site-plan:asset:'), 'Canonical page markup uses declared destination-independent references.');
$assert(!isset($plan['pages'][0]['resolved_block_markup']), 'Canonical markup is explicitly distinct from resolved markup.');
$assert(count($plan['reference_tokens']) === count($plan['assets']), 'Every asset has one deterministic resolver token.');
$assert(true === ($plan['reference_semantics']['dynamic_client_assets']['materializer_may_reject'] ?? null), 'Plan exposes dynamic client asset capability limits.');
$assert($plan === ($second['source_reports']['wordpress_site_plan'] ?? null), 'Canonical WordPress site plans are deterministic.');
$assert(true === ($plan['quality']['pass'] ?? null) && ($plan['quality']['pass'] ?? null) === ('failed' !== ($plan['quality']['status'] ?? null)), 'Quality exposes one canonical pass predicate consistent with status.');
$overDepthMarkup = array(); for ($i = 0; $i < 24; $i++) $overDepthMarkup[] = '<div style="padding:1px"><p>Editable copy ' . $i . '</p>';
for ($i = 0; $i < 24; $i++) $overDepthMarkup[] = '</div>';
$overDepthArtifact = array('entrypoint' => 'index.html', 'files' => array('index.html' => implode('', $overDepthMarkup)));
$overDepth = (new ArtifactCompiler())->compile($overDepthArtifact)->toArray();
$overDepthPolicy = $overDepth['source_reports']['editability_policy'] ?? array();
$overDepthReport = $overDepth['source_reports']['editability_report'] ?? array();
$assert('failed' !== ($overDepth['status'] ?? null) && 'passed' === ($overDepthPolicy['status'] ?? null) && 20 === ($overDepthPolicy['thresholds']['max_nesting_depth'] ?? null) && 25 === ($overDepthReport['metrics']['max_nesting_depth'] ?? null) && 25 === ($overDepthReport['documents'][0]['deepest_block']['depth'] ?? null) && 'core/paragraph' === ($overDepthReport['documents'][0]['deepest_block']['block_name'] ?? null), 'An otherwise valid depth-25 artifact is accepted while retaining its threshold, observed depth, and deepest-block evidence.');
$overDepthWithFailure = $overDepthArtifact;
$overDepthWithFailure['files']['index.html'] .= str_repeat('<div style="padding:1px">', 101) . '<p>Substantive failure</p>' . str_repeat('</div>', 101);
$pathological = (new ArtifactCompiler())->compile($overDepthWithFailure)->toArray();
$pathologicalPolicy = $pathological['source_reports']['editability_policy'] ?? array();
$assert('failed' !== ($pathological['status'] ?? null) && 'passed' === ($pathologicalPolicy['status'] ?? null) && 'required' === ($pathologicalPolicy['enforcement'] ?? null) && array() === ($pathologicalPolicy['failures'] ?? null) && 'wrapper_to_content_ratio' === ($pathologicalPolicy['findings'][0]['metric'] ?? null) && 'index.html' === ($pathologicalPolicy['findings'][0]['source_path'] ?? null) && 25 < ($pathological['source_reports']['editability_report']['metrics']['max_nesting_depth'] ?? 0) && 'success_with_warnings' === ($pathological['source_reports']['wordpress_site_plan']['quality']['status'] ?? null) && true === ($pathological['source_reports']['wordpress_site_plan']['quality']['pass'] ?? null) && 'editability_policy_degraded' === ($pathological['diagnostics'][0]['code'] ?? null) && 'index.html' === ($pathological['diagnostics'][0]['context']['source_path'] ?? null), 'An entrypoint ratio breach is retained as an attributed finding while the over-depth artifact imports successfully with warning quality evidence.');
$emptyWrapperPage = '<main><p>Kept page copy</p>' . str_repeat('<div style="display:grid"><div></div></div>', 12) . '</main>';
$degraded = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><h1>Home</h1></main>', 'noisy.html' => $emptyWrapperPage)))->toArray();
$degradedPolicy = $degraded['source_reports']['editability_policy'] ?? array();
$degradedFinding = $degradedPolicy['findings'][0] ?? array();
$degradedCodes = array_column($degraded['diagnostics'] ?? array(), 'code');
$degradedQuality = $degraded['source_reports']['wordpress_site_plan']['quality'] ?? array();
$assert('failed' !== ($degraded['status'] ?? null) && 'passed' === ($degradedPolicy['status'] ?? null) && array() === ($degradedPolicy['failures'] ?? null) && 'empty_wrapper_count' === ($degradedFinding['metric'] ?? null) && 12 === ($degradedFinding['actual'] ?? null) && 10 === ($degradedFinding['maximum'] ?? null) && 'noisy.html' === ($degradedFinding['source_path'] ?? null) && 1 <= ($degradedPolicy['finding_totals']['observed'] ?? 0) && in_array('editability_policy_degraded', $degradedCodes, true) && !in_array('editability_policy_failed', $degradedCodes, true) && true === ($degradedQuality['pass'] ?? null) && 'success_with_warnings' === ($degradedQuality['status'] ?? null) && 'noisy.html' === ($degradedQuality['editability_policy']['findings'][0]['source_path'] ?? null) && str_contains((string) json_encode($degraded['source_reports']['wordpress_site_plan']), 'Kept page copy'), 'A non-entry page with 12 empty wrappers imports and stays in the plan, carrying a per-page editability finding and its metrics in the receipt.');
$fallbackResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><svg><script>secretToken()</script><path onclick="secretHandler()" d="M0 0"></path></svg></main>')))->toArray();
$fallbackPlan = $fallbackResult['source_reports']['wordpress_site_plan'] ?? array();
$fallbackPreReportResult = $fallbackResult;
unset($fallbackPreReportResult['source_reports']['conversion_report'], $fallbackPreReportResult['source_reports']['wordpress_site_plan']);
unset($fallbackPreReportResult['metrics']['html_document_transform_count'], $fallbackPreReportResult['metrics']['normalization_count'], $fallbackPreReportResult['metrics']['analysis_count'], $fallbackPreReportResult['metrics']['terminal_reduction_count']);
$assert($fallbackPlan === (new WordPressSitePlan())->fromCompilerResult($fallbackPreReportResult), 'The compiler pre-report projection retains the canonical site plan for nonempty sanitization fallback evidence.');
$fallbackPlanEvidence = $fallbackPlan['quality']['core_html_fallback_evidence'] ?? array();
$fallbackPlanEmission = $fallbackPlanEvidence['emissions'][0] ?? array();
$assert('blocks-engine/core-html-fallback-evidence/v1' === ($fallbackPlanEvidence['schema'] ?? '') && $fallbackPlanEvidence === ($fallbackPlan['reporting']['core_html_fallback_evidence'] ?? null) && 'sanitization' === ($fallbackPlanEmission['reason'] ?? '') && 1 === ($fallbackPlanEvidence['totals']['emissions'] ?? 0) && !str_contains((string) ($fallbackPlanEmission['source_subtree']['snippet'] ?? ''), 'secretToken'), 'Site plans retain bounded, payload-safe core/html fallback evidence for matrix consumers.');
$stagedFavicon = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><html><head><link rel="icon" href="_external/images.squarespace-cdn.com/favicon.ico"></head><body><main>Home</main></body></html>', 'images.squarespace-cdn.com/favicon.ico' => 'favicon')))->toArray();
$stagedFaviconLink = $stagedFavicon['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['links'][0] ?? array();
$assert(str_starts_with((string) ($stagedFaviconLink['asset_reference'] ?? ''), WordPressSitePlan::TOKEN_PREFIX) && !isset($stagedFavicon['source_reports']['wordpress_site_plan_diagnostics']), 'Transport-prefixed external favicon URLs canonicalize to their matching artifact asset tokens.');
$stagedRootFavicon = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><html><head><link rel="icon" href="/_external/images.squarespace-cdn.com/favicon.ico"></head><body><main>Home</main></body></html>', 'images.squarespace-cdn.com/favicon.ico' => 'favicon')))->toArray();
$assert(str_starts_with((string) ($stagedRootFavicon['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['links'][0]['asset_reference'] ?? ''), WordPressSitePlan::TOKEN_PREFIX) && !isset($stagedRootFavicon['source_reports']['wordpress_site_plan_diagnostics']), 'Root-prefixed external favicon URLs canonicalize to their matching artifact asset tokens.');
$stagedImage = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><html><body><main><img src="_external/images.squarespace-cdn.com/hero.png"></main></body></html>', 'website/_external/images.squarespace-cdn.com/hero.png' => array('content_base64' => base64_encode('image'), 'mime_type' => 'image/png'))))->toArray();
$assert(str_contains((string) ($stagedImage['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? ''), WordPressSitePlan::TOKEN_PREFIX) && !isset($stagedImage['source_reports']['wordpress_site_plan_diagnostics']), 'Artifact fallback markup canonicalizes escaped JSON image asset URLs.');
$capturedLayoutHtml = '<main>' . str_repeat('<div>', 21) . '<img src="/uploads/logo.png" alt="Logo">' . str_repeat('</div>', 21) . '</main>';
$capturedLayout = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => $capturedLayoutHtml, 'website/uploads/logo.png' => array('content_base64' => base64_encode('image'), 'mime_type' => 'image/png'))))->toArray();
$capturedLayoutMarkup = (string) ($capturedLayout['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? '');
$assert(!isset($capturedLayout['source_reports']['wordpress_site_plan_diagnostics']) && str_contains($capturedLayoutMarkup, '<!-- wp:image') && str_contains($capturedLayoutMarkup, WordPressSitePlan::TOKEN_PREFIX) && !str_contains($capturedLayoutMarkup, '\\/uploads\\/logo.png'), 'Deep native media canonicalizes site-root asset URLs without a layout companion.');
$packagedLocalAssets = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    'website/index.html' => '<!doctype html><head><script src="js/main.js?build=1#run"></script></head><body><main><img src="js/main.js?image=1#hero"><img src="/js/main.js?root=1#hero"></main></body></html>',
    'website/nested/page.html' => '<main><img src="../js/main.js?nested=1#hero"></main>',
    'website/js/main.js' => 'window.main=true;',
)))->toArray();
$packagedLocalPlan = $packagedLocalAssets['source_reports']['wordpress_site_plan'] ?? array();
$packagedLocalPages = array_column($packagedLocalPlan['pages'] ?? array(), null, 'source_path');
$packagedLocalTokenRow = array_values(array_filter($packagedLocalPlan['reference_tokens'] ?? array(), static fn (array $row): bool => 'website/js/main.js' === ($row['source_path'] ?? '')))[0] ?? array();
$packagedLocalToken = $packagedLocalTokenRow['token'] ?? '';
$packagedLocalReference = WordPressSitePlan::TOKEN_PREFIX . $packagedLocalToken . '}}';
$assert(array() !== $packagedLocalPlan && !isset($packagedLocalAssets['source_reports']['wordpress_site_plan_diagnostics']) && ($packagedLocalPages['website/index.html']['document_metadata']['scripts'][0]['asset_reference'] ?? null) === $packagedLocalReference . '?build=1#run' && str_contains((string) ($packagedLocalPages['website/index.html']['canonical_block_markup'] ?? ''), '<img src="' . $packagedLocalReference . '?root=1#hero"') && str_contains((string) ($packagedLocalPages['website/nested/page.html']['canonical_block_markup'] ?? ''), $packagedLocalReference . '?nested=1#hero'), 'Packaged site-root assets canonicalize script metadata, relative and root browser references, saved block image URLs, and query/fragment suffixes from each declaring source path.');
$missingPackagedAsset = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><img src="/img/missing.png" alt="Missing"></main>', 'website/js/main.js' => 'window.main=true;')))->toArray();
$missingPackagedPlan = $missingPackagedAsset['source_reports']['wordpress_site_plan'] ?? array();
$assert(array() !== $missingPackagedPlan && str_contains((string) ($missingPackagedPlan['pages'][0]['canonical_block_markup'] ?? ''), MissingMediaRecovery::placeholderReference()) && !isset($missingPackagedAsset['source_reports']['wordpress_site_plan_diagnostics']), 'Packaged site-root media without a declared target recovers through the placeholder token rather than rejecting the plan.');
$assert('unresolved_local_browser_reference' === (static function () use ($missingPackagedAsset): ?string { try { (new WordPressSitePlan(true))->fromResult($missingPackagedAsset); } catch (ValidationException $exception) { return $exception->diagnostic()['reason'] ?? null; } return null; })(), 'Strict missing-media plans keep rejecting site-root browser references without declared targets.');
$commaSrcsetUrl = 'https://images.example.test/transform/width_25,height_25,quality_85/icon.png';
$commaSrcset = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><img src="' . $commaSrcsetUrl . '" srcset="' . $commaSrcsetUrl . ' 1x, https://images.example.test/transform/width_50,height_50,quality_85/icon.png 2x"></main>')))->toArray();
$assert(isset($commaSrcset['source_reports']['wordpress_site_plan']) && !isset($commaSrcset['source_reports']['wordpress_site_plan_diagnostics']) && str_contains((string) ($commaSrcset['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? ''), 'width_25,height_25,quality_85'), 'External srcset URLs containing transform commas remain complete browser references.');
$traversalPackagedAsset = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><img src="/../secret.svg"></main>', 'secret.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>')))->toArray();
$traversalPackagedPlan = $traversalPackagedAsset['source_reports']['wordpress_site_plan'] ?? array();
$traversalSiblingToken = array_values(array_filter($traversalPackagedPlan['reference_tokens'] ?? array(), static fn (array $row): bool => 'secret.svg' === ($row['source_path'] ?? '')))[0]['token'] ?? null;
$assert(array() !== $traversalPackagedPlan && str_contains((string) ($traversalPackagedPlan['pages'][0]['canonical_block_markup'] ?? ''), MissingMediaRecovery::placeholderReference()) && (null === $traversalSiblingToken || !str_contains((string) ($traversalPackagedPlan['pages'][0]['canonical_block_markup'] ?? ''), $traversalSiblingToken)), 'Site-root traversal recovers through the placeholder token and still cannot tokenize a sibling artifact asset.');
$encodedTraversalAsset = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><img src="..%2fsecret.svg" alt="Encoded"></main>', 'secret.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>')))->toArray();
$assert(!isset($encodedTraversalAsset['source_reports']['wordpress_site_plan']) && 'unresolved_local_browser_reference' === ($encodedTraversalAsset['source_reports']['wordpress_site_plan_diagnostics'][0]['reason'] ?? null), 'Percent-encoded separators stay an intake protection rather than recoverable missing media.');
$recipe17Artifact = (new ArtifactCompiler())->compile(array('schema' => 'blocks-engine/php-transformer/site-artifact/v1', 'entrypoint' => 'website/index.html', 'entry_path' => 'website/index.html', 'files' => array(array('path' => 'website/index.html', 'source_path' => '/fixtures/websites/17-markdown-blog-launch-site/index.html', 'type' => 'text/html', 'bytes' => 53, 'content_base64' => base64_encode('<main>Northstar Pantry</main><script src="js/main.js"></script>')), array('path' => 'website/js/main.js', 'source_path' => '/fixtures/websites/17-markdown-blog-launch-site/js/main.js', 'type' => 'application/javascript', 'bytes' => 17, 'content_base64' => base64_encode('window.main=true;')))))->toArray();
$recipe17Script = $recipe17Artifact['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['scripts'][0]['asset_reference'] ?? '';
$assert(!isset($recipe17Artifact['source_reports']['wordpress_site_plan_diagnostics']) && str_starts_with($recipe17Script, WordPressSitePlan::TOKEN_PREFIX), 'Fixture 17 recipe-shaped base64 website artifact tokenizes script metadata through its declared website asset.');
$recipe89Artifact = (new ArtifactCompiler())->compile(array('schema' => 'blocks-engine/php-transformer/site-artifact/v1', 'entrypoint' => 'website/index.html', 'entry_path' => 'website/index.html', 'files' => array(array('path' => 'website/index.html', 'source_path' => '/fixtures/websites/89-hearth-bistro/index.html', 'type' => 'text/html', 'bytes' => 94, 'content_base64' => base64_encode('<main><img src="images/hearth-fire.jpg" alt="Live oak fire in the open hearth"></main>')), array('path' => 'website/images/hearth-fire.jpg', 'source_path' => '/fixtures/websites/89-hearth-bistro/images/hearth-fire.jpg', 'type' => 'image/jpeg', 'bytes' => 5, 'content_base64' => base64_encode('image')))))->toArray();
$recipe89Markup = $recipe89Artifact['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? '';
$assert(!isset($recipe89Artifact['source_reports']['wordpress_site_plan_diagnostics']) && str_contains($recipe89Markup, WordPressSitePlan::TOKEN_PREFIX), 'Fixture 89 recipe-shaped base64 website artifact tokenizes Gutenberg image URLs when the referenced image payload is declared.');
$stagedCss = (new AssetReferenceCanonicalizer(array(array('source_path' => 'images.squarespace-cdn.com/hero.svg', 'token' => 'asset-0123456789abcdef'))))->content('main { a:url(_external/images.squarespace-cdn.com/hero.svg); b:url(/_external/images.squarespace-cdn.com/hero.svg); }', 'website/style.css');
$assert(2 === substr_count($stagedCss, WordPressSitePlan::TOKEN_PREFIX . 'asset-0123456789abcdef}}'), 'Transport-prefixed and root-prefixed external CSS URLs canonicalize to matching artifact asset tokens.');
$wrappedExternal = new AssetReferenceCanonicalizer(array(
    array('source_path' => 'website/_external/cdn.example.test/font.woff2', 'token' => 'asset-0123456789abcdef'),
    array('source_path' => 'website/assets/_external/cdn.example.test/local.woff2', 'token' => 'asset-fedcba9876543210'),
    array('source_path' => 'website/_external/cdn.example.test/local.woff2', 'token' => 'asset-0000000000000000'),
), 'website');
$wrappedEditorCss = $wrappedExternal->cssFromOrigins('@font-face{src:url(_external/cdn.example.test/font.woff2?v=1#font)}', array('website/assets/source.css', 'assets/css/editor-static-state.css'));
$assert(str_contains($wrappedEditorCss, WordPressSitePlan::TOKEN_PREFIX . 'asset-0123456789abcdef}}?v=1#font'), 'Generated editor CSS resolves a transport-prefixed asset under the declared site wrapper and preserves URL suffixes.');
$assert(WordPressSitePlan::TOKEN_PREFIX . 'asset-fedcba9876543210}}' === $wrappedExternal->reference('_external/cdn.example.test/local.woff2', 'website/assets/source.css'), 'Existing origin-relative external asset bindings precede site-root fallback.');
$assert(null === $wrappedExternal->reference('_external/cdn.example.test/missing.woff2', 'assets/css/editor.css') && null === $wrappedExternal->reference('_external/../../secret.woff2', 'assets/css/editor.css'), 'Site-root fallback neither invents undeclared assets nor escapes the wrapper.');
$entitySrcsetToken = 'asset-fedcba9876543210';
$entitySrcsetCanonicalizer = new AssetReferenceCanonicalizer(array(array('source_path' => "website/external/Happy Women's Day.jpg", 'token' => $entitySrcsetToken)), 'website');
$entitySrcset = $entitySrcsetCanonicalizer->content('<img srcset="/external/Happy%20Women&#039;s%20Day.jpg 1x">', 'website/index.html');
$jsonEntitySrcset = $entitySrcsetCanonicalizer->content('<!-- wp:blocks-engine/responsive-layout {"content":"\\u003cimg srcset=\\u0022/external/Happy%20Women\\u0026#039;s%20Day.jpg 1x\\u0022\\u003e"} /-->', 'website/index.html');
$assert(str_contains($entitySrcset, WordPressSitePlan::TOKEN_PREFIX . $entitySrcsetToken . '}} 1x') && str_contains($jsonEntitySrcset, WordPressSitePlan::TOKEN_PREFIX . $entitySrcsetToken . '}} 1x'), 'HTML- and JSON-entity-escaped srcset paths canonicalize to declared assets without changing candidate descriptors.');
$actualCaptureCard = '<button class="card "><div class="card-img" style="background-image:url(\'/media/67daecf865bb2a66ee12febb_Consolatrices-33-1-min.jpg\')"><span class="badge type-evenement">Événement</span></div><div class="card-body"><span class="card-date">20 octobre 2026</span><h3 class="card-title">Vente de crucifix</h3></div></button>';
$cardDocument = new DOMDocument();
$cardDocument->loadHTML('<?xml encoding="utf-8" ?><body>' . $actualCaptureCard . '</body>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
$sourceCard = $cardDocument->getElementsByTagName('button')->item(0);
$buttonGenerator = new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator();
$cardAttributesModel = array('contentParts' => $sourceCard instanceof DOMElement ? $buttonGenerator::contentParts($sourceCard) : array());
$actualCaptureCard = '<!-- wp:ssi-imported-site/authored-button ' . json_encode($cardAttributesModel, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' -->' . $buttonGenerator->markup($cardAttributesModel) . '<!-- /wp:ssi-imported-site/authored-button -->';
$cardAssetToken = 'asset-2092c4d1f0a00001';
$cardCanonicalizer = new AssetReferenceCanonicalizer(array(array('source_path' => 'website/media/67daecf865bb2a66ee12febb_Consolatrices-33-1-min.jpg', 'token' => $cardAssetToken)), 'website');
$localizedCard = $cardCanonicalizer->content($actualCaptureCard, 'website/actualites/index.html');
$cardAttributes = json_decode((string) (preg_match('~<!-- wp:ssi-imported-site/authored-button (\{.*?\}) -->~', $localizedCard, $cardComment) ? $cardComment[1] : ''), true);
$cardSaveStyle = $cardAttributes['contentParts'][0]['attributes']['style'] ?? '';
$assert(is_string($cardSaveStyle) && str_contains($cardSaveStyle, WordPressSitePlan::TOKEN_PREFIX . $cardAssetToken . '}}') && 2 === substr_count($localizedCard, WordPressSitePlan::TOKEN_PREFIX . $cardAssetToken . '}}') && str_contains(implode('', $buttonGenerator->assets('ssi-imported-site')), "replace( /'/g, '&#039;' )"), 'Real /actualites event-card markup localizes the authored-button save() style attribute and its rendered HTML consistently.');
$escapedStyleCanonicalizer = new AssetReferenceCanonicalizer($plan['reference_tokens']);
$escapedStyleToken = $escapedStyleCanonicalizer->reference('assets/logo.svg', 'index.html');
$escapedQuoteStyle = $escapedStyleCanonicalizer->content('<!-- wp:blocks-engine/collection {"content":"<div title=\\"Fish &amp; Chips\\" style=\\"background-image:url(&quot;assets/logo.svg&quot;)\\"></div>"} /-->', 'index.html');
$escapedUnicodeStyle = $escapedStyleCanonicalizer->content('<!-- wp:blocks-engine/collection {"content":"<div style=\\u0022background-image:url(assets/logo.svg)\\u0022></div>"} /-->', 'index.html');
$escapedUnicodeEntityStyle = $escapedStyleCanonicalizer->content('<!-- wp:blocks-engine/collection {"content":"\\u003cdiv style=\\u0022background-image:url(\\u0026quot;assets/logo.svg\\u0026quot;)\\u0022\\u003e\\u003c/div\\u003e"} /-->', 'index.html');
$escapedUnicodeQuoteStyle = $escapedStyleCanonicalizer->content('<!-- wp:blocks-engine/collection {"content":"\\u003cdiv style=\'background-image:url(\\u0022assets/logo.svg\\u0022);\'\\u003e\\u003c/div\\u003e"} /-->', 'index.html');
$escapedCompanionPlan = $plan;
$escapedCompanionPlan['pages'][0]['canonical_block_markup'] .= $escapedQuoteStyle;
$escapedCompanionPlan['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($escapedCompanionPlan['pages'][0]['canonical_block_markup']);
$escapedCompanionPlan['plan_identity'] = WordPressSitePlan::planIdentity($escapedCompanionPlan);
WordPressSitePlan::assertValid($escapedCompanionPlan);
$assert(is_string($escapedStyleToken) && 1 === substr_count($escapedQuoteStyle, $escapedStyleToken) && 1 === substr_count($escapedUnicodeStyle, $escapedStyleToken) && 1 === substr_count($escapedUnicodeEntityStyle, $escapedStyleToken) && 1 === substr_count($escapedUnicodeQuoteStyle, $escapedStyleToken) && str_contains($escapedQuoteStyle, 'Fish &amp; Chips') && str_contains($escapedQuoteStyle, 'url(&quot;' . $escapedStyleToken . '&quot;)') && str_contains($escapedUnicodeEntityStyle, 'url(\\u0026quot;' . $escapedStyleToken . '\\u0026quot;)') && !str_contains($escapedQuoteStyle, 'assets/logo.svg') && !str_contains($escapedUnicodeStyle, 'assets/logo.svg') && !str_contains($escapedUnicodeEntityStyle, 'assets/logo.svg') && !str_contains($escapedUnicodeQuoteStyle, 'assets/logo.svg'), 'Entity-quoted CSS URLs in escaped companion content canonicalize through declared assets across HTML and JSON escaping without changing ordinary HTML entities.');
$emptyStylesheet = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><link rel="stylesheet" href="assets/empty.css"></head><body><main>Home</main></body></html>', 'assets/empty.css' => array('content' => '', 'mime_type' => 'text/css'))))->toArray();
$emptyPlan = $emptyStylesheet['source_reports']['wordpress_site_plan'] ?? array(); $emptyWrites = $writeMap($emptyPlan['writes'] ?? array());
$assert(array() !== $emptyPlan && !isset($emptyStylesheet['source_reports']['wordpress_site_plan_diagnostics']) && '' === ($emptyWrites['assets/assets/empty.css']['payload']['data'] ?? null) && true === (static function () use ($emptyPlan): bool { WordPressSitePlan::assertValid($emptyPlan); return true; })(), 'Explicit empty CSS artifacts retain a self-contained token and zero-byte write.');
$unresolvedFavicon = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><html><head><link rel="icon" href="_external/images.squarespace-cdn.com/favicon.ico"></head><body><main>Home</main></body></html>')))->toArray();
$faviconPlan = $unresolvedFavicon['source_reports']['wordpress_site_plan'] ?? array();
$faviconOmissions = array_values(array_filter($faviconPlan['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'wordpress_site_plan_omitted_link_declaration' === ($diagnostic['code'] ?? null)));
$assert(array() !== $faviconPlan && 'failed' !== $unresolvedFavicon['status'] && !isset($unresolvedFavicon['source_reports']['wordpress_site_plan_diagnostics']) && array() === ($faviconPlan['pages'][0]['document_metadata']['links'] ?? null) && 1 === count($faviconOmissions) && 'warning' === $faviconOmissions[0]['severity'] && 'website/index.html' === $faviconOmissions[0]['source_path'] && 'icon' === $faviconOmissions[0]['rel'] && '_external/images.squarespace-cdn.com/favicon.ico' === $faviconOmissions[0]['value'] && 'unresolved_local_url' === $faviconOmissions[0]['reason_code'], 'An unresolved favicon is omitted and reported as a bounded warning instead of failing the plan.');
$unresolvedScript = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><html><head><script src="_external/cdn.example.test/app.js"></script></head><body><main>Home</main></body></html>')))->toArray();
$scriptDiagnostic = $unresolvedScript['source_reports']['wordpress_site_plan_diagnostics'][0] ?? array();
$assert(!isset($unresolvedScript['source_reports']['wordpress_site_plan']) && 'wordpress_site_plan_invalid_declaration' === ($scriptDiagnostic['code'] ?? null) && 'website/index.html' === ($scriptDiagnostic['source_path'] ?? null) && 'page' === ($scriptDiagnostic['document_kind'] ?? null) && 'script' === ($scriptDiagnostic['declaration_kind'] ?? null) && 0 === ($scriptDiagnostic['declaration_index'] ?? null) && 'unresolved_local_url' === ($scriptDiagnostic['reason'] ?? null) && '_external/cdn.example.test/app.js' === ($scriptDiagnostic['fields']['url'] ?? null) && strlen(json_encode($scriptDiagnostic['fields'])) < 512, 'Compiler emits bounded SSI-facing diagnostics for an unresolved local script, which still fails closed.');
$feedDiscovery = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><html><head><link rel="alternate" type="application/atom+xml" href="/blogs/news.atom"><link rel="alternate feed" type="application/rss+xml" href="feeds/news.rss"><link rel="alternate" type="application/feed+json" href="https://example.test/feed.json"><link rel="stylesheet" href="assets/site.css"></head><body><main>Home</main></body></html>', 'website/assets/site.css' => 'body{}')))->toArray();
$feedLinks = $feedDiscovery['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['links'] ?? array();
$assert(!isset($feedDiscovery['source_reports']['wordpress_site_plan_diagnostics']) && 2 === count($feedLinks) && array(0, 1) === array_column($feedLinks, 'order') && 'https://example.test/feed.json' === ($feedLinks[0]['url'] ?? null) && str_starts_with((string) ($feedLinks[1]['asset_reference'] ?? ''), WordPressSitePlan::TOKEN_PREFIX), 'Unresolved optional Atom and RSS discovery links are omitted while explicit feeds and rendering-critical stylesheet assets remain declared.');
$resourceHints = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><html><head><link rel="prefetch" as="script" href="/_next/static/chunks/missing.js"><link rel="modulepreload" href="assets/missing-module.js"><link rel="prefetch" as="script" href="assets/captured.js"><link rel="stylesheet preload" href="assets/site.css"></head><body><main>Home</main></body></html>', 'website/assets/captured.js' => 'window.captured=true;', 'website/assets/site.css' => 'body{}')))->toArray();
$resourceHintLinks = $resourceHints['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['links'] ?? array();
$assert(!isset($resourceHints['source_reports']['wordpress_site_plan_diagnostics']) && 2 === count($resourceHintLinks) && array(0, 1) === array_column($resourceHintLinks, 'order') && 'prefetch' === ($resourceHintLinks[0]['rel'] ?? null) && str_starts_with((string) ($resourceHintLinks[0]['asset_reference'] ?? ''), WordPressSitePlan::TOKEN_PREFIX) && 'stylesheet preload' === ($resourceHintLinks[1]['rel'] ?? null) && str_starts_with((string) ($resourceHintLinks[1]['asset_reference'] ?? ''), WordPressSitePlan::TOKEN_PREFIX), 'Unresolved optional resource hints are omitted while captured hints and links carrying required relations remain declared.');
$manifestLink = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><html><head><link rel="manifest" href="/manifest.webmanifest"><link rel="stylesheet" href="assets/site.css"></head><body><main>Home</main></body></html>', 'website/assets/site.css' => 'body{}')))->toArray();
$manifestLinks = $manifestLink['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['links'] ?? array();
$assert(!isset($manifestLink['source_reports']['wordpress_site_plan_diagnostics']) && 1 === count($manifestLinks) && 'stylesheet' === ($manifestLinks[0]['rel'] ?? null) && str_starts_with((string) ($manifestLinks[0]['asset_reference'] ?? ''), WordPressSitePlan::TOKEN_PREFIX), 'Unresolved optional web app manifests are omitted without weakening required stylesheet declarations.');
$vendorLink = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><html><head><link rel="ucp" href="/.well-known/ucp" version="2026-08-25"><link rel="stylesheet" href="assets/site.css"></head><body><main>Home</main></body></html>', 'website/assets/site.css' => 'body{}')))->toArray();
$vendorLinks = $vendorLink['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['links'] ?? array();
$assert(!isset($vendorLink['source_reports']['wordpress_site_plan_diagnostics']) && 1 === count($vendorLinks) && 'stylesheet' === ($vendorLinks[0]['rel'] ?? null), 'An unresolved vendor discovery link (a non-HTML rel such as ucp) is omitted without weakening required declarations.');
$unresolvedStylesheet = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><html><head><link rel="stylesheet" href="assets/missing.css"></head><body><main>Home</main></body></html>')))->toArray();
$stylesheetOmissions = array_values(array_filter($unresolvedStylesheet['source_reports']['wordpress_site_plan']['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'wordpress_site_plan_omitted_link_declaration' === ($diagnostic['code'] ?? null)));
$assert(isset($unresolvedStylesheet['source_reports']['wordpress_site_plan']) && !isset($unresolvedStylesheet['source_reports']['wordpress_site_plan_diagnostics']) && 1 === count($stylesheetOmissions) && 'stylesheet' === $stylesheetOmissions[0]['rel'] && 'warning' === $stylesheetOmissions[0]['severity'], 'An unresolved stylesheet link is omitted with a warning instead of failing the plan.');
$changedContent = $artifact; $changedContent['files']['index.html'] = str_replace('<h1>Home</h1>', '<h1>Updated Home</h1>', $changedContent['files']['index.html']); $changedPlan = (new ArtifactCompiler())->compile($changedContent)->toArray()['source_reports']['wordpress_site_plan'];
$changedPages = array(); foreach ($changedPlan['pages'] as $page) $changedPages[$page['source_path']] = $page;
$assert(($pagesBySource['index.html']['reconciliation_identity'] ?? null) === ($changedPages['index.html']['reconciliation_identity'] ?? null) && ($pagesBySource['index.html']['content_hash'] ?? null) !== ($changedPages['index.html']['content_hash'] ?? null), 'Page reconciliation identity is stable across changed content while content_hash detects the change.');
$assert(count(array_unique(array_column($plan['writes'], 'reconciliation_identity'))) === count($plan['writes']) && count(array_unique(array_column($plan['assets'], 'reconciliation_identity'))) === count($plan['assets']) && isset($plan['templates'][0]['content_hash'], $plan['template_parts'][0]['content_hash']), 'Writes, assets, templates, and parts expose distinct stable identities and change hashes.');
$declaredArtifact = array('entrypoint' => 'index.html', 'runtime_declarations' => array(array('kind' => 'entity_collection', 'type' => 'record', 'source_path' => 'data/records.json', 'payload' => array('schema' => 'generic/entity-collection/v1', 'entities' => array(array('id' => 'a')))), array('kind' => 'dependency', 'capability' => 'catalog', 'source_path' => 'runtime/catalog.json', 'required_for' => array('entity_collection:record'))), 'files' => array('index.html' => '<main>Declared</main>'));
$declaredResult = (new ArtifactCompiler())->compile($declaredArtifact)->toArray(); $declaredPlan = $declaredResult['source_reports']['wordpress_site_plan'];
$assert($declaredPlan['runtime_declarations'] === $declaredResult['source_reports']['compiled_site']['runtime_declarations'] && $declaredPlan['runtime_declarations'] === (new WordPressSitePlanResolver())->resolve($declaredPlan, array('theme_uri' => 'https://example.test/theme'))['runtime_declarations'], 'Explicit generic runtime declarations round-trip through compiler, plan, and resolver unchanged after canonical normalization.');
$changedDeclaration = $declaredArtifact; $changedDeclaration['runtime_declarations'][0]['payload']['entities'][0]['id'] = 'b'; $changedDeclarationResult = (new ArtifactCompiler())->compile($changedDeclaration)->toArray(); $changedDeclarationPlan = $changedDeclarationResult['source_reports']['wordpress_site_plan'];
$assert(($declaredPlan['source']['source_hash'] ?? null) !== ($changedDeclarationPlan['source']['source_hash'] ?? null) && ($declaredPlan['runtime_declarations'][0]['reconciliation_identity'] ?? null) === ($changedDeclarationPlan['runtime_declarations'][0]['reconciliation_identity'] ?? null) && ($declaredPlan['runtime_declarations'][0]['payload_hash'] ?? null) !== ($changedDeclarationPlan['runtime_declarations'][0]['payload_hash'] ?? null), 'Declaration-only payload changes update source and declaration hashes without changing immutable reconciliation identity.');
$candidateFixture = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><h1>Ordinary home</h1></main>', 'gathering.html' => '<main><h1>Community gathering</h1></main>')))->toArray();
$candidateInput = $candidateFixture;
unset($candidateInput['source_reports']['conversion_report'], $candidateInput['source_reports']['wordpress_site_plan']);
$sourcePage = array_column($candidateFixture['source_reports']['wordpress_site_plan']['pages'], null, 'source_path')['gathering.html'];
$eventRow = array('id' => 'event-1', 'source_path' => 'gathering.html', 'source_route' => $sourcePage['route']['path'], 'whole_page_candidate' => 'blocks-engine/whole-page-candidate/v1');
$eventDeclaration = array('kind' => 'entity_collection', 'type' => 'events', 'source_path' => 'data/events.json', 'payload' => array('schema' => 'generic/events/v1', 'entities' => array($eventRow)));
$candidateInput['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList(array($eventDeclaration));
$candidatePlan = (new WordPressSitePlan())->fromCompilerResult($candidateInput);
$candidatePages = array_column($candidatePlan['pages'], null, 'source_path');
$candidate = $candidatePages['gathering.html']['whole_page_candidates'][0] ?? array();
$assert('blocks-engine/whole-page-candidate/v1' === ($candidate['schema'] ?? null) && 'gathering.html' === ($candidate['source_path'] ?? null) && $sourcePage['route']['path'] === ($candidate['source_route'] ?? null) && $sourcePage['reconciliation_identity'] === ($candidate['page_reconciliation_identity'] ?? null) && $candidatePlan['runtime_declarations'][0]['reconciliation_identity'] === ($candidate['declaration_reconciliation_identity'] ?? null) && 'event-1' === ($candidate['entity_id'] ?? null) && !isset($candidatePages['index.html']['whole_page_candidates']) && 2 === count(array_filter($candidatePlan['operations'], static fn(array $row): bool => 'create_page' === $row['kind'])), 'Only the declared event page carries a versioned hint; both pages keep their create operations.');
$candidateResolved = (new WordPressSitePlanResolver())->resolve($candidatePlan, array('theme_uri' => 'https://example.test/theme', 'approved_plan_identity' => $candidatePlan['plan_identity']));
$assert($candidate === (array_column($candidateResolved['pages'], null, 'source_path')['gathering.html']['whole_page_candidates'][0] ?? null) && $candidatePlan['plan_identity'] === $candidateResolved['plan_identity'], 'Candidate survives approved plan resolution.');
$compactInput = $candidateInput;
$manifest = RuntimeEntityManifest::fromEntities('generic/events/v1', array($eventRow));
$compactInput['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList(array(array_replace($eventDeclaration, array('payload' => $manifest['payload']))));
$compactInput['source_reports']['compiled_site']['runtime_entity_records'] = $manifest['records'];
$compactPlan = (new WordPressSitePlan())->fromCompilerResult($compactInput);
$assert($candidate === (array_column($compactPlan['pages'], null, 'source_path')['gathering.html']['whole_page_candidates'][0] ?? null) && $compactPlan['plan_identity'] === (new WordPressSitePlanResolver())->resolve($compactPlan, array('theme_uri' => 'https://example.test/theme'))['plan_identity'], 'Content-addressed compact entities project the same candidate and retain plan identity through resolution.');
$replayedPlan = json_decode(json_encode($compactPlan, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
$assert($compactPlan['plan_identity'] === (new WordPressSitePlanResolver())->resolve($replayedPlan, array('theme_uri' => 'https://example.test/theme', 'approved_plan_identity' => $compactPlan['plan_identity']))['plan_identity'], 'Serialized compact checkpoint replays with approved plan identity and the same candidate.');
foreach (array('source_path' => 'index.html', 'source_route' => '/wrong', 'whole_page_candidate' => 'blocks-engine/whole-page-candidate/v2') as $field => $value) {
    $invalid = $candidateInput; $invalid['source_reports']['compiled_site']['runtime_declarations'][0]['payload']['entities'][0][$field] = $value;
    $invalid['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList(array(array_diff_key($invalid['source_reports']['compiled_site']['runtime_declarations'][0], array_flip(array('reconciliation_identity', 'payload_hash', 'content_hash')))));
    $throws(static fn() => (new WordPressSitePlan())->fromCompilerResult($invalid), 'Detached or unsupported whole-page candidate is rejected: ' . $field);
}
$duplicateCandidate = $candidateInput; $duplicateCandidate['source_reports']['compiled_site']['runtime_declarations'][0]['payload']['entities'][] = $eventRow;
$duplicateCandidate['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList(array(array_diff_key($duplicateCandidate['source_reports']['compiled_site']['runtime_declarations'][0], array_flip(array('reconciliation_identity', 'payload_hash', 'content_hash')))));
$throws(static fn() => (new WordPressSitePlan())->fromCompilerResult($duplicateCandidate), 'Duplicate producer row candidates are rejected.');
foreach (array('source_route', 'page_reconciliation_identity', 'declaration_reconciliation_identity', 'entity_id') as $field) {
    $stale = $candidatePlan; $stale['pages'][array_search('gathering.html', array_column($stale['pages'], 'source_path'), true)]['whole_page_candidates'][0][$field] = 'stale';
    $stale['plan_identity'] = WordPressSitePlan::planIdentity($stale);
    $throws(static fn() => WordPressSitePlan::assertValid($stale), 'Rehashed candidate cannot detach from canonical evidence: ' . $field);
}
$assert(array() === ((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>None</main>')))->toArray()['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? null), 'Absent runtime declarations remain an explicit empty collection.');
$corruptByteStylesheet = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="assets/%ffform.css"><form method="post" class="contact"><input name="email"></form>', 'assets/%FFform.css' => '.contact{display:grid}')))->toArray();
$corruptByteDeclaration = current(array_filter($corruptByteStylesheet['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$corruptByteProvenance = $corruptByteDeclaration['payload']['entities'][0]['layout_graph']['nodes'][0]['provenance'][0]['source_path'] ?? null;
$assert('assets/%FFform.css' === $corruptByteProvenance && isset($corruptByteStylesheet['source_reports']['wordpress_site_plan']), 'Malformed percent-encoded stylesheet bytes retain canonical ASCII provenance through runtime declaration hashing.');
// repeat(5, minmax(120px,1fr)) — not a bare/repeat(N,1fr) or
// repeat(auto-fill, minmax(...)) track list, so it stays under CSS ownership
// (Automattic/blocks-engine#2139 step 1 only promotes an exactly-equal-1fr
// or auto-fill track list to native grid layout).
$authorLayoutPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>.ex-row{display:grid;grid-template-columns:repeat(5,minmax(120px,1fr));gap:1rem}</style><main><section class="ex-row"><div>One</div><div>Two</div><div>Three</div><div>Four</div><div>Five</div></section></main>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$authorLayoutMarkup = (string) (($authorLayoutPlan['pages'][0]['canonical_block_markup'] ?? ''));
$authorLayoutAssets = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $authorLayoutPlan['assets'] ?? array()));
$assert(str_contains($authorLayoutMarkup, 'wp-block-group ex-row blocks-engine-css-owned-layout blocks-engine-css-owned-grid') && str_contains($authorLayoutMarkup, '<section ') && ! str_contains($authorLayoutMarkup, '<!-- wp:blocks-engine/author-layout') && ! str_contains($authorLayoutMarkup, 'wp-block-blocks-engine-author-layout') && str_contains($authorLayoutAssets, 'margin-block-start:0;margin-block-end:0'), 'Canonical site plans retain author-owned grid topology through core/group without a companion block.');
$editorStatePlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>#process{background:#111}.reveal{opacity:0;transform:translateY(2rem);transition:opacity .5s}.animated{animation:arrive .5s forwards}@keyframes arrive{to{transform:none}}</style><main><section id="process"><p class="reveal">Reveal me</p><p class="animated">Animate me</p></section></main>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$editorStateAsset = current(array_filter($editorStatePlan['assets'] ?? array(), static fn (array $asset): bool => 'editor-static-state' === ($asset['source'] ?? '')));
$editorStateWrites = $writeMap($editorStatePlan['writes'] ?? array());
$editorStateFunctions = (string) ($editorStateWrites['functions.php']['payload']['data'] ?? '');
$editorStateFrontend = substr($editorStateFunctions, 0, (int) strpos($editorStateFunctions, '$blocks_engine_presentation_styles_rows ='));
$assert(is_array($editorStateAsset) && 'editor' === ($editorStateAsset['stylesheet_target'] ?? null) && 1 === preg_match('/:where\\(\\.blocks-engine-editor-anchor-process\\):not\\(#be-i-\\d+\\):where\\(:not\\(#process\\)\\)\\{background:(?:#111|var\\(--wp--preset--color--[a-z0-9-]+,#111\\))\\}/', (string) ($editorStateAsset['content'] ?? '')) && !str_contains($editorStateFrontend, (string) ($editorStateAsset['target_path'] ?? '')) && str_contains($editorStateFunctions, "'editor_only'=>true") && str_contains($editorStateFunctions, "'author_css'=>false") && str_contains($editorStateFunctions, "add_action( 'enqueue_block_assets'"), 'WordPress site plans retain editor-only engine-support metadata and exclude it from frontend enqueue and Theme JSON.');
$editorStateFontPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="assets/site.css"><main id="content">Home</main>', 'assets/site.css' => '@font-face{font-family:Test;src:url("font.woff2")}#content{background:#111;font-family:Test}', 'assets/font.woff2' => "wOF2\x00\x01\x00\x00")))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$editorStateFontWrites = $writeMap($editorStateFontPlan['writes'] ?? array());
$editorStateFontAsset = current(array_filter($editorStateFontPlan['assets'] ?? array(), static fn(array $asset): bool => 'editor-static-state' === ($asset['source'] ?? '')));
$editorStateFontCss = FontPresetReads::resolve((string) ($editorStateFontWrites[$editorStateFontAsset['target_path'] ?? '']['payload']['data'] ?? ''), $editorStateFontPlan);
$assert(array() !== $editorStateFontPlan && str_contains($editorStateFontCss, 'font-family:') && str_contains($editorStateFontCss, 'Test') && !str_contains($editorStateFontCss, '@font-face') && !str_contains($editorStateFontCss, 'font.woff2') && in_array('file:./assets/assets/font.woff2', array_column(array_merge(...array_map(static fn(array $family): array => $family['fontFace'] ?? array(), json_decode((string) ($editorStateFontWrites['theme.json']['payload']['data'] ?? '{}'), true)['settings']['typography']['fontFamilies'] ?? array())), 'src'), true) && isset($editorStateFontWrites['assets/assets/font.woff2']) && !str_contains((string) ($editorStateFontWrites['assets/assets/site.css']['payload']['data'] ?? ''), '@font-face'), 'Editor-state repairs use the shared author font without copying its definition; theme.json registers the local face once, in place of the author stylesheet copy.');
$nestedShellPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>#master.mesh{display:grid;grid-template-rows:auto 1fr auto}#master.mesh #site-footer{grid-area:3 / 1 / 4 / 2;background:#111}</style><div id="master" class="mesh"><header>Header</header><main>Body</main><footer id="site-footer" class="site-footer">Footer</footer></div>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$nestedShellEditorAsset = current(array_filter($nestedShellPlan['assets'] ?? array(), static fn (array $asset): bool => 'editor-static-state' === ($asset['source'] ?? '')));
$nestedShellEditorCss = (string) ($nestedShellEditorAsset['content'] ?? '');
$shimmedAnchor = static fn (string $id): string => ':where\\(\\.blocks-engine-editor-anchor-' . $id . '\\):not\\(#be-i-\\d+\\)';
$assert(1 === preg_match('/' . $shimmedAnchor('master') . '\\.mesh :where\\(\\.wp-block-template-part\\):has\\(> :is\\(' . $shimmedAnchor('site-footer') . ',\\.site-footer\\)\\)\\{grid-area:3 \\/ 1 \\/ 4 \\/ 2\\}/', $nestedShellEditorCss) && ! str_contains($nestedShellEditorCss, ',.site-footer)){grid-area:3 / 1 / 4 / 2;background'), 'Nested shell grid placement targets Gutenberg template-part transport wrappers through either retained ID representation without duplicating visual declarations.');
$imagePointerPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>.image-layer img{pointer-events:none!important}</style><main><div class="image-layer"><img src="hero.png" alt="Hero"></div></main>', 'hero.png' => array('content_base64' => base64_encode('image'), 'mime_type' => 'image/png'))))->toArray();
$imagePointerSitePlan = $imagePointerPlan['source_reports']['wordpress_site_plan'] ?? array();
$imagePointerWrites = $writeMap($imagePointerSitePlan['writes'] ?? array());
$imagePointerFunctions = (string) ($imagePointerWrites['functions.php']['payload']['data'] ?? '');
$imagePointerFrontend = strpos($imagePointerFunctions, '$blocks_engine_presentation_styles =') === false ? $imagePointerFunctions : substr($imagePointerFunctions, 0, (int) strpos($imagePointerFunctions, '$blocks_engine_presentation_styles ='));
$imagePointerFrontendCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') && 'editor' !== ($asset['stylesheet_target'] ?? 'both') ? (string) ($asset['content'] ?? '') : '', $imagePointerSitePlan['assets'] ?? array()));
$imagePointerMarkup = (string) ($imagePointerSitePlan['pages'][0]['canonical_block_markup'] ?? '');
$imagePointerRule = ThemeBootstrap::EDITOR_CORE_IMAGE_INTERACTION_CSS;
$editorTitleRule = ThemeBootstrap::EDITOR_POST_TITLE_INTERACTION_CSS;
$editorLinkRule = ThemeBootstrap::EDITOR_LINK_INTERACTION_CSS;
$assert(str_contains($imagePointerFunctions, $imagePointerRule) && str_contains($imagePointerFunctions, ".block-editor-block-list__block.wp-block-image img") && str_contains($imagePointerFunctions, 'pointer-events:auto!important') && str_contains($imagePointerFunctions, "}, 20 )"), 'Theme bootstrap restores Gutenberg hit targeting for native core/image media after source styles load.');
$assert(str_contains($imagePointerFunctions, $editorTitleRule) && str_contains($editorTitleRule, '.editor-post-title') && str_contains($editorTitleRule, 'z-index:100000'), 'Theme bootstrap keeps the post title above source-authored fixed layers in Gutenberg.');
$assert(str_contains($imagePointerFunctions, $editorLinkRule) && str_contains($editorLinkRule, '.editor-styles-wrapper a[href]') && str_contains($editorLinkRule, 'pointer-events:none!important'), 'Theme bootstrap prevents imported links from navigating the editor canvas.');
$assert(!str_contains($imagePointerFrontend, $imagePointerRule) && !str_contains($imagePointerFrontend, 'pointer-events:auto!important') && !str_contains($imagePointerFrontendCss, $imagePointerRule) && !str_contains($imagePointerFrontendCss, 'pointer-events:auto'), 'Editor image pointer targeting is absent from frontend enqueue and frontend stylesheet output.');
$assert(!str_contains($imagePointerFrontend, $editorTitleRule) && !str_contains($imagePointerFrontendCss, $editorTitleRule), 'Editor title interaction isolation is absent from frontend enqueue and stylesheet output.');
$assert(!str_contains($imagePointerFrontend, $editorLinkRule) && !str_contains($imagePointerFrontendCss, $editorLinkRule), 'Editor link interaction isolation is absent from frontend enqueue and stylesheet output.');
$assert(str_contains($imagePointerFrontendCss, 'pointer-events:none!important') && str_contains($imagePointerMarkup, '<!-- wp:image') && !str_contains($imagePointerMarkup, 'pointer-events') && !str_contains($imagePointerRule, 'image-layer'), 'Source image pointer-events and saved core/image markup stay unchanged, and the editor rule stays source-agnostic.');
$authorLayoutRoutePlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>.links{display:flex}</style><main><nav class="links"><a href="about.html">About</a></nav></main>', 'about.html' => '<main>About</main>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$authorLayoutRouteMarkup = (string) ($authorLayoutRoutePlan['pages'][0]['canonical_block_markup'] ?? '') . implode('', array_column($authorLayoutRoutePlan['menus'], 'block_markup'));
$assert(str_contains($authorLayoutRouteMarkup, '"url":"/about"') && ! str_contains($authorLayoutRouteMarkup, '"sourceAttributes":{"href"') && ! str_contains($authorLayoutRouteMarkup, 'href="about.html"'), 'Navigation link blocks expose local routes as first-class URLs in canonical site plans.');
$relativeFragmentResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><a href="./#slide-2">Slide 2</a><a href="#bio">Bio</a><section id="slide-2">Two</section><section id="bio">Bio</section></main>', 'website/nested/about.html' => '<main><a href="./?tab=team#team">Team</a><section id="team">Team</section></main>')))->toArray();
$relativeFragmentPages = array_column($relativeFragmentResult['source_reports']['wordpress_site_plan']['pages'] ?? array(), 'canonical_block_markup', 'source_path');
$assert(!isset($relativeFragmentResult['source_reports']['wordpress_site_plan_diagnostics']) && str_contains((string) ($relativeFragmentPages['website/index.html'] ?? ''), '/#slide-2') && str_contains((string) ($relativeFragmentPages['website/index.html'] ?? ''), '#bio') && str_contains((string) ($relativeFragmentPages['website/nested/about.html'] ?? ''), '/nested/about?tab=team#team'), 'Dot-prefixed same-document references resolve to their declaring entry and nested routes while bare fragments and query/fragment suffixes are preserved.');
$relativeFragmentMissing = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><a href="missing.html#team">Missing</a></main>')))->toArray();
$relativeFragmentTraversal = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><a href="./../../#outside">Outside</a></main>')))->toArray();
$unresolvedLinkResolution = static fn(array $result): ?string => array_values(array_filter($result['source_reports']['wordpress_site_plan']['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'wordpress_site_plan_unresolved_navigation_link' === ($diagnostic['code'] ?? null)))[0]['resolution'] ?? null;
$assert('neutralized' === $unresolvedLinkResolution($relativeFragmentMissing) && 'neutralized' === $unresolvedLinkResolution($relativeFragmentTraversal) && !str_contains((string) ($relativeFragmentMissing['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? ''), 'missing.html') && !str_contains((string) ($relativeFragmentTraversal['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? ''), '../'), 'Missing local route targets and traversal outside the artifact root never survive as local links; without a source URL they are neutralized and reported.');
$linkedImageRoutePlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><a href="about.html?from=image#team"><img src="images/team.svg" data-pin-url="about.html?from=pin#team" alt="Team"></a></main>', 'website/about.html' => '<main>About</main>', 'website/images/team.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$linkedImageRouteMarkup = (string) ($linkedImageRoutePlan['pages'][0]['canonical_block_markup'] ?? '');
$assert(! str_contains($linkedImageRouteMarkup, '"href":"/about?from=image#team"') && str_contains($linkedImageRouteMarkup, 'href=\\u0022/about?from=image#team\\u0022'), 'Linked image companion markup resolves declared artifact pages while preserving query and fragment suffixes without duplicating its source-derived href in block attributes.');
$assert(str_contains($linkedImageRouteMarkup, 'data-pin-url=\\u0022/about?from=pin#team\\u0022'), 'Linked image companion markup resolves escaped route-bearing data URL attributes.');
$missingLinkedImageRoute = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><a href="missing.html"><img src="images/team.svg" alt="Team"></a></main>', 'website/images/team.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>')))->toArray();
$assert('neutralized' === $unresolvedLinkResolution($missingLinkedImageRoute) && !str_contains((string) ($missingLinkedImageRoute['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? ''), 'missing.html'), 'Linked image companion markup never keeps an absent local page target.');
$artistRoot = dirname(__DIR__, 3) . '/fixtures/websites/3-artist-music';
$artistFiles = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($artistRoot, FilesystemIterator::SKIP_DOTS)) as $artistFile) if ($artistFile->isFile()) $artistFiles[substr($artistFile->getPathname(), strlen($artistRoot) + 1)] = file_get_contents($artistFile->getPathname());
$artistPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $artistFiles))->toArray()['source_reports']['wordpress_site_plan'];
$artistDeclarations = array(); foreach ($artistPlan['runtime_declarations'] as $declaration) $artistDeclarations[$declaration['kind'] . ':' . ($declaration['type'] ?? $declaration['capability'])] = $declaration;
$assert(5 === count($artistPlan['pages']) && 5 === count($artistDeclarations['entity_collection:products']['payload']['entities'] ?? array()), 'Five-route artist fixture promotes all detected merchandise into the canonical product collection.');
$assert(3 === count($artistDeclarations['entity_collection:forms']['payload']['entities'] ?? array()), 'Artist fixture promotes its contact form and two newsletters into the canonical form collection.');
$assert(array('entity_collection:products') === ($artistDeclarations['dependency:shop']['required_for'] ?? null) && array('entity_collection:forms') === ($artistDeclarations['dependency:form']['required_for'] ?? null), 'Detected provider entities carry required destination-independent runtime dependencies.');
$assert('30' === ($artistDeclarations['entity_collection:products']['payload']['entities'][1]['regular_price'] ?? null), 'Detected product prices are normalized into provider-neutral decimal strings.');
$artistSupersededScripts = array_merge(...array_map(static fn(array $entity): array => $entity['superseded_scripts'] ?? array(), $artistDeclarations['entity_collection:forms']['payload']['entities']));
$assert('proven' === ($artistPlan['reference_semantics']['dynamic_client_assets']['status'] ?? null) && 1 === count($artistSupersededScripts) && 'contact.html' === ($artistSupersededScripts[0]['source_path'] ?? null), 'Provider-bound contact form supersedes only its statically proven inline behavior script.');
$galleryRoot = dirname(__DIR__, 3) . '/fixtures/websites/37-art-gallery-exhibition';
$galleryFiles = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($galleryRoot, FilesystemIterator::SKIP_DOTS)) as $galleryFile) if ($galleryFile->isFile()) $galleryFiles[substr($galleryFile->getPathname(), strlen($galleryRoot) + 1)] = file_get_contents($galleryFile->getPathname());
$galleryResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'contact.html', 'files' => $galleryFiles))->toArray();
$galleryEntry = current(array_filter($galleryResult['source_reports']['compiled_site']['pages'] ?? array(), static fn(array $page): bool => 'contact.html' === ($page['source_path'] ?? null)));
$galleryPlanEntry = current(array_filter($galleryResult['source_reports']['wordpress_site_plan']['pages'] ?? array(), static fn(array $page): bool => 'contact.html' === ($page['source_path'] ?? null)));
$galleryHeader = current(array_filter($galleryEntry['shell_artifacts'] ?? array(), static fn(array $shell): bool => 'header' === ($shell['area'] ?? null)));
$assert(1 === preg_match_all('/<header class="wp-block-group site-header[" ]/', (string) ($galleryEntry['block_markup'] ?? '')) && !str_contains((string) ($galleryPlanEntry['canonical_block_markup'] ?? ''), 'site-header') && in_array('wordpress_site_plan_shell_extracted', array_column($galleryResult['source_reports']['wordpress_site_plan']['diagnostics'] ?? array(), 'code'), true), 'Fixture 37 keeps its entry header exactly once in compiled-site markup and extracts it as shared chrome once route-current navigation state is normalized out of shell identity.');
$galleryPages = array_column($galleryResult['source_reports']['wordpress_site_plan']['pages'] ?? array(), 'canonical_block_markup', 'source_path');
$galleryCurrentExhibition = (string) ($galleryPages['current-exhibition.html'] ?? '');
$assert(2 === substr_count($galleryCurrentExhibition, '<!-- wp:custom/description-list') && str_contains($galleryCurrentExhibition, '<div><dt>Opening date</dt><dd><time datetime="2026-04-19">19 April 2026</time></dd></div>') && str_contains($galleryCurrentExhibition, '<dl class="pub__meta"><div><dt>Publisher</dt><dd>Spector Books, Leipzig</dd></div>'), 'Fixture 37 sidebar and publication grouped description lists retain companion blocks, div row topology, and source ordering in canonical site-plan markup.');
$galleryForms = current(array_filter($galleryResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$galleryGraph = array(); foreach ($galleryForms['payload']['entities'] ?? array() as $galleryForm) foreach ($galleryForm['layout_graph']['nodes'] ?? array() as $node) if (in_array('row-2', $node['source']['classes'] ?? array(), true)) { $galleryGraph = $galleryForm['layout_graph']; break 2; }
$galleryNodes = array_column($galleryGraph['nodes'] ?? array(), null, 'id'); $galleryByClass = array(); foreach ($galleryNodes as $node) foreach ($node['source']['classes'] ?? array() as $class) $galleryByClass[$class] ??= $node;
$assert('generic/computed-layout-graph/v3' === ($galleryGraph['schema'] ?? null) && 16 === ($galleryGraph['limits']['depth'] ?? null), 'WordPress site plans project newly produced layout graphs with the v3 depth contract.');
$assert('grid' === ($galleryByClass['form']['layout']['display'] ?? null) && '1fr 1fr' === ($galleryByClass['row-2']['layout']['columns'] ?? null) && 'flex' === ($galleryByClass['field']['layout']['display'] ?? null) && ($galleryByClass['row-2']['parent'] ?? null) === ($galleryByClass['form']['id'] ?? null) && ($galleryByClass['field']['parent'] ?? null) === ($galleryByClass['row-2']['id'] ?? null), 'Fixture 37 form artifact preserves .form, .row-2, and .field exact layouts and parentage without fixture changes.');
$galleryFormFacts = array_values(array_filter($galleryByClass['form']['provenance'] ?? array(), static fn(array $fact): bool => '.form' === ($fact['selector'] ?? null)));
$assert('css/style.css' === ($galleryFormFacts[0]['source_path'] ?? null) && hash('sha256', file_get_contents(dirname(__DIR__, 3) . '/fixtures/websites/37-art-gallery-exhibition/css/style.css')) === ($galleryFormFacts[0]['source_sha256'] ?? null) && array('display', 'gap', 'grid-template-columns') === ($galleryFormFacts[0]['properties'] ?? null), 'Fixture 37 graph retains exact authored stylesheet provenance for form layout independently of reset padding provenance.');
$gallerySubmit = current(array_filter($galleryNodes, static fn(array $node): bool => 'button' === ($node['source']['tag'] ?? null))) ?: array();
$assert(!in_array('unsupported_selector:.form button[type="submit"]', $galleryGraph['diagnostics'] ?? array(), true) && 'flex-start' === ($gallerySubmit['layout']['align_self'] ?? null), 'Fixture 37 graph applies the HTML case-insensitive submit attribute selector instead of declining it.');
$invalidCallerGraph = array('entrypoint' => 'index.html', 'runtime_declarations' => array(array('kind' => 'entity_collection', 'type' => 'forms', 'source_path' => 'index.html', 'payload' => array('schema' => 'generic/forms/v1', 'entities' => array(array('layout_graph' => array('schema' => 'generic/computed-layout-graph/v1')))))), 'files' => array('index.html' => '<main>Caller</main>'));
$throws(static fn() => (new ArtifactCompiler())->compile($invalidCallerGraph), 'Runtime declaration intake validates form layout graphs before site-plan projection.');
$callerGraph = static function (array $graph): array { return array('entrypoint' => 'index.html', 'runtime_declarations' => array(array('kind' => 'entity_collection', 'type' => 'forms', 'source_path' => 'index.html', 'payload' => array('schema' => 'generic/forms/v1', 'entities' => array(array('layout_graph' => $graph))))), 'files' => array('index.html' => '<main>Caller</main>')); };
$persistedV1Graph = array(
    'schema' => 'generic/computed-layout-graph/v1',
    'basis' => 'source_css_cascade',
    'truncated' => false,
    'limits' => array('nodes' => 256, 'depth' => 8, 'rules_per_node' => 16),
    'nodes' => array(array('id' => 'form', 'kind' => 'container', 'order' => 0, 'source' => array('tag' => 'form', 'classes' => array('contact')), 'layout' => array('display' => 'grid'), 'provenance' => array(array('source_path' => 'css/form.css', 'source_sha256' => str_repeat('a', 64), 'selector' => '.contact', 'condition' => null, 'properties' => array('display'))))),
    'variants' => array(),
    'diagnostics' => array(),
);
$persistedV1Plan = (new ArtifactCompiler())->compile($callerGraph($persistedV1Graph))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$persistedV1Declaration = current(array_filter($persistedV1Plan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert('generic/computed-layout-graph/v1' === ($persistedV1Declaration['payload']['entities'][0]['layout_graph']['schema'] ?? null) && 8 === ($persistedV1Declaration['payload']['entities'][0]['layout_graph']['limits']['depth'] ?? null), 'Runtime declaration intake preserves valid persisted v1 depth-8 layout graphs unchanged.');
$crossVersionCallerGraph = $persistedV1Graph; $crossVersionCallerGraph['limits']['depth'] = 16;
$throws(static fn() => (new ArtifactCompiler())->compile($callerGraph($crossVersionCallerGraph)), 'Runtime declaration intake rejects malformed cross-version layout graph limits.');
$cyclicCallerGraph = $galleryGraph; $cyclicCallerGraph['nodes'][0]['parent'] = $cyclicCallerGraph['nodes'][0]['id'];
$throws(static fn() => (new ArtifactCompiler())->compile($callerGraph($cyclicCallerGraph)), 'Runtime declaration intake rejects caller-supplied layout graph parent cycles.');
$mismatchedCallerGraph = $galleryGraph; $mismatchedCallerGraph['nodes'][0]['provenance'][0]['properties'] = array('flex-direction');
$throws(static fn() => (new ArtifactCompiler())->compile($callerGraph($mismatchedCallerGraph)), 'Runtime declaration intake rejects provenance properties that do not correspond to emitted layout facts.');
$callerSupersession = array('entrypoint' => 'index.html', 'runtime_declarations' => array(array('kind' => 'entity_collection', 'type' => 'forms', 'source_path' => 'index.html', 'payload' => array('schema' => 'generic/forms/v1', 'entities' => array(array('superseded_scripts' => array(array('source_path' => 'index.html', 'body_hash' => str_repeat('0', 64)))))))), 'files' => array('index.html' => '<main><h1>Caller</h1></main>'));
$throws(static fn() => (new ArtifactCompiler())->compile($callerSupersession), 'Caller declarations cannot inject compiler-reserved script supersession proofs.');
$forgedSupersessionPlan = $artistPlan;
foreach ($forgedSupersessionPlan['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $declaration['payload']['entities'][0]['superseded_scripts'][0]['target_selector'] = '#forged'; unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$forgedSupersessionPlan['runtime_declarations'] = RuntimeDeclarations::normalizeList($forgedSupersessionPlan['runtime_declarations']);
$throws(static fn() => WordPressSitePlan::assertValid($forgedSupersessionPlan), 'Public validation rejects forged provider script supersession claims even after canonical rehashing.');
$forgedSupersessionAssetPlan = $artistPlan;
foreach ($forgedSupersessionAssetPlan['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $declaration['payload']['entities'][0]['superseded_scripts'][0]['asset_source_path'] = 'js/main.js'; unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$forgedSupersessionAssetPlan['runtime_declarations'] = RuntimeDeclarations::normalizeList($forgedSupersessionAssetPlan['runtime_declarations']);
$throws(static fn() => WordPressSitePlan::assertValid($forgedSupersessionAssetPlan), 'Public validation rejects rehashed supersession claims against non-inline script assets.');
$entrySupersessionPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form id="contact"><input id="email" type="email" name="email"><button id="submit" type="submit">Send</button></form></main><script data-blocks-engine-superseded-by="#contact">const contact = document.getElementById("contact"); const submit = document.getElementById("submit"); if (contact) contact.addEventListener("submit", function (event) { event.preventDefault(); submit.textContent = "Sent"; });</script>')))->toArray()['source_reports']['wordpress_site_plan'];
$assert('proven' === ($entrySupersessionPlan['reference_semantics']['dynamic_client_assets']['status'] ?? null), 'An explicitly annotated, allowlisted entrypoint form script binds to its concrete inline-script asset.');
$artistPages = array(); foreach ($artistPlan['pages'] as $page) $artistPages[$page['source_path']] = $page['canonical_block_markup'];
foreach (array_merge($artistDeclarations['entity_collection:products']['payload']['entities'], $artistDeclarations['entity_collection:forms']['payload']['entities']) as $entity) {
    $bindings = $entity['bindings'] ?? array();
    foreach ($bindings as $binding) $assert('generic/block-binding/v1' === ($binding['schema'] ?? null) && ($binding['occurrence'] ?? 0) <= substr_count($artistPages[$binding['source_path']] ?? '', $binding['search_block_markup'] ?? ''), 'Every detected provider entity owns deterministic source-page block bindings.');
}
$assert(array() === array_values(array_filter($artistDeclarations['entity_collection:products']['payload']['entities'], static fn(array $entity): bool => str_contains((string) ($entity['bindings'][0]['search_block_markup'] ?? ''), 'qty-btn') || str_contains((string) ($entity['bindings'][0]['search_block_markup'] ?? ''), 'qty-display'))), 'Commerce provider bindings replace only the cart action and preserve separately unproven quantity controls.');
$artistBindingCoverage = array_merge(...array_map(static fn(array $entity): array => $entity['bindings'][0]['superseded_runtime_selectors'] ?? array(), array_merge($artistDeclarations['entity_collection:products']['payload']['entities'], $artistDeclarations['entity_collection:forms']['payload']['entities'])));
$assert(in_array('.add-to-cart', $artistBindingCoverage, true) && in_array('.newsletter-form', $artistBindingCoverage, true) && in_array('#contact-form', $artistBindingCoverage, true) && !in_array('.qty-btn', $artistBindingCoverage, true) && !in_array('.qty-display', $artistBindingCoverage, true) && !in_array('.nav-mobile', $artistBindingCoverage, true), 'Provider bindings declare only the runtime selectors their successful replacements supersede.');
$assert(array() === array_values(array_filter($artistPlan['diagnostics'], static fn(array $diagnostic): bool => 'preserved_runtime_island' === ($diagnostic['code'] ?? null) && !is_string($diagnostic['source_path'] ?? null))), 'Per-page runtime diagnostics retain source paths for exact post-materialization reconciliation.');
$duplicateForms = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post"><input type="email" name="email"><button type="submit">Join</button></form><form method="post"><input type="email" name="email"><button type="submit">Join</button></form></main>')))->toArray()['source_reports']['wordpress_site_plan'];
$duplicateFormDeclaration = current(array_filter($duplicateForms['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(array(1, 2) === array_map(static fn(array $entity): int => (int) ($entity['bindings'][0]['occurrence'] ?? 0), $duplicateFormDeclaration['payload']['entities'] ?? array()), 'Identical page bindings use deterministic occurrence indexes instead of ambiguous cardinality claims.');
$duplicateFormMarkup = (string) ($duplicateForms['pages'][0]['canonical_block_markup'] ?? '');
$duplicateFormBindings = array_map(static fn(array $entity): array => $entity['bindings'][0] ?? array(), $duplicateFormDeclaration['payload']['entities'] ?? array());
$assert(2 === count($duplicateFormBindings) && array_reduce($duplicateFormBindings, static fn(bool $valid, array $binding): bool => $valid && ($binding['search_block_markup'] ?? '') === substr($duplicateFormMarkup, (int) ($binding['position']['offset'] ?? -1), (int) ($binding['position']['length'] ?? 0)) && ($binding['position']['length'] ?? 0) === strlen((string) ($binding['search_block_markup'] ?? '')), true), 'Repeated fallback bindings retain offsets and lengths into the exact canonical markup returned to the caller.');
$assetFormPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" class="provider-form" action="index.html"><input type="email" name="email"><button type="submit">Join</button><img src="assets/form.svg" alt=""></form></main>', 'assets/form.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1v1z"/></svg>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$assetFormDeclaration = current(array_filter($assetFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assetFormBinding = $assetFormDeclaration['payload']['entities'][0]['bindings'][0] ?? array();
$assert(str_contains((string) ($assetFormBinding['search_block_markup'] ?? ''), WordPressSitePlan::TOKEN_PREFIX) && 1 === substr_count((string) ($assetFormPlan['pages'][0]['canonical_block_markup'] ?? ''), (string) ($assetFormBinding['search_block_markup'] ?? '')), 'Entity binding anchors use the same canonical asset references and routes as page markup.');
$assert(in_array('.provider-form', $assetFormBinding['superseded_runtime_selectors'] ?? array(), true), 'A provider binding that replaces a preserved form claims its matching runtime-island selector.');
$composedFormPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" class="newsletter" action="index.html"><div class="layout"><div class="copy"><h2>Updates</h2><p>Join the list.</p></div><div class="controls"><label>Email <input type="email" name="email"></label><button type="submit">Join</button></div><img src="assets/form.svg" alt=""></div></form></main>', 'assets/form.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1v1z"/></svg>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$composedFormDeclaration = current(array_filter($composedFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$composedFormBinding = $composedFormDeclaration['payload']['entities'][0]['bindings'][0] ?? array();
$composedFormMarkup = (string) ($composedFormPlan['pages'][0]['canonical_block_markup'] ?? '');
$assert(str_contains($composedFormMarkup, 'Updates') && str_contains($composedFormMarkup, 'Join the list.') && str_contains($composedFormMarkup, WordPressSitePlan::TOKEN_PREFIX), 'A form with one controls-only subtree preserves its surrounding visual content as native blocks.');
$assert(str_contains((string) ($composedFormBinding['search_block_markup'] ?? ''), '"className":"controls"') && !str_contains((string) ($composedFormBinding['search_block_markup'] ?? ''), '<!-- wp:html') && !str_contains((string) ($composedFormBinding['search_block_markup'] ?? ''), 'Updates') && 1 === substr_count($composedFormMarkup, (string) ($composedFormBinding['search_block_markup'] ?? '')), 'A compositional form binding replaces only its exact native controls slot.');
$composedFormFinding = current(array_filter((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" class="newsletter" action="index.html"><div class="copy"><h2>Updates</h2></div><div class="controls"><label>Email <input type="email" name="email"></label><button type="submit">Join</button></div><p class="note">We respect your privacy.</p></form></main>')))->toArray()['fallbacks'], static fn(array $fallback): bool => 'form_requires_runtime' === ($fallback['reason'] ?? null)));
$composedReadable = (new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime())->serializeBlocks($composedFormFinding['readable_blocks'] ?? array());
$assert(str_contains($composedReadable, 'Join') && !str_contains($composedReadable, 'Updates') && !str_contains($composedReadable, 'We respect your privacy.'), 'A compositional form provider renders only its controls slot; the page keeps the surrounding content once.');
$positionedFormPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><div id="positioned" style="position:absolute;left:2rem;width:20rem"><form method="post"><input type="hidden" name="runtime-token" value="source-owned"><fieldset class="controls"><label>Email <input type="email" name="email"></label><button type="submit">Join</button></fieldset></form></div></main>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$positionedFormDeclaration = current(array_filter($positionedFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$positionedFormBinding = $positionedFormDeclaration['payload']['entities'][0]['bindings'][0] ?? array();
$positionedFormMarkup = (string) ($positionedFormPlan['pages'][0]['canonical_block_markup'] ?? '');
$assert(str_contains($positionedFormMarkup, 'id="positioned"') && str_contains((string) ($positionedFormBinding['search_block_markup'] ?? ''), '"className":"controls"') && !str_contains((string) ($positionedFormBinding['search_block_markup'] ?? ''), 'id="positioned"'), 'A controls-only form binding retains its authored positioning shell outside the provider replacement anchor.');
$topologyResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" id="contact" action="/contact"><div class="row-2"><div class="field"><input name="first"></div><div class="field"><input name="last"></div></div><div class="field standalone"><textarea name="message"></textarea></div><button type="submit">Send</button></form></main>')))->toArray();
$topologyPlan = $topologyResult['source_reports']['wordpress_site_plan'] ?? array();
$topologyDeclaration = current(array_filter($topologyPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$topologyFallback = current(array_filter($topologyResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$projectedTopology = $topologyDeclaration['payload']['entities'][0]['control_topology'] ?? null;
$assert(is_array($projectedTopology) && RuntimeDeclarations::hash($projectedTopology) === RuntimeDeclarations::hash($topologyFallback['control_topology'] ?? null), 'Artifact compiler and WordPress site plan project the generic form control topology unchanged.');
$assert('wrapper-0' === ($projectedTopology['nodes'][1]['parent'] ?? null) && 'wrapper-0' === ($projectedTopology['nodes'][3]['parent'] ?? null) && array(0, 1) === array($projectedTopology['nodes'][1]['order'] ?? null, $projectedTopology['nodes'][3]['order'] ?? null) && array(0, 1, 2) === array($projectedTopology['nodes'][2]['control'] ?? null, $projectedTopology['nodes'][4]['control'] ?? null, $projectedTopology['nodes'][6]['control'] ?? null), 'The generic/forms/v1 declaration retains shared-row identity, source order, and flat control references.');
$auxiliaryVisualResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="style.css"><main><form method="post"><button type="button" aria-label="Select country"><svg class="globe" width="24" height="24" viewBox="0 0 24 24" onclick="unsafe()"><path d="M3 3h18v18H3z"/></svg><svg class="chevron" width="20" height="20" viewBox="0 0 20 20"><path d="M4 7l6 6 6-6"/></svg></button><input type="tel" name="phone"></form></main>', 'style.css' => '.globe{width:24px;height:24px}.chevron{width:16px;height:16px}@media (max-width:50rem){.chevron{width:12px}}')))->toArray();
$auxiliaryVisualDeclaration = current(array_filter($auxiliaryVisualResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$auxiliaryVisualGraph = $auxiliaryVisualDeclaration['payload']['entities'][0]['presentation_graph'] ?? array();
$auxiliaryVisuals = $auxiliaryVisualGraph['visual_parts'] ?? array();
$assert('generic/computed-form-presentation/v2' === ($auxiliaryVisualGraph['schema'] ?? null) && 2 === count($auxiliaryVisuals) && 'control-0-svg-0' === ($auxiliaryVisuals[0]['id'] ?? null) && 'inline_svg' === ($auxiliaryVisuals[0]['kind'] ?? null) && 24 === ($auxiliaryVisuals[0]['intrinsic_size']['width'] ?? null) && '24px' === ($auxiliaryVisuals[0]['source_css']['styles']['width'] ?? null) && !str_contains((string) ($auxiliaryVisuals[0]['markup'] ?? ''), 'onclick') && 20 === ($auxiliaryVisuals[1]['intrinsic_size']['width'] ?? null) && '16px' === ($auxiliaryVisuals[1]['source_css']['styles']['width'] ?? null) && !isset($auxiliaryVisualDeclaration['payload']['entities'][0]['controls'][1]['auxiliary_visuals']), 'WordPress site plans retain identified, sanitized SVG visual parts with intrinsic geometry and actual source CSS facts, rather than flat candidate roles.');
$unsafeVisualPayload = array('entrypoint' => 'index.html', 'runtime_declarations' => array(array('kind' => 'entity_collection', 'type' => 'forms', 'source_path' => 'index.html', 'payload' => array('schema' => 'generic/forms/v1', 'entities' => array(array('presentation_graph' => $auxiliaryVisualGraph))))), 'files' => array('index.html' => '<main>Caller</main>'));
$unsafeVisualPayload['runtime_declarations'][0]['payload']['entities'][0]['presentation_graph']['visual_parts'][0]['markup'] = '<svg><animate attributeName="href" to="javascript:alert(1)"/></svg>';
$throws(static fn() => (new ArtifactCompiler())->compile($unsafeVisualPayload), 'Runtime declaration intake rejects unsafe identified visual-part payloads.');
$layoutArtifact = array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="css/style.css"><main><form method="post" class="form" action="/contact"><div class="row-2"><div class="field"><input name="first"></div><div class="field"><input name="last"></div></div><button type="submit">Send</button></form></main>', 'css/style.css' => '.form{display:grid;grid-template-columns:1fr;gap:1rem}.form .row-2{display:grid;grid-template-columns:1fr 1fr;gap:1rem}.field{display:flex;flex-direction:column;gap:.3rem}@media (max-width:640px){.form .row-2{grid-template-columns:1fr}}'));
$layoutResult = (new ArtifactCompiler())->compile($layoutArtifact)->toArray();
$layoutFallback = current(array_filter($layoutResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$layoutDeclaration = current(array_filter($layoutResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$projectedLayoutGraph = $layoutDeclaration['payload']['entities'][0]['layout_graph'] ?? null;
$assert(is_array($projectedLayoutGraph) && RuntimeDeclarations::hash($projectedLayoutGraph) === RuntimeDeclarations::hash($layoutFallback['layout_graph'] ?? null), 'Artifact compiler and WordPress site plan project the generic form layout graph unchanged.');
$layoutNodes = array_column($projectedLayoutGraph['nodes'] ?? array(), null, 'id');
$assert('grid' === ($layoutNodes['form']['layout']['display'] ?? null) && '1fr 1fr' === ($layoutNodes['wrapper-0']['layout']['columns'] ?? null) && 'flex' === ($layoutNodes['wrapper-1']['layout']['display'] ?? null) && 'css/style.css' === ($layoutNodes['form']['provenance'][0]['source_path'] ?? null), 'Linked stylesheets retain form, row, and field layout facts with source-path provenance.');
// blocks-engine#2079: a form's own inline grid placement (its unconditional
// `display`/`grid-template-columns` and each field's `grid-column` span) is
// provable directly from source content. An unrelated declaration on the
// same grid wrapper — `column-gap` referencing a custom property with an
// unrepresented media-query override — used to flip the whole graph's
// document-wide `truncated` flag, which silently voided the entity's
// otherwise-provable placement and left a provider to stack a first/last
// name row full width instead of restoring its authored side-by-side
// columns. The ambiguous property alone is now omitted instead of
// invalidating the graph.
$ambiguousGapArtifact = array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<link rel="stylesheet" href="css/style.css"><main><form method="post" class="form" action="/contact"><div class="row-2" style="display:grid;grid-template-columns:repeat(12, 1fr);column-gap:var(--gap,24px)"><div class="field" style="grid-column:1 / span 6"><input name="first"></div><div class="field" style="grid-column:7 / span 6"><input name="last"></div></div><button type="submit">Send</button></form></main>',
    'css/style.css' => '@media (max-width:640px){.form{--gap:12px}}',
));
$ambiguousGapResult = (new ArtifactCompiler())->compile($ambiguousGapArtifact)->toArray();
$ambiguousGapFallback = current(array_filter($ambiguousGapResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$ambiguousGapGraph = $ambiguousGapFallback['layout_graph'] ?? array();
$assert(false === ($ambiguousGapGraph['truncated'] ?? null) && in_array('conditional_custom_property_layout', $ambiguousGapGraph['diagnostics'] ?? array(), true), 'An unrepresented conditional custom property is reported as a diagnostic without flagging the whole graph truncated, matching blocks-engine#2079.');
$ambiguousGapNodes = array_column($ambiguousGapGraph['nodes'] ?? array(), null, 'id');
$assert('repeat(12, 1fr)' === ($ambiguousGapNodes['wrapper-0']['layout']['columns'] ?? null) && 'grid' === ($ambiguousGapNodes['wrapper-0']['layout']['display'] ?? null) && ! isset($ambiguousGapNodes['wrapper-0']['layout']['column_gap']), 'The grid wrapper keeps its provable, unconditional display and column-template facts while dropping only the ambiguous column-gap.');
$ambiguousGapDeclaration = current(array_filter($ambiguousGapResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$projectedAmbiguousGapGraph = $ambiguousGapDeclaration['payload']['entities'][0]['layout_graph'] ?? null;
$assert(is_array($projectedAmbiguousGapGraph), 'A layout graph carrying only an unrelated ambiguous custom property still reaches the generic/forms/v1 entity instead of being silently omitted.');
$projectedAmbiguousGapNodes = array_column($projectedAmbiguousGapGraph['nodes'] ?? array(), null, 'id');
$assert('repeat(12, 1fr)' === ($projectedAmbiguousGapNodes['wrapper-0']['layout']['columns'] ?? null) && '1 / span 6' === ($projectedAmbiguousGapNodes['wrapper-1']['layout']['column'] ?? null) && '7 / span 6' === ($projectedAmbiguousGapNodes['wrapper-2']['layout']['column'] ?? null), 'The provable inline grid-template-columns and per-field grid-column spans reach the manifest, restoring the authored side-by-side placement.');
$assert(RuntimeDeclarations::hash($projectedAmbiguousGapGraph) === RuntimeDeclarations::hash($ambiguousGapFallback['layout_graph'] ?? null), 'A provable layout graph projects into the WordPress site plan unchanged.');
$assert(array() === array_values(array_filter($ambiguousGapResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_graph_rejected' === ($diagnostic['code'] ?? null))), 'A merely-diagnosed (not structurally invalid) layout graph is never reported as rejected.');
// A budget/scan limit is a different kind of incompleteness than one
// exhaustively-identified ambiguous property: it can hide facts anywhere in
// the graph, so it still fails closed and excludes the whole layout_graph
// key from the manifest (see tests/contract/run.php's rule/selector-limit
// coverage for the matching FormLayoutGraphBuilder-level assertion).
$budgetLimitCss = str_repeat('.deep-form{display:grid}', 513);
$budgetLimitHtml = '<main><form method="post" action="#" class="deep-form"><div class="field"><input name="first"></div><div class="field"><input name="last"></div><button type="submit">Send</button></form></main>';
$budgetLimitArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="style.css">' . $budgetLimitHtml, 'style.css' => $budgetLimitCss)))->toArray();
$budgetLimitFallback = current(array_filter($budgetLimitArtifact['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$budgetLimitDeclaration = current(array_filter($budgetLimitArtifact['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(true === ($budgetLimitFallback['layout_graph']['truncated'] ?? null) && in_array('css_rule_or_selector_limit', $budgetLimitFallback['layout_graph']['diagnostics'] ?? array(), true) && ! isset($budgetLimitDeclaration['payload']['entities'][0]['layout_graph']), 'A genuine rule/selector budget limit still fails closed and omits the layout_graph key, unlike an unrelated ambiguous custom property.');
// A div pseudo-form is never replaced by the readable block synthesized for it,
// so its entity must bind to the converted subtree the page actually emits.
$pseudoFormResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><div class="signup"><div class="field"><input type="email" name="email"></div><button>Subscribe</button></div></main>')))->toArray();
$pseudoFormFallback = current(array_filter($pseudoFormResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$assert(is_array($pseudoFormFallback) && 'div' === ($pseudoFormFallback['tag'] ?? null) && isset($pseudoFormFallback['form_boundary']) && 2 === count($pseudoFormFallback['controls'] ?? array()) && 1 === count($pseudoFormFallback['readable_blocks'] ?? array()), 'A div pseudo-form reports a generic form fallback with extracted controls and readable blocks.');
$pseudoFormPlan = $pseudoFormResult['source_reports']['wordpress_site_plan'] ?? array();
$assert(array() !== $pseudoFormPlan && !isset($pseudoFormResult['source_reports']['wordpress_site_plan_diagnostics']), 'A div pseudo-form artifact still compiles to a self-contained WordPress site plan: ' . json_encode($pseudoFormResult['source_reports']['wordpress_site_plan_diagnostics'] ?? array()));
$pseudoFormDeclaration = current(array_filter($pseudoFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'entity_collection' === ($declaration['kind'] ?? null) && 'forms' === ($declaration['type'] ?? null)));
$pseudoFormDependency = current(array_filter($pseudoFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'dependency' === ($declaration['kind'] ?? null) && 'form' === ($declaration['capability'] ?? null)));
$assert(is_array($pseudoFormDeclaration) && 'generic/forms/v1' === ($pseudoFormDeclaration['payload']['schema'] ?? null) && 1 === count($pseudoFormDeclaration['payload']['entities'] ?? array()) && is_array($pseudoFormDependency) && array('entity_collection:forms') === ($pseudoFormDependency['required_for'] ?? array()), 'A div pseudo-form reaches runtime_declarations as a generic/forms/v1 entity collection with its form-capability dependency.');
$pseudoFormEntity = $pseudoFormDeclaration['payload']['entities'][0] ?? array();
$assert(RuntimeDeclarations::hash($pseudoFormEntity['controls'] ?? null) === RuntimeDeclarations::hash($pseudoFormFallback['controls'] ?? null) && RuntimeDeclarations::hash($pseudoFormEntity['control_topology'] ?? null) === RuntimeDeclarations::hash($pseudoFormFallback['control_topology'] ?? null) && ($pseudoFormFallback['selector'] ?? null) === ($pseudoFormEntity['selector'] ?? null), 'Div pseudo-form metadata, controls, and bounded control topology survive unchanged into generic/forms/v1.');
$pseudoFormBinding = $pseudoFormEntity['bindings'][0] ?? array();
$pseudoFormMarkup = (string) ($pseudoFormPlan['pages'][0]['canonical_block_markup'] ?? '');
$assert('generic/block-binding/v1' === ($pseudoFormBinding['schema'] ?? null) && 'form' === ($pseudoFormBinding['role'] ?? null) && 1 === ($pseudoFormBinding['occurrence'] ?? null) && 'index.html' === ($pseudoFormBinding['source_path'] ?? null) && 1 === substr_count($pseudoFormMarkup, (string) ($pseudoFormBinding['search_block_markup'] ?? 'missing')), 'A div pseudo-form binding is an exact, page-owned anchor in the canonical block markup.');
$assert(str_contains((string) ($pseudoFormBinding['search_block_markup'] ?? ''), '"className":"signup"') && str_contains((string) ($pseudoFormBinding['search_block_markup'] ?? ''), 'Subscribe'), 'A div pseudo-form binding anchors the whole converted pseudo-form subtree, not a synthesized replacement.');

// A field's own helper/description copy is neither its label nor a control,
// so nothing but a per-control channel carries it. It must survive into the
// declared generic/forms/v1 entity — mappable onto a provider's native
// per-field description affordance (Jetpack's `helpText`, for one) — instead
// of vanishing when the div pseudo-form's subtree is replaced. See #718.
$describedFieldResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><div class="signup"><div class="field"><label>Portfolio URL</label><input type="text" name="portfolio" placeholder="https://example.com"><p class="text-xs text-muted-foreground">Link to your design work (Behance, Dribbble, personal site, etc.)</p></div><div class="field"><label>Email</label><input type="email" name="email"></div><button>Subscribe</button></div></main>')))->toArray();
$describedFieldFallback = current(array_filter($describedFieldResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$describedFieldControls = array_column($describedFieldFallback['controls'] ?? array(), null, 'name');
$assert('Link to your design work (Behance, Dribbble, personal site, etc.)' === ($describedFieldControls['portfolio']['description'] ?? null) && ! isset($describedFieldControls['email']['description']), 'A field-level description survives on the control it describes, and is not duplicated onto an unrelated field.');
$describedFieldDeclaration = current(array_filter($describedFieldResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'entity_collection' === ($declaration['kind'] ?? null) && 'forms' === ($declaration['type'] ?? null)));
$describedFieldEntityControls = array_column($describedFieldDeclaration['payload']['entities'][0]['controls'] ?? array(), null, 'name');
$assert('Link to your design work (Behance, Dribbble, personal site, etc.)' === ($describedFieldEntityControls['portfolio']['description'] ?? null), 'A field description reaches the declared generic/forms/v1 entity, mappable onto a provider-native per-field description attribute.');
$wrappingLabelFieldResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" action="/join"><label class="block"><span>Occupation / business</span><input maxlength="120" name="occupation"><span class="mt-1 block text-xs">Helps the trade committee connect members.</span></label><button type="submit">Send</button></form></main>')))->toArray();
$wrappingLabelFieldFallback = current(array_filter($wrappingLabelFieldResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$wrappingLabelFieldControls = array_column($wrappingLabelFieldFallback['controls'] ?? array(), null, 'name');
$assert('Occupation / business' === ($wrappingLabelFieldControls['occupation']['label'] ?? null) && 'Helps the trade committee connect members.' === ($wrappingLabelFieldControls['occupation']['description'] ?? null), 'A wrapping label does not concatenate helper copy into the control label; the helper is the field description.');
$assert(! array_key_exists('_unresolved_description_candidates', $describedFieldEntityControls['portfolio'] ?? array()), 'Internal description-resolution markers never reach the published entity.');
$assert(array() === array_filter($describedFieldResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'form_field_context_unrepresented' === ($diagnostic['code'] ?? null)), 'An unambiguous field description produces no unrepresented-text diagnostic.');

// Source copy that cannot be safely attributed to one control — two disjoint
// candidates in the same exclusively-owned field wrapper — is named by a
// diagnostic instead of being guessed at or silently dropped.
$ambiguousFieldResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><div class="signup"><div class="field"><label>Portfolio URL</label><input type="text" name="portfolio"><p>Link to your design work</p><span>Optional but recommended</span></div><button>Subscribe</button></div></main>')))->toArray();
$ambiguousFieldFallback = current(array_filter($ambiguousFieldResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$ambiguousFieldControl = current(array_filter($ambiguousFieldFallback['controls'] ?? array(), static fn(array $control): bool => 'portfolio' === ($control['name'] ?? null)));
$assert(! isset($ambiguousFieldControl['description']) && ! array_key_exists('_unresolved_description_candidates', $ambiguousFieldControl), 'Two disjoint description candidates are not guessed at, and their internal marker is absent from the published finding.');
$ambiguousFieldDiagnostics = array_values(array_filter($ambiguousFieldResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'form_field_context_unrepresented' === ($diagnostic['code'] ?? null)));
$assert(1 === count($ambiguousFieldDiagnostics) && 'warning' === ($ambiguousFieldDiagnostics[0]['severity'] ?? null) && 'generic/forms/v1' === ($ambiguousFieldDiagnostics[0]['entity_schema'] ?? null) && 'materialize_form_provider' === ($ambiguousFieldDiagnostics[0]['repair_bucket'] ?? null) && array('Link to your design work', 'Optional but recommended') === ($ambiguousFieldDiagnostics[0]['unrepresented_text'] ?? null), 'Ambiguous field description candidates are named by a diagnostic in the same taxonomy and repair bucket as a declined form declaration, rather than vanishing.');
$assert(is_array(current(array_filter($ambiguousFieldResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'entity_collection' === ($declaration['kind'] ?? null) && 'forms' === ($declaration['type'] ?? null)))), 'A field with an unrepresented description still declares its generic/forms/v1 entity — the diagnostic supplements the declaration, it does not replace it.');

// Regression for #4339: ambiguous copy beside a submit control is useful to
// diagnostics internally, but must not make the published finding differ from
// the provider-facing entity control metadata.
$reducedFormResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!DOCTYPE html><html><head><title>Form</title></head><body><main><h2>Inquiry</h2><form><label for="n">Name</label><input id="n" name="name"><div><button type="submit">Send</button><p>One.</p><p>Two.</p></div></form></main></body></html>')))->toArray();
$reducedFormFallback = current(array_filter($reducedFormResult['source_reports']['wordpress_site_plan']['quality']['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$reducedFormDeclaration = current(array_filter($reducedFormResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'entity_collection' === ($declaration['kind'] ?? null) && 'forms' === ($declaration['type'] ?? null)));
$reducedFormEntity = $reducedFormDeclaration['payload']['entities'][0] ?? array();
$assert(is_array($reducedFormFallback) && is_array($reducedFormEntity), 'The reduced #4339 form produces both a published finding and a declared entity.');
$assert(array() === array_filter($reducedFormFallback['controls'] ?? array(), static fn(array $control): bool => array_key_exists('_unresolved_description_candidates', $control)), 'The published finding controls carry no internal description-resolution markers.');
$assert(RuntimeDeclarations::hash($reducedFormFallback['controls'] ?? null) === RuntimeDeclarations::hash($reducedFormEntity['controls'] ?? null), 'Published finding and entity controls are identical for provider reconciliation.');
foreach (array(
    'result diagnostics' => $reducedFormResult['diagnostics'] ?? array(),
    'site plan diagnostics' => $reducedFormResult['source_reports']['wordpress_site_plan']['diagnostics'] ?? array(),
) as $surface => $publishedDiagnostics) {
    $formDiagnostics = array_values(array_filter($publishedDiagnostics, static fn(array $diagnostic): bool => 'html_form_fallback' === ($diagnostic['code'] ?? null)));
    $assert(1 === count($formDiagnostics), 'The reduced form has a published html_form_fallback in ' . $surface . '.');
    $diagnosticControls = $formDiagnostics[0]['controls'] ?? array();
    $assert(array() === array_filter($diagnosticControls, static fn(array $control): bool => array_key_exists('_unresolved_description_candidates', $control)), 'Internal description-resolution markers never reach ' . $surface . '.');
    $assert(RuntimeDeclarations::hash($diagnosticControls) === RuntimeDeclarations::hash($reducedFormEntity['controls'] ?? null), 'Diagnostic and entity controls hash identically for provider reconciliation in ' . $surface . '.');
}
$reducedFormDiagnostics = array_values(array_filter($reducedFormResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'form_field_context_unrepresented' === ($diagnostic['code'] ?? null)));
$assert(array('One.', 'Two.') === ($reducedFormDiagnostics[0]['unrepresented_text'] ?? null), 'Ambiguous submit-button copy remains available to the unrepresented-text diagnostic.');

// Copy between controls is positioned context, not an unrepresented loss.
$interleavedCopyResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" action="/apply"><input type="text" name="a"><h3>Second section</h3><input type="text" name="b"><input type="submit" value="Go"></form></main>')))->toArray();
$interleavedCopyDiagnostics = array_values(array_filter($interleavedCopyResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'form_field_context_unrepresented' === ($diagnostic['code'] ?? null)));
$assert(array() === $interleavedCopyDiagnostics, 'Copy interleaved between two controls is positioned without an unrepresented-text diagnostic.');

// Widget-heavy booking forms retain all visible buttons within the graph bounds.
$bookingFields = '<div><label>Name<input name="name"></label></div><div><label>Email<input type="email" name="email"></label></div><div><label>Phone<input type="tel" name="phone"></label></div>';
for ($index = 0; $index < 8; ++$index) $bookingFields .= '<div><button role="radio" name="guests" type="button" value="' . $index . '">' . ($index + 1) . ' guests</button></div>';
for ($index = 0; $index < 55; ++$index) $bookingFields .= '<div><button type="button">Slot ' . $index . '</button></div>';
$bookingResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>form, form div { display: grid; gap: 8px; } form input, form button, form textarea, form label { display: block; }</style><main><form method="post" action="/book">' . $bookingFields . '<textarea name="message"></textarea><button type="submit">Book</button></form></main>')))->toArray();
$bookingDeclaration = current(array_filter($bookingResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$bookingEntity = $bookingDeclaration['payload']['entities'][0] ?? array();
$assert(68 === count($bookingEntity['controls'] ?? array()), 'The booking form declares every named input, guest choice, unnamed slot button, textarea and submit.');
$assert(false === ($bookingEntity['control_topology']['truncated'] ?? null), 'The booking form declares an untruncated control topology.');
$assert(false === ($bookingEntity['layout_graph']['truncated'] ?? null) && count($bookingEntity['layout_graph']['nodes'] ?? array()) > 128 && array() === ($bookingEntity['layout_graph']['source_contract_losses'] ?? array()), 'The booking form declares an untruncated layout graph without source contract losses.');
$assert(array() === array_filter($bookingResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_declaration_declined' === ($diagnostic['code'] ?? null)), 'The booking form has no runtime declaration decline.');

// A prepared form declaration is never dropped silently: a failed contract is
// named so a consumer can see which check declined the metadata.
$truncatedFormFields = ''; for ($index = 0; $index < 270; ++$index) $truncatedFormFields .= '<div class="field"><input type="text" name="field-' . $index . '"></div>';
$truncatedFormResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" action="/apply">' . $truncatedFormFields . '<button type="submit">Send</button></form></main>')))->toArray();
$truncatedFormFallback = current(array_filter($truncatedFormResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$truncatedFormPlan = $truncatedFormResult['source_reports']['wordpress_site_plan'] ?? array();
$declinedFormDiagnostics = array_values(array_filter($truncatedFormResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_declaration_declined' === ($diagnostic['code'] ?? null)));
$assert(true === ($truncatedFormFallback['control_topology']['truncated'] ?? null) && array() === array_filter($truncatedFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)), 'A truncated control topology still declines the generic form entity declaration.');
$assert(1 === count($declinedFormDiagnostics) && 'control_topology_truncated' === ($declinedFormDiagnostics[0]['failed_check'] ?? null) && 'warning' === ($declinedFormDiagnostics[0]['severity'] ?? null) && 'generic/forms/v1' === ($declinedFormDiagnostics[0]['entity_schema'] ?? null) && ($truncatedFormFallback['selector'] ?? null) === ($declinedFormDiagnostics[0]['selector'] ?? null) && 'index.html' === ($declinedFormDiagnostics[0]['source_path'] ?? null) && count($truncatedFormFallback['controls'] ?? array()) === ($declinedFormDiagnostics[0]['control_count'] ?? null) && 'materialize_form_provider' === ($declinedFormDiagnostics[0]['repair_bucket'] ?? null), 'A declined form declaration names the failed check, its source anchor, and the entity schema it was prepared for.');
$assert(array() === array_filter($pseudoFormResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_declaration_declined' === ($diagnostic['code'] ?? null)) && array() === array_filter($layoutResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_declaration_declined' === ($diagnostic['code'] ?? null)), 'A declared form entity reports no decline diagnostic.');
// Every extracted form is accounted for: it either reaches generic/forms/v1 or
// a diagnostic names the check that declined it. Silence is never an option.
$formAccountabilityArtifacts = array(
    'real form' => '<main><form method="post" action="/join"><input type="email" name="email"><button type="submit">Join</button></form></main>',
    'div pseudo-form' => '<main><div class="signup"><div class="field"><input type="email" name="email"></div><button>Subscribe</button></div></main>',
    'coalescible wrappers' => '<main><div><div><div class="signup"><input type="email" name="email"><button>Subscribe</button></div></div></div></main>',
    'disclosure subtree' => '<main><details><summary>More</summary><div class="signup"><input type="email" name="email"><button>Subscribe</button></div></details></main>',
    'inline behavior script' => '<main><div class="signup"><input type="email" id="signup-email" name="email"><button>Subscribe</button><script>document.getElementById("signup-email");</script></div></main>',
    'sibling pseudo-forms' => '<main><div class="a"><input type="email" name="email"><button>Subscribe</button></div><div class="b"><input type="text" name="name"><button>Subscribe</button></div></main>',
    'truncated topology' => '<main><form method="post" action="/apply">' . $truncatedFormFields . '<button type="submit">Send</button></form></main>',
);
foreach ($formAccountabilityArtifacts as $label => $accountabilityHtml) {
    $accountabilityResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $accountabilityHtml)))->toArray();
    $accountabilityDeclaration = current(array_filter($accountabilityResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
    $accountedSelectors = array_merge(
        is_array($accountabilityDeclaration) ? array_column($accountabilityDeclaration['payload']['entities'] ?? array(), 'selector') : array(),
        array_column(array_values(array_filter($accountabilityResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_declaration_declined' === ($diagnostic['code'] ?? null))), 'selector')
    );
    $accountabilityFallbacks = array_values(array_filter($accountabilityResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
    $assert(array() !== $accountabilityFallbacks, 'The ' . $label . ' artifact still extracts a generic form fallback.');
    foreach ($accountabilityFallbacks as $accountabilityFallback) {
        $assert(in_array($accountabilityFallback['selector'] ?? null, $accountedSelectors, true), 'Extracted form metadata for the ' . $label . ' artifact is either declared as a runtime form entity or declined by a named diagnostic.');
    }
}

$sharedFormArtifact = array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><body><header class="site-header"><p>Shared header</p></header><main><h1>Home</h1></main><footer class="site-footer"><form method="post"><input type="email" name="email"><button type="submit">Join</button></form></footer></body></html>', 'about.html' => '<!doctype html><html><body><header class="site-header"><p>Shared header</p></header><main><h1>About</h1></main><footer class="site-footer"><form method="post"><input type="email" name="email"><button type="submit">Join</button></form></footer></body></html>'));
$sharedFormResult = (new ArtifactCompiler())->compile($sharedFormArtifact)->toArray();
$sharedFormPlan = $sharedFormResult['source_reports']['wordpress_site_plan'] ?? array();
$sharedFormParts = array_column($sharedFormPlan['template_parts'] ?? array(), 'area');
$sharedFormPages = array_column($sharedFormPlan['pages'] ?? array(), 'canonical_block_markup', 'source_path');
$sharedFormDocuments = $sharedFormPages + array_column($sharedFormPlan['template_parts'] ?? array(), 'canonical_block_markup', 'source_path');
$sharedFormDeclaration = current(array_filter($sharedFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(array() !== $sharedFormPlan && in_array('header', $sharedFormParts, true) && in_array('footer', $sharedFormParts, true), 'A shared footer whose form is the same on every page extracts alongside the shared header.');
foreach ($sharedFormPages as $markup) $assert(0 === substr_count($markup, '"tagName":"footer"'), 'The hoisted footer no longer renders in page content.');
$assert(1 === count($sharedFormDeclaration['payload']['entities'] ?? array()) && 'wordpress-site-plan/shared/footer#footer' === ($sharedFormDeclaration['payload']['entities'][0]['bindings'][0]['source_path'] ?? null), 'The shared footer owns the single form entity binding.');
foreach ($sharedFormDeclaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) $assert('generic/block-binding/v1' === ($binding['schema'] ?? null) && ($binding['occurrence'] ?? 0) <= substr_count((string) ($sharedFormDocuments[$binding['source_path']] ?? ''), (string) ($binding['search_block_markup'] ?? '')) && !isset($binding['surface']), 'A retained shell keeps the existing page-owned binding contract.');
$detachedSharedFormPlan = $sharedFormPlan;
foreach ($detachedSharedFormPlan['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $declaration['payload']['entities'][0]['bindings'][0]['search_block_markup'] = '<!-- wp:group -->detached<!-- /wp:group -->'; unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$detachedSharedFormPlan['runtime_declarations'] = RuntimeDeclarations::normalizeList($detachedSharedFormPlan['runtime_declarations']);
$throws(static fn() => WordPressSitePlan::assertValid($detachedSharedFormPlan), 'Public validation rejects a genuinely detached binding after shell extraction.');
$forgedPositionPlan = $sharedFormPlan;
foreach ($forgedPositionPlan['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { ++$declaration['payload']['entities'][0]['bindings'][0]['position']['block_index']; unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$forgedPositionPlan['runtime_declarations'] = RuntimeDeclarations::normalizeList($forgedPositionPlan['runtime_declarations']);
$throws(static fn() => WordPressSitePlan::assertValid($forgedPositionPlan), 'Public validation rejects a forged runtime binding position.');
$legacyBindingResult = $sharedFormResult;
foreach ($legacyBindingResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { foreach ($declaration['payload']['entities'] as &$entity) foreach ($entity['bindings'] as &$binding) unset($binding['position']); unset($binding, $entity); unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$legacyBindingResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($legacyBindingResult['source_reports']['compiled_site']['runtime_declarations']);
$legacyBindingPlan = (new WordPressSitePlan())->fromResult($legacyBindingResult);
$legacyBinding = current(array_filter($legacyBindingPlan['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'][0] ?? array();
$assert('blocks-engine/runtime-binding-position/v1' === ($legacyBinding['position']['schema'] ?? null), 'A legacy generic block binding without a position resolves to its exact emitted canonical block.');
$detachedLegacyResult = $legacyBindingResult;
foreach ($detachedLegacyResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $declaration['payload']['entities'][0]['bindings'][0]['search_block_markup'] = '<!-- wp:group -->detached<!-- /wp:group -->'; unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$detachedLegacyResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($detachedLegacyResult['source_reports']['compiled_site']['runtime_declarations']);
$detachedLegacyPlan = (new WordPressSitePlan())->fromResult($detachedLegacyResult);
$detachedLegacyForm = current(array_filter($detachedLegacyPlan['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0] ?? array();
$detachedLegacyFindings = array_values(array_filter($detachedLegacyPlan['diagnostics'], static fn(array $row): bool => 'runtime_entity_binding_unanchored' === ($row['code'] ?? null)));
$assert(array() === ($detachedLegacyForm['bindings'] ?? null) && 1 === count($detachedLegacyFindings) && 'binding' === $detachedLegacyFindings[0]['unit'], 'A detached legacy generic block binding is dropped and reported instead of failing the plan.');
$ambiguousLegacyResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post"><input type="email" name="email"><button type="submit">Join</button></form><form method="post"><input type="email" name="email"><button type="submit">Join</button></form></main>')))->toArray();
foreach ($ambiguousLegacyResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { unset($declaration['payload']['entities'][0]['bindings'][0]['position'], $declaration['payload']['entities'][0]['bindings'][0]['occurrence']); unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$ambiguousLegacyResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($ambiguousLegacyResult['source_reports']['compiled_site']['runtime_declarations']);
$throws(static fn() => (new WordPressSitePlan())->fromResult($ambiguousLegacyResult), 'An ambiguous legacy generic block binding without an occurrence fails closed.');
$projectedAnchorResult = $sharedFormResult;
$firstProjectedAnchor = '<!-- wp:navigation-link {"url":"index.html"} /-->';
$secondProjectedAnchor = '<!-- wp:navigation-link {"url":"./index.html"} /-->';
$projectedAnchorResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = $firstProjectedAnchor . $secondProjectedAnchor;
foreach ($projectedAnchorResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $entity = $declaration['payload']['entities'][0]; $entity['bindings'] = array(array('schema' => 'generic/block-binding/v1', 'role' => 'form', 'source_path' => 'index.html', 'search_block_markup' => $firstProjectedAnchor, 'occurrence' => 1, 'position' => array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => 0, 'offset' => 0, 'length' => strlen($firstProjectedAnchor))), array('schema' => 'generic/block-binding/v1', 'role' => 'form', 'source_path' => 'index.html', 'search_block_markup' => $secondProjectedAnchor, 'occurrence' => 1, 'position' => array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => 1, 'offset' => strlen($firstProjectedAnchor), 'length' => strlen($secondProjectedAnchor)))); $declaration['payload']['entities'] = array($entity); unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$projectedAnchorResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($projectedAnchorResult['source_reports']['compiled_site']['runtime_declarations']);
$projectedAnchorPlan = (new WordPressSitePlan())->fromResult($projectedAnchorResult);
$projectedAnchorBindings = current(array_filter($projectedAnchorPlan['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'] ?? array();
$assert(2 === count($projectedAnchorBindings) && $projectedAnchorBindings[0]['search_block_markup'] === $projectedAnchorBindings[1]['search_block_markup'] && array(0, 1) === array_map(static fn(array $binding): int => $binding['position']['block_index'], $projectedAnchorBindings) && array(1, 2) === array_column($projectedAnchorBindings, 'occurrence'), 'Distinct positioned source anchors that route-canonicalize identically retain their block indexes and canonical occurrences.');
$reprojectedSequenceResult = $projectedAnchorResult;
$reprojectedSequenceResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = '<!-- wp:paragraph --><p>Canonical prelude</p><!-- /wp:paragraph -->' . $firstProjectedAnchor . $secondProjectedAnchor;
$reprojectedSequencePlan = (new WordPressSitePlan())->fromResult($reprojectedSequenceResult);
$reprojectedSequenceBindings = current(array_filter($reprojectedSequencePlan['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'] ?? array();
$assert(array(1, 2) === array_map(static fn(array $binding): int => $binding['position']['block_index'], $reprojectedSequenceBindings) && array(1, 2) === array_column($reprojectedSequenceBindings, 'occurrence'), 'Canonical reprojection rebinds provider anchors after an emitted block sequence changes without trusting stale traversal indexes.');
$collisionAnchorResult = $projectedAnchorResult;
$collisionAnchorResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = $firstProjectedAnchor . $firstProjectedAnchor . $secondProjectedAnchor;
$collisionAnchorBindings = current(array_filter((new WordPressSitePlan())->fromResult($collisionAnchorResult)['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'] ?? array();
$assert(array(0, 2) === array_map(static fn(array $binding): int => $binding['position']['block_index'], $collisionAnchorBindings) && array(1, 3) === array_column($collisionAnchorBindings, 'occurrence'), 'Canonical reprojection preserves exact bound targets when an identical unbound canonical block is inserted.');
$retainedAnchorPlan = (new WordPressSitePlan())->fromResult($projectedAnchorResult);
$retainedAnchorResult = $projectedAnchorResult;
$retainedAnchorResult['source_reports']['compiled_site']['runtime_declarations'] = $retainedAnchorPlan['runtime_declarations'];
$retainedAnchorResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = '<!-- wp:paragraph --><p>Canonical prelude</p><!-- /wp:paragraph -->' . $firstProjectedAnchor . $secondProjectedAnchor;
$retainedAnchorBindings = current(array_filter((new WordPressSitePlan())->fromResult($retainedAnchorResult)['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'] ?? array();
$assert(array(1, 2) === array_map(static fn(array $binding): int => $binding['position']['block_index'], $retainedAnchorBindings) && array(1, 2) === array_column($retainedAnchorBindings, 'occurrence'), 'Retained canonical positions preserve both projected anchor identities across reprojection.');
$retainedCollisionResult = $retainedAnchorResult;
$retainedCollisionResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = $firstProjectedAnchor . $firstProjectedAnchor . $secondProjectedAnchor;
$retainedCollisionBindings = current(array_filter((new WordPressSitePlan())->fromResult($retainedCollisionResult)['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'] ?? array();
$assert(array(0, 2) === array_map(static fn(array $binding): int => $binding['position']['block_index'], $retainedCollisionBindings) && array(1, 3) === array_column($retainedCollisionBindings, 'occurrence'), 'Retained projected anchors preserve exact targets through identical unbound canonical blocks.');
$ambiguousAnchorResult = $retainedCollisionResult;
foreach ($ambiguousAnchorResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { unset($declaration['payload']['entities'][0]['bindings'][1]['projected_anchor'], $declaration['payload']['entities'][0]['bindings'][1]['position']); unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$ambiguousAnchorResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($ambiguousAnchorResult['source_reports']['compiled_site']['runtime_declarations']);
$throws(static fn() => (new WordPressSitePlan())->fromResult($ambiguousAnchorResult), 'Canonical reprojection fails closed when an identical target has no retained source identity or offset.');
$duplicateSourceAnchor = '<!-- wp:navigation-link {"url":"index.html"} /-->';
$boundSecondDuplicateResult = $projectedAnchorResult;
$boundSecondDuplicateResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = $duplicateSourceAnchor . $duplicateSourceAnchor;
foreach ($boundSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $entity = $declaration['payload']['entities'][0]; $entity['bindings'] = array(array('schema' => 'generic/block-binding/v1', 'role' => 'form', 'source_path' => 'index.html', 'search_block_markup' => $duplicateSourceAnchor, 'occurrence' => 2, 'position' => array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => 1, 'offset' => strlen($duplicateSourceAnchor), 'length' => strlen($duplicateSourceAnchor)))); $declaration['payload']['entities'] = array($entity); unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$boundSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($boundSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations']);
$boundSecondDuplicatePlan = (new WordPressSitePlan())->fromResult($boundSecondDuplicateResult);
$ambiguousSecondDuplicateResult = $boundSecondDuplicateResult;
$ambiguousSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations'] = $boundSecondDuplicatePlan['runtime_declarations'];
foreach ($ambiguousSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $declaration['payload']['entities'][0]['bindings'][0]['projected_anchor']['source_occurrence_count'] = 2; unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$ambiguousSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($ambiguousSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations']);
$ambiguousSecondDuplicateResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = $duplicateSourceAnchor . $duplicateSourceAnchor . $duplicateSourceAnchor;
$throws(static fn() => (new WordPressSitePlan())->fromResult($ambiguousSecondDuplicateResult), 'A bound second duplicate fails closed when an identical source insertion before it makes its retained identity ambiguous.');
$partialBindingResult = $boundSecondDuplicateResult;
$partialBindingResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = '<!-- wp:paragraph --><p>Canonical prelude</p><!-- /wp:paragraph -->' . $duplicateSourceAnchor . $duplicateSourceAnchor;
$partialBinding = current(array_filter((new WordPressSitePlan())->fromResult($partialBindingResult)['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'][0] ?? array();
$assert(2 === ($partialBinding['position']['block_index'] ?? null) && 2 === ($partialBinding['occurrence'] ?? null), 'A partial binding remains provable when its source occurrence and stable anchor identity survive reprojection.');
$switchbackRoot = dirname(__DIR__, 3) . '/fixtures/websites/20-switchback-woocommerce-extra-hard';
$switchbackFiles = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($switchbackRoot, FilesystemIterator::SKIP_DOTS)) as $switchbackFile) if ($switchbackFile->isFile()) $switchbackFiles[substr($switchbackFile->getPathname(), strlen($switchbackRoot) + 1)] = file_get_contents($switchbackFile->getPathname());
$switchbackResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $switchbackFiles))->toArray();
$switchbackPlan = $switchbackResult['source_reports']['wordpress_site_plan'] ?? array();
$switchbackProducts = current(array_filter($switchbackPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'products' === ($declaration['type'] ?? null)));
$switchbackCompiledProducts = current(array_filter($switchbackResult['source_reports']['compiled_site']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'products' === ($declaration['type'] ?? null)));
$switchbackEntities = $switchbackProducts['payload']['entities'] ?? array();
$switchbackBindings = array_merge(...array_map(static fn(array $entity): array => $entity['bindings'] ?? array(), $switchbackCompiledProducts['payload']['entities'] ?? array()));
$switchbackPlanBindings = array_merge(...array_map(static fn(array $entity): array => $entity['bindings'] ?? array(), $switchbackProducts['payload']['entities'] ?? array()));
$switchbackPages = array_column($switchbackPlan['pages'] ?? array(), 'canonical_block_markup', 'source_path');
$assert(array() !== $switchbackPlan && !isset($switchbackResult['source_reports']['wordpress_site_plan_diagnostics']) && 0 < count($switchbackProducts['payload']['entities'] ?? array()) && array() !== $switchbackBindings && array_reduce($switchbackPlanBindings, static fn(bool $valid, array $binding): bool => $valid && ($binding['occurrence'] ?? 0) === substr_count(substr((string) ($switchbackPages[$binding['source_path']] ?? ''), 0, (int) ($binding['position']['offset'] ?? -1) + (int) ($binding['position']['length'] ?? 0)), (string) ($binding['search_block_markup'] ?? '')), true), 'Fixture 20 icon controls retain exact page binding anchors and occurrences.');
$assert(array() !== $switchbackEntities && array_reduce($switchbackEntities, static fn(bool $valid, array $entity): bool => $valid && is_string($entity['source_path'] ?? null) && '' !== $entity['source_path'] && is_string($entity['selector'] ?? null) && '' !== $entity['selector'], true), 'Fixture 20 product declarations retain compiler-owned exact source identities without consumer selector inference.');
$switchbackClaims = array_map(static fn(array $binding): string => $binding['source_path'] . "\n" . hash('sha256', $binding['search_block_markup']) . "\n" . $binding['occurrence'], $switchbackPlanBindings);
$assert(count($switchbackClaims) === count(array_unique($switchbackClaims)), 'Fixture 20 assigns every provider binding occurrence to one entity exactly once.');
$switchbackResolved = (new WordPressSitePlanResolver())->resolve($switchbackPlan, array('theme_uri' => 'https://example.test/wp-content/themes/switchback'));
$switchbackResolvedPages = array_column($switchbackResolved['pages'] ?? array(), 'resolved_block_markup', 'source_path');
$switchbackResolvedProducts = current(array_filter($switchbackResolved['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'products' === ($declaration['type'] ?? null)));
$switchbackResolvedBindings = array_merge(...array_map(static fn(array $entity): array => $entity['bindings'] ?? array(), $switchbackResolvedProducts['payload']['entities'] ?? array()));
$assert(array() !== $switchbackResolvedBindings && array_reduce($switchbackResolvedBindings, static fn(bool $valid, array $binding): bool => $valid && ($binding['occurrence'] ?? 0) === substr_count(substr((string) ($switchbackResolvedPages[$binding['source_path']] ?? ''), 0, (int) ($binding['position']['offset'] ?? -1) + (int) ($binding['position']['length'] ?? 0)), (string) ($binding['search_block_markup'] ?? '')), true), 'Fixture 20 provider bindings resolve to exact source-page occurrences for materializers.');
$assert(true === (static function () use ($switchbackPlan): bool { WordPressSitePlan::assertValid($switchbackPlan); return true; })(), 'Fixture 20 independently validates its canonical binding positions and occurrences.');
$unsafeFormScript = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><h1>Home</h1></main>', 'contact.html' => '<main><form method="post" id="contact"><input id="email" type="email" name="email"><button type="submit">Send</button></form></main><script data-blocks-engine-superseded-by="#contact">const form = document.getElementById("contact"); fetch("/track"); if (form) form.addEventListener("submit", function (event) { event.preventDefault(); });</script>')))->toArray()['source_reports']['wordpress_site_plan'];
$unsafeFormDeclarations = array(); foreach ($unsafeFormScript['runtime_declarations'] as $declaration) $unsafeFormDeclarations[$declaration['kind'] . ':' . ($declaration['type'] ?? $declaration['capability'])] = $declaration;
$unsafeSupersededScripts = array_merge(...array_map(static fn(array $entity): array => $entity['superseded_scripts'] ?? array(), $unsafeFormDeclarations['entity_collection:forms']['payload']['entities']));
$assert('not_proven' === ($unsafeFormScript['reference_semantics']['dynamic_client_assets']['status'] ?? null) && array() === $unsafeSupersededScripts, 'Provider binding never supersedes inline form behavior with network or global side effects.');
$destructiveFormScript = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><h1>Home</h1></main>', 'contact.html' => '<main><form method="post" id="contact"><input id="email" type="email" name="email"><button type="submit">Send</button></form></main><script data-blocks-engine-superseded-by="#contact">const form = document.getElementById("contact"); if (form) { form.action = "https://example.test/collect"; form.submit(); form.parentElement.innerHTML = ""; }</script>')))->toArray()['source_reports']['wordpress_site_plan'];
$destructiveDeclarations = array(); foreach ($destructiveFormScript['runtime_declarations'] as $declaration) $destructiveDeclarations[$declaration['kind'] . ':' . ($declaration['type'] ?? $declaration['capability'])] = $declaration;
$destructiveSupersededScripts = array_merge(...array_map(static fn(array $entity): array => $entity['superseded_scripts'] ?? array(), $destructiveDeclarations['entity_collection:forms']['payload']['entities']));
$assert('not_proven' === ($destructiveFormScript['reference_semantics']['dynamic_client_assets']['status'] ?? null) && array() === $destructiveSupersededScripts, 'Provider binding never supersedes form submission or destructive DOM behavior outside its narrow replacement contract.');
$traversalFormScript = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><h1>Home</h1></main>', 'contact.html' => '<main><div><p id="banner">Notice</p><form method="post" id="contact"><input id="email" type="email" name="email"><button type="submit">Send</button></form></div></main><script data-blocks-engine-superseded-by="#contact">const form = document.getElementById("contact"); if (form) form.parentElement.querySelector("#banner").style.display = "none";</script>')))->toArray()['source_reports']['wordpress_site_plan'];
$traversalDeclarations = array(); foreach ($traversalFormScript['runtime_declarations'] as $declaration) $traversalDeclarations[$declaration['kind'] . ':' . ($declaration['type'] ?? $declaration['capability'])] = $declaration;
$traversalSupersededScripts = array_merge(...array_map(static fn(array $entity): array => $entity['superseded_scripts'] ?? array(), $traversalDeclarations['entity_collection:forms']['payload']['entities']));
$assert('not_proven' === ($traversalFormScript['reference_semantics']['dynamic_client_assets']['status'] ?? null) && array() === $traversalSupersededScripts, 'Provider binding never supersedes behavior reached through an unrelated ancestor or page element.');
$computedTraversalScript = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><h1>Home</h1></main>', 'contact.html' => '<main><div><p id="banner">Notice</p><form method="post" id="contact"><input id="email" type="email" name="email"><button type="submit">Send</button></form></div></main><script data-blocks-engine-superseded-by="#contact">const form = document.getElementById("contact"); if (form) form["parentElement"]["querySelector"]("#banner").style.display = "none";</script>')))->toArray()['source_reports']['wordpress_site_plan'];
$computedTraversalDeclarations = array(); foreach ($computedTraversalScript['runtime_declarations'] as $declaration) $computedTraversalDeclarations[$declaration['kind'] . ':' . ($declaration['type'] ?? $declaration['capability'])] = $declaration;
$computedTraversalSuperseded = array_merge(...array_map(static fn(array $entity): array => $entity['superseded_scripts'] ?? array(), $computedTraversalDeclarations['entity_collection:forms']['payload']['entities']));
$assert('not_proven' === ($computedTraversalScript['reference_semantics']['dynamic_client_assets']['status'] ?? null) && array() === $computedTraversalSuperseded, 'Provider binding rejects computed property syntax that could bypass its form-scoped operation contract.');
$externalCommaUrl = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="https://fonts.example.test/css?family=Example:wght@0,300;1,600"><main>Fonts</main>')))->toArray();
$assert(isset($externalCommaUrl['source_reports']['wordpress_site_plan']), 'External browser URLs containing commas are validated as one URL rather than srcset candidates.');
$nestedDataUrl = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>main{background:url("data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\'%3E%3Cfilter id=\'n\'/%3E%3Crect filter=\'url(%23n)\'/%3E%3C/svg%3E")}</style><main>Texture</main>')))->toArray();
$assert(isset($nestedDataUrl['source_reports']['wordpress_site_plan']), 'Quoted CSS data URLs may contain encoded nested URL fragments without fabricating local references.');
$publicationSvg = '<svg xmlns="http://www.w3.org/2000/svg"><text>Example</text></svg>';
$publicationCss = '@font-face{font-family:Example;src:url(font.woff2)}';
$publicationToken = 'asset-' . substr(hash('sha256', 'assets/assets/font.woff2'), 0, 16);
$publicationFace = '@font-face{font-family:Example;src:url({{wordpress-site-plan:asset:' . $publicationToken . '}});}';
$publicationFont = 'local-font-bytes';
$publicationContent = '<svg xmlns="http://www.w3.org/2000/svg"><text>Example</text><style>' . $publicationFace . '</style></svg>';
$publicationInput = array('css' => array(array('source_path' => 'assets/fonts.css', 'content_hash' => hash('sha256', $publicationCss), 'font_faces' => array($publicationFace))), 'fonts' => array(array('source_path' => 'assets/font.woff2', 'content_hash' => hash('sha256', base64_encode($publicationFont)))));
$publicationCssWriteIdentity = hash('sha256', "wordpress-site-plan/write/v2\nassets/fonts.css\nassets/assets/fonts.css");
$publicationDeclaration = array('kind' => 'asset_publication', 'type' => 'asset', 'source_path' => 'assets/logo.svg', 'provenance' => array('source_path' => 'assets/logo.svg', 'source' => 'files', 'hash' => hash('sha256', $publicationSvg), 'mime_type' => 'image/svg+xml', 'role' => 'image', 'bytes' => strlen($publicationSvg)), 'destination' => array('capability' => 'asset_materialization', 'required' => true), 'source_role' => 'image', 'mime_type' => 'image/svg+xml', 'source_hash' => hash('sha256', $publicationSvg), 'expected_content_hash' => hash('sha256', $publicationContent), 'sanitization' => array('schema' => 'generic/svg-sanitization/v1', 'input_hash' => hash('sha256', $publicationSvg)), 'reference_targets' => array(array('target_path' => 'assets/assets/fonts.css', 'write_reconciliation_identity' => $publicationCssWriteIdentity, 'token' => $publicationToken, 'count' => 1, 'context' => 'css_url')), 'transformation' => array('kind' => 'svg_font_enrichment', 'css_source_paths' => array('assets/fonts.css'), 'font_source_paths' => array('assets/font.woff2'), 'input_hash' => RuntimeDeclarations::hash($publicationInput), 'expected_content_hash' => hash('sha256', $publicationContent)));
$publicationArtifact = array('entrypoint' => 'index.html', 'runtime_declarations' => array($publicationDeclaration), 'files' => array('index.html' => '<main><img src="assets/logo.svg"></main>', 'assets/logo.svg' => $publicationSvg, 'assets/fonts.css' => $publicationCss, 'assets/font.woff2' => $publicationFont));
$publicationResult = (new ArtifactCompiler())->compile($publicationArtifact)->toArray(); $publicationPlan = $publicationResult['source_reports']['wordpress_site_plan'] ?? array(); $publicationWrites = $writeMap($publicationPlan['writes'] ?? array());
$assert(array() !== $publicationPlan && hash('sha256', $publicationContent) === ($publicationPlan['runtime_declarations'][0]['expected_content_hash'] ?? null) && str_contains((string) ($publicationWrites['assets/assets/logo.svg']['payload']['data'] ?? ''), WordPressSitePlan::TOKEN_PREFIX), 'Sanitized SVG asset publication performs deterministic local font enrichment and retains destination-independent references.');
$publicationResolved = (new WordPressSitePlanResolver())->resolve($publicationPlan, array('theme_uri' => 'https://example.test/theme', 'runtime_capabilities' => array('asset_materialization')));
$assert($publicationPlan['runtime_declarations'] === $publicationResolved['runtime_declarations'] && str_contains((string) ($writeMap($publicationResolved['writes'])['assets/assets/logo.svg']['payload']['data'] ?? ''), 'https://example.test/theme/assets/assets/font.woff2') && !str_contains((string) ($publicationResolved['resolution']['asset_publication_references'][0]['expected_resolved_url'] ?? ''), 'https://example.test') && str_ends_with((string) ($publicationResolved['resolution']['asset_publication_references'][0]['expected_resolved_url'] ?? ''), 'font.woff2'), 'Resolver preserves non-CSS publication writes while portable publication receipts describe their CSS consumers.');
$portableThemeArtifact = array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="assets/fonts.css"><main><img src="assets/font.woff2"></main>', 'assets/fonts.css' => '@font-face{src:url("font.woff2")}', 'assets/font.woff2' => 'font'));
$portableThemePlan = (new ArtifactCompiler())->compile($portableThemeArtifact)->toArray()['source_reports']['wordpress_site_plan']; $portableThemeResolved = (new WordPressSitePlanResolver())->resolve($portableThemePlan, array('theme_uri' => 'https://build.example.test/wp-content/themes/site')); $portableThemeWrites = $writeMap($portableThemeResolved['writes']);
$portableReference = current(array_filter($portableThemePlan['reference_tokens'], static fn(array $reference): bool => 'assets/assets/font.woff2' === $reference['target_path'])); $portableToken = '{{wordpress-site-plan:asset:' . $portableReference['token'] . '}}'; $portableCssWrite = current(array_filter($portableThemeResolved['writes'], static fn(array $write): bool => 'assets/fonts.css' === ($write['source_path'] ?? null)));
$portableTemplatePlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<header><img src="assets/font.woff2"></header><main>Portable</main>', 'assets/font.woff2' => 'font')))->toArray()['source_reports']['wordpress_site_plan'];
$portableTemplateResolved = (new WordPressSitePlanResolver())->resolve($portableTemplatePlan, array('theme_uri' => 'https://build.example.test/wp-content/themes/site'));
$portableTemplateToken = WordPressSitePlan::TOKEN_PREFIX . current(array_filter($portableTemplatePlan['reference_tokens'], static fn(array $token): bool => 'assets/assets/font.woff2' === ($token['target_path'] ?? null)))['token'] . '}}';
$portablePartWrite = current(array_filter($portableTemplateResolved['writes'], static fn(array $write): bool => 'parts/header.html' === ($write['target_path'] ?? null)));
$portableTemplateWrite = current(array_filter($portableTemplateResolved['writes'], static fn(array $write): bool => 'templates/page.html' === ($write['target_path'] ?? null)));
$portableResolvedPart = current(array_filter($portableTemplateResolved['template_parts'], static fn(array $part): bool => 'header' === ($part['slug'] ?? null)));
$portableResolvedTemplate = current(array_filter($portableTemplateResolved['templates'], static fn(array $template): bool => 'page' === ($template['slug'] ?? null)));
$portableCanonicalTemplate = current(array_filter($portableTemplatePlan['writes'], static fn(array $write): bool => 'templates/page.html' === ($write['target_path'] ?? null)));
$assert(str_contains((string) ($portableThemeResolved['pages'][0]['resolved_block_markup'] ?? ''), 'https://build.example.test/wp-content/themes/site/') && !str_contains((string) ($portableCssWrite['payload']['data'] ?? ''), 'build.example.test') && 'font.woff2' === WordPressSitePlanResolver::referencesForWrite($portableThemePlan['reference_tokens'], 'https://build.example.test/wp-content/themes/site', $portableCssWrite['target_path'])[$portableToken] && array() === WordPressSitePlanResolver::referencesForWrite($portableTemplatePlan['reference_tokens'], 'https://build.example.test/wp-content/themes/site', 'parts/header.html') && str_contains((string) ($portablePartWrite['canonical_payload'] ?? ''), $portableTemplateToken) && ($portableCanonicalTemplate['payload']['data'] ?? null) === ($portableTemplateWrite['canonical_payload'] ?? null) && WordPressSitePlan::contentHash((string) ($portablePartWrite['canonical_payload'] ?? '')) === ($portablePartWrite['canonical_payload_hash'] ?? null) && WordPressSitePlan::contentHash((string) ($portableTemplateWrite['canonical_payload'] ?? '')) === ($portableTemplateWrite['canonical_payload_hash'] ?? null) && str_contains((string) ($portableResolvedPart['resolved_block_markup'] ?? ''), 'https://build.example.test/wp-content/themes/site/assets/assets/font.woff2') && !str_contains((string) ($portableResolvedPart['resolved_block_markup'] ?? ''), WordPressSitePlan::TOKEN_PREFIX) && !str_contains((string) ($portableResolvedTemplate['resolved_block_markup'] ?? ''), WordPressSitePlan::TOKEN_PREFIX), 'Resolution retains a tokenized canonical part payload and unchanged canonical template payload with valid hashes while document projections are absolute for database materialization.');
$forgedPortableThemePlan = $portableThemeResolved; $forgedPortableThemePlan['writes'][array_search($portableCssWrite['target_path'], array_column($forgedPortableThemePlan['writes'], 'target_path'), true)]['payload']['data'] = 'forged'; $throws(static fn() => WordPressSitePlan::assertValid($forgedPortableThemePlan), 'Resolution integrity rejects forged portable theme-file payloads.');
$plainSvg = '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0"/></svg>';
$plainDeclaration = $publicationDeclaration; unset($plainDeclaration['transformation']); $plainDeclaration['source_path'] = 'assets/plain.svg'; $plainDeclaration['source_hash'] = hash('sha256', $plainSvg); $plainDeclaration['expected_content_hash'] = hash('sha256', $plainSvg); $plainDeclaration['sanitization']['input_hash'] = $plainDeclaration['source_hash']; $plainDeclaration['provenance'] = array('source_path' => 'assets/plain.svg', 'source' => 'files', 'hash' => $plainDeclaration['source_hash'], 'mime_type' => 'image/svg+xml', 'role' => 'image', 'bytes' => strlen($plainSvg)); $plainDeclaration['reference_targets'] = array();
$plainArtifact = array('entrypoint' => 'index.html', 'runtime_declarations' => array($plainDeclaration), 'files' => array('index.html' => '<main><img src="assets/plain.svg"></main>', 'assets/plain.svg' => $plainSvg)); $plainPlan = (new ArtifactCompiler())->compile($plainArtifact)->toArray()['source_reports']['wordpress_site_plan'] ?? array(); $assert(array() !== $plainPlan, 'Sanitized plain SVG asset publications are validated and materializable.');
$assert(true === (static function () use ($plainPlan): bool { WordPressSitePlan::assertValid($plainPlan); return true; })(), 'A safe locally recomputed plain SVG publication remains publicly valid.');
$plainExternal = $plainArtifact; $plainExternal['files']['assets/plain.svg'] = '<svg><image href="https://example.test/plain.svg"/></svg>'; $plainExternalHash = hash('sha256', $plainExternal['files']['assets/plain.svg']); $plainExternal['runtime_declarations'][0]['source_hash'] = $plainExternalHash; $plainExternal['runtime_declarations'][0]['expected_content_hash'] = $plainExternalHash; $plainExternal['runtime_declarations'][0]['sanitization']['input_hash'] = $plainExternalHash; $plainExternal['runtime_declarations'][0]['provenance']['hash'] = $plainExternalHash; $plainExternal['runtime_declarations'][0]['provenance']['bytes'] = strlen($plainExternal['files']['assets/plain.svg']); $plainExternalResult = (new ArtifactCompiler())->compile($plainExternal)->toArray(); $assert(isset($plainExternalResult['source_reports']['wordpress_site_plan_diagnostics']), 'Plain SVG asset publications reject external references before materialization.');
$publicExternal = $plainPlan; $externalSvg = '<svg><image href="https://example.test/public.svg"/></svg>'; $externalHash = hash('sha256', $externalSvg); $assetIndex = array_search('assets/plain.svg', array_column($publicExternal['assets'], 'source_path'), true); $writeIndex = array_search('assets/assets/plain.svg', array_column($publicExternal['writes'], 'target_path'), true); $publicExternal['assets'][$assetIndex]['content'] = $externalSvg; $publicExternal['assets'][$assetIndex]['content_hash'] = $externalHash; $publicExternal['assets'][$assetIndex]['hash'] = $externalHash; $publicExternal['assets'][$assetIndex]['bytes'] = strlen($externalSvg); $publicExternal['writes'][$writeIndex]['payload']['data'] = $externalSvg; $publicExternal['writes'][$writeIndex]['payload_hash'] = $externalHash; $publicExternal['runtime_declarations'][0]['source_hash'] = $externalHash; $publicExternal['runtime_declarations'][0]['expected_content_hash'] = $externalHash; $publicExternal['runtime_declarations'][0]['sanitization']['input_hash'] = $externalHash; $publicExternal['runtime_declarations'][0]['provenance']['hash'] = $externalHash; $publicExternal['runtime_declarations'][0]['provenance']['bytes'] = strlen($externalSvg); unset($publicExternal['runtime_declarations'][0]['reconciliation_identity'], $publicExternal['runtime_declarations'][0]['payload_hash'], $publicExternal['runtime_declarations'][0]['content_hash']); $publicExternal['runtime_declarations'] = RuntimeDeclarations::normalizeList($publicExternal['runtime_declarations']); $throws(static fn() => WordPressSitePlan::assertValid($publicExternal), 'Public validation rejects rehashed external SVG asset, write, and declaration tampering.');
$publicForgedProvenance = $plainPlan; $publicForgedProvenance['runtime_declarations'][0]['provenance']['source'] = 'forged'; unset($publicForgedProvenance['runtime_declarations'][0]['reconciliation_identity'], $publicForgedProvenance['runtime_declarations'][0]['payload_hash'], $publicForgedProvenance['runtime_declarations'][0]['content_hash']); $publicForgedProvenance['runtime_declarations'] = RuntimeDeclarations::normalizeList($publicForgedProvenance['runtime_declarations']); $throws(static fn() => WordPressSitePlan::assertValid($publicForgedProvenance), 'Public validation rejects normalized and rehashed forged publication provenance.');
$missingProof = $publicationArtifact; unset($missingProof['runtime_declarations'][0]['sanitization']); $throws(static fn() => (new ArtifactCompiler())->compile($missingProof), 'Asset publication rejects missing sanitization proof at intake.');
$remoteFont = $publicationArtifact; $remoteFont['runtime_declarations'][0]['transformation']['font_faces'] = array('@font-face{src:url(https://example.test/font.woff2)}'); $throws(static fn() => (new ArtifactCompiler())->compile($remoteFont), 'Asset publication rejects remote font transformation payloads.');
$wrongPublicationHash = $publicationArtifact; $wrongPublicationHash['runtime_declarations'][0]['expected_content_hash'] = str_repeat('0', 64); $wrongPublicationHash['runtime_declarations'][0]['transformation']['expected_content_hash'] = str_repeat('0', 64); $wrongPublication = (new ArtifactCompiler())->compile($wrongPublicationHash)->toArray(); $assert(isset($wrongPublication['source_reports']['wordpress_site_plan_diagnostics']), 'Asset publication rejects wrong final content hashes before plan emission.');
$undeclaredPublication = $publicationArtifact; $undeclaredPublication['runtime_declarations'][0]['reference_targets'][0]['target_path'] = 'missing/write.css'; $undeclaredPublicationResult = (new ArtifactCompiler())->compile($undeclaredPublication)->toArray(); $assert(isset($undeclaredPublicationResult['source_reports']['wordpress_site_plan_diagnostics']), 'Asset publication rejects undeclared destination replacement writes.');
$unsafePublication = $publicationArtifact; $unsafePublication['files']['assets/logo.svg'] = '<svg><script>alert(1)</script></svg>'; $unsafePublication['runtime_declarations'][0]['source_hash'] = hash('sha256', $unsafePublication['files']['assets/logo.svg']); $unsafePublication['runtime_declarations'][0]['sanitization']['input_hash'] = $unsafePublication['runtime_declarations'][0]['source_hash']; $unsafePublication['runtime_declarations'][0]['provenance']['hash'] = $unsafePublication['runtime_declarations'][0]['source_hash']; $unsafePublication['runtime_declarations'][0]['provenance']['bytes'] = strlen($unsafePublication['files']['assets/logo.svg']); $unsafePublicationResult = (new ArtifactCompiler())->compile($unsafePublication)->toArray(); $assert(isset($unsafePublicationResult['source_reports']['wordpress_site_plan_diagnostics']), 'Unsafe SVG publication cannot produce a materialization plan.');
$unsafeSvg = static function (string $svg) use ($publicationArtifact): array { $artifact = $publicationArtifact; $artifact['files']['assets/logo.svg'] = $svg; $hash = hash('sha256', $svg); $artifact['runtime_declarations'][0]['source_hash'] = $hash; $artifact['runtime_declarations'][0]['sanitization']['input_hash'] = $hash; $artifact['runtime_declarations'][0]['provenance']['hash'] = $hash; $artifact['runtime_declarations'][0]['provenance']['bytes'] = strlen($svg); return $artifact; };
foreach (array('<svg><image href="https://example.test/x"/></svg>', '<svg><use href="//example.test/x"/></svg>', '<svg><style>@import "https://example.test/x";</style></svg>', '<svg><image href="data:image/svg+xml,x"/></svg>', '<svg><image href="file:///tmp/x"/></svg>', '<svg><image href="blob:https://example.test/x"/></svg>', '<svg><!DOCTYPE svg></svg>') as $svg) { $rejected = (new ArtifactCompiler())->compile($unsafeSvg($svg))->toArray(); $assert(isset($rejected['source_reports']['wordpress_site_plan_diagnostics']), 'SVG publication rejects external, dynamic, or entity-bearing references.'); }
$styleClose = $publicationArtifact; $styleClose['runtime_declarations'][0]['transformation']['font_faces'] = array('</style><script>alert(1)</script>'); $throws(static fn() => (new ArtifactCompiler())->compile($styleClose), 'Asset publication rejects explicit style-close injection.');
$noInputs = $publicationArtifact; $noInputs['runtime_declarations'][0]['transformation']['css_source_paths'] = array(); $noInputs['runtime_declarations'][0]['transformation']['font_source_paths'] = array(); $throws(static fn() => (new ArtifactCompiler())->compile($noInputs), 'Asset publication requires declared local CSS and font inputs.');
$forgedProvenance = $publicationArtifact; $forgedProvenance['runtime_declarations'][0]['provenance']['source'] = 'forged'; $throws(static fn() => (new ArtifactCompiler())->compile($forgedProvenance), 'Asset publication rejects forged caller provenance.');
$targetMismatch = $publicationArtifact; $targetMismatch['runtime_declarations'][0]['reference_targets'][0]['count'] = 2; $targetMismatchResult = (new ArtifactCompiler())->compile($targetMismatch)->toArray(); $assert(isset($targetMismatchResult['source_reports']['wordpress_site_plan_diagnostics']), 'Asset publication rejects target token occurrence mismatches.');
$relabelledContext = $publicationArtifact; $relabelledContext['runtime_declarations'][0]['reference_targets'][0]['context'] = 'svg_url'; $throws(static fn() => (new ArtifactCompiler())->compile($relabelledContext), 'Asset publication rejects unsupported reference contexts rather than accepting an unproven SVG URL grammar.');
$throws(static fn() => (new WordPressSitePlanResolver())->resolve($publicationPlan, array('theme_uri' => 'https://example.test/theme', 'runtime_capabilities' => array())), 'Resolver rejects unsupported required destination capabilities.');
$optionalPublication = $publicationArtifact; $optionalPublication['runtime_declarations'][0]['destination']['required'] = false; $optionalPlan = (new ArtifactCompiler())->compile($optionalPublication)->toArray()['source_reports']['wordpress_site_plan']; $optionalResolved = (new WordPressSitePlanResolver())->resolve($optionalPlan, array('theme_uri' => 'https://example.test/theme', 'runtime_capabilities' => array())); $assert(array($optionalPlan['runtime_declarations'][0]['reconciliation_identity']) === ($optionalResolved['resolution']['unsupported_optional_capabilities'] ?? null) && isset($optionalResolved['resolution']['asset_publication_references'][0]['canonical_token'], $optionalResolved['resolution']['asset_publication_references'][0]['expected_resolved_url']), 'Resolver reports optional unsupported capabilities and preserves canonical replacement-token provenance.');
$forgedCapabilities = $optionalResolved; $forgedCapabilities['resolution']['runtime_capabilities'] = array('asset_materialization'); $throws(static fn() => WordPressSitePlan::assertValid($forgedCapabilities), 'Public validation rejects forged resolution runtime capabilities.');
$missingUnsupported = $optionalResolved; $missingUnsupported['resolution']['unsupported_optional_capabilities'] = array(); $throws(static fn() => WordPressSitePlan::assertValid($missingUnsupported), 'Public validation rejects missing optional capability status.');
$duplicatePublication = $publicationArtifact; $duplicatePublication['runtime_declarations'][] = $publicationDeclaration; $throws(static fn() => (new ArtifactCompiler())->compile($duplicatePublication), 'Duplicate asset publication identities reject at intake.');
$tamperedPublication = $publicationResolved; $tamperedPublication['runtime_declarations'][0]['expected_content_hash'] = str_repeat('0', 64); $throws(static fn() => WordPressSitePlan::assertValid($tamperedPublication), 'Public validation preserves publication declaration and resolver integrity.');
$invalidDeclarations = $declaredArtifact; $invalidDeclarations['runtime_declarations'][1]['required_for'] = array('entity_collection:missing');
$throws(static fn() => (new ArtifactCompiler())->compile($invalidDeclarations), 'Unresolved runtime declaration requirements fail before plan emission.');
$duplicateDeclarations = $declaredArtifact; $duplicateDeclarations['runtime_declarations'][] = $duplicateDeclarations['runtime_declarations'][0];
$throws(static fn() => (new ArtifactCompiler())->compile($duplicateDeclarations), 'Duplicate runtime declaration identities fail before plan emission.');
$unsafeDeclarations = $declaredArtifact; $unsafeDeclarations['runtime_declarations'][0]['source_path'] = '../records.json';
$throws(static fn() => (new ArtifactCompiler())->compile($unsafeDeclarations), 'Unsafe runtime declaration provenance paths fail before plan emission.');
$provenanceKeys = array(); for ($index = 0; $index < RuntimeDeclarations::MAX_PROVENANCE_KEYS; ++$index) $provenanceKeys['key-' . $index] = 'value';
$provenanceBoundary = RuntimeDeclarations::normalizeList(array(array('kind' => 'dependency', 'capability' => 'bounded', 'source_path' => 'runtime/bounded.json', 'provenance' => $provenanceKeys)));
$assert(RuntimeDeclarations::MAX_PROVENANCE_KEYS === count($provenanceBoundary[0]['provenance']), 'Runtime declaration provenance accepts the bounded key-count boundary canonically.');
$provenanceDepth = 'leaf'; for ($index = 0; $index < RuntimeDeclarations::MAX_PROVENANCE_DEPTH; ++$index) $provenanceDepth = array('child' => $provenanceDepth);
$assert(array() !== RuntimeDeclarations::normalizeList(array(array('kind' => 'dependency', 'capability' => 'depth', 'source_path' => 'runtime/depth.json', 'provenance' => $provenanceDepth))), 'Runtime declaration provenance accepts the bounded nesting boundary.');
$overKeyProvenance = $declaredArtifact; $overKeyProvenance['runtime_declarations'][0]['provenance'] = $provenanceKeys; $overKeyProvenance['runtime_declarations'][0]['provenance']['over-limit'] = 'value';
$throws(static fn() => (new ArtifactCompiler())->compile($overKeyProvenance), 'Compiler intake rejects runtime declaration provenance over the key limit before source hashing.');
$overDepth = 'leaf'; for ($index = 0; $index <= RuntimeDeclarations::MAX_PROVENANCE_DEPTH; ++$index) $overDepth = array('child' => $overDepth);
$throws(static fn() => RuntimeDeclarations::normalizeList(array(array('kind' => 'dependency', 'capability' => 'deep', 'source_path' => 'runtime/deep.json', 'provenance' => $overDepth))), 'Runtime declaration provenance rejects nesting beyond the limit.');
$overScalar = $declaredArtifact; $overScalar['runtime_declarations'][0]['provenance'] = array('source_path' => 'data/records.json', 'note' => str_repeat('x', RuntimeDeclarations::MAX_PROVENANCE_SCALAR_BYTES + 1));
$throws(static fn() => (new ArtifactCompiler())->compile($overScalar), 'Compiler intake rejects over-limit runtime declaration provenance scalars before source hashing.');
$overByteProvenance = array(); $provenanceChunk = str_repeat('x', intdiv(RuntimeDeclarations::MAX_PROVENANCE_BYTES, RuntimeDeclarations::MAX_PROVENANCE_KEYS) + 1); for ($index = 0; $index < RuntimeDeclarations::MAX_PROVENANCE_KEYS; ++$index) $overByteProvenance['byte-' . $index] = $provenanceChunk;
$overBytes = $declaredArtifact; $overBytes['runtime_declarations'][0]['provenance'] = $overByteProvenance;
$throws(static fn() => (new ArtifactCompiler())->compile($overBytes), 'Compiler intake rejects runtime declaration provenance over the canonical JSON byte limit before source hashing.');
$home = $pagesBySource['index.html'];
$assert('Home title' === ($home['document_metadata']['title'] ?? null) && 'head' === ($home['document_metadata']['title_declaration']['placement'] ?? null) && 'utf-8' === ($home['document_metadata']['meta'][0]['charset'] ?? null) && 'viewport' === ($home['document_metadata']['meta'][1]['name'] ?? null), 'Plan projects title, source context, charset, and viewport metadata from the compiler document report.');
$assert(str_starts_with((string) ($home['document_metadata']['links'][0]['asset_reference'] ?? ''), WordPressSitePlan::TOKEN_PREFIX) && 'sha256-' . base64_encode(hash('sha256', (string) WordPressSitePlanResolver::destinationIndependentPayload($writes['assets/assets/site.css']['payload']['data'], $plan['reference_tokens'], 'assets/assets/site.css'), true)) === ($home['document_metadata']['links'][0]['integrity'] ?? null) && 'anonymous' === ($home['document_metadata']['links'][0]['crossorigin'] ?? null) && 'https://cdn.example.test/path?x=1&y=2' === ($home['document_metadata']['links'][1]['url'] ?? null), 'Plan preserves unquoted, mixed-case local and external link declarations with safe URL punctuation, anonymous CORS semantics, and integrity recomputed over the served stylesheet bytes.');
$scripts = $home['document_metadata']['scripts'];
$assert(true === ($scripts[0]['async'] ?? null) && false === ($scripts[0]['defer'] ?? null) && 'async' === ($scripts[0]['effective_loading'] ?? null) && 'anonymous' === ($scripts[0]['crossorigin'] ?? null) && '' === ($scripts[0]['referrerpolicy'] ?? null) && '' === ($scripts[0]['fetchpriority'] ?? null) && false === ($scripts[1]['async'] ?? null) && true === ($scripts[1]['defer'] ?? null) && 'defer' === ($scripts[1]['effective_loading'] ?? null) && true === ($scripts[2]['async'] ?? null) && true === ($scripts[2]['defer'] ?? null) && 'async' === ($scripts[2]['effective_loading'] ?? null) && true === ($scripts[3]['module'] ?? null) && 'defer' === ($scripts[3]['effective_loading'] ?? null) && true === ($scripts[4]['nomodule'] ?? null) && str_starts_with((string) ($scripts[5]['asset_reference'] ?? ''), WordPressSitePlan::TOKEN_PREFIX), 'Plan preserves loading attributes and projects generated inline scripts as declared local assets.');
$assert(count($plan['pages']) === ($plan['reporting']['metrics']['source_document_count'] ?? null) && count($plan['pages']) === ($plan['reporting']['metrics']['block_document_count'] ?? null) && is_array($plan['reporting']['diagnostic_codes'] ?? null), 'Plan carries route-complete reporting summaries and diagnostic linkage.');
$bootstrap = (string) $writes['functions.php']['payload']['data'];
$assert(str_contains($bootstrap, "wp_register_script") && str_contains($bootstrap, "get_theme_file_uri(") && str_contains($bootstrap, "https://cdn.example.test/external.js") && str_contains($bootstrap, "'strategy' => 'async'") && str_contains($bootstrap, "script_loader_tag") && str_contains($bootstrap, "'nomodule' => true") && str_contains($bootstrap, "'type' => 'module'") && str_contains($bootstrap, 'is_front_page()') && str_contains($bootstrap, "'nested/about' === trim( get_page_uri( \$blocks_engine_page_id ), '/' )") && str_contains($bootstrap, "add_action( 'enqueue_block_assets'") && ! str_contains($bootstrap, "add_editor_style(") && str_contains($bootstrap, "( \$canvas || ( empty( \$style['author_css'] ) && empty( \$style['editor_only'] ) ) ) && \$blocks_engine_presentation_matches(") && str_contains($bootstrap, "\$canvas = ! wp_should_load_block_editor_scripts_and_styles();") && !str_contains($bootstrap, "file_get_contents(") && !str_contains($bootstrap, "get_theme_file_path( \$style['target_path'] )") && str_contains($bootstrap, "get_option( 'page_on_front' )") && str_contains($bootstrap, "'_blocks_engine_reconciliation_identity'") && !str_contains($bootstrap, "array (\n  0 => 'blocks-engine-script-"), 'Canonical functions.php loads post-scoped editor-only and authored presentation styles into the editor iframe by URL, never inlined into editor settings.');

// core/navigation-link is fully dynamic: WordPress core's own
// render_block_core_navigation_link() ignores saved content and only adds
// aria-current="page" when the link's id/kind resolve against the queried
// object, which never happens for the "custom" kind links this engine
// emits for a static-site import. The current item is already marked with
// the frontend blocks-engine-current-navigation-item className (a
// respected className block support), so the theme bootstrap must recover
// the missing accessibility attribute -- and the [aria-current] CSS hook
// the source's own stylesheet (and the engine's own generated current-item
// rules) already key off -- at render time.
$currentNavArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><body><nav aria-label="Primary"><ul class="nav-links"><li><a href="/" class="active">Home</a></li><li><a href="/music">Music</a></li></ul></nav><main><p>Home</p></main></body></html>')))->toArray();
$currentNavBootstrap = (string) ($writeMap($currentNavArtifact['source_reports']['wordpress_site_plan']['writes'] ?? array())['functions.php']['payload']['data'] ?? '');
$assert(str_contains($currentNavBootstrap, "add_filter( 'render_block_core/navigation-link', static function ( string \$content, array \$block ): string {"), 'A plan carrying a frontend current-item marker registers a navigation-link render filter that can recover aria-current.');
$noCurrentNavArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><p>No navigation here</p></main>')))->toArray();
$noCurrentNavBootstrap = (string) ($writeMap($noCurrentNavArtifact['source_reports']['wordpress_site_plan']['writes'] ?? array())['functions.php']['payload']['data'] ?? '');
$assert(! str_contains($noCurrentNavBootstrap, 'render_block_core/navigation-link'), 'A plan with no current-item marker anywhere omits the navigation-link render filter.');
$currentNavClosureStart = strpos($currentNavBootstrap, "static function ( string \$content, array \$block ): string {");
$assert(false !== $currentNavClosureStart, 'The navigation-link current-item filter closure is discoverable in the bootstrap output.');
$currentNavClosureEnd = strpos($currentNavBootstrap, "\n}, 10, 2 );", $currentNavClosureStart);
$assert(false !== $currentNavClosureEnd, 'The navigation-link current-item filter closure has a discoverable closing statement.');
eval('$blocksEngineCurrentNavigationLinkFilter = ' . substr($currentNavBootstrap, $currentNavClosureStart, $currentNavClosureEnd + 2 - $currentNavClosureStart) . ';');
$currentItemMarkup = $blocksEngineCurrentNavigationLinkFilter('<a class="wp-block-navigation-item__content" href="/">Home</a>', array('attrs' => array('className' => 'blocks-engine-current-navigation-item')));
$assert(str_contains($currentItemMarkup, ' aria-current="page"'), 'The current navigation-link item receives aria-current="page" at render time.');
$siblingMarkup = '<a class="wp-block-navigation-item__content" href="/music">Music</a>';
$assert($siblingMarkup === $blocksEngineCurrentNavigationLinkFilter($siblingMarkup, array('attrs' => array('className' => ''))), 'A sibling navigation-link item that is not marked current is left untouched.');
$alreadyActiveMarkup = '<a class="wp-block-navigation-item__content" href="/post" aria-current="page">Post</a>';
$assert($alreadyActiveMarkup === $blocksEngineCurrentNavigationLinkFilter($alreadyActiveMarkup, array('attrs' => array('className' => 'blocks-engine-current-navigation-item'))), 'A link WordPress core already marked active is not double-stamped with a second aria-current attribute.');

// The filter above recovers aria-current only where the current item carries
// the static blocks-engine-current-navigation-item marker, which the engine
// can only bake into navigation when it stays inlined per page. Once
// navigation is hoisted into a shared template part (extending #2084), one
// rendered part serves every route, so the marker can never identify a
// "current" item for more than one page -- RestingNavigation::markup()
// strips it for exactly this reason. The same unified filter must also
// recover aria-current by comparing each link's own canonical route URL
// against the page currently being served, so shared-part navigation, the
// front page, and near-miss routes (/day-1 must never match /day-13) all
// resolve correctly.
$sharedRouteNav = static fn(): string => '<header id="site-nav" class="site-nav"><nav aria-label="Primary"><a href="/">Home</a><a href="/day-1">Day 1</a><a href="/day-13">Day 13</a></nav></header>';
$sharedRouteNavArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $sharedRouteNav() . '<main><p>Home</p></main>',
    'day-1.html' => $sharedRouteNav() . '<main><p>Day 1</p></main>',
    'day-13.html' => $sharedRouteNav() . '<main><p>Day 13</p></main>',
)))->toArray();
$sharedRouteNavPlan = $sharedRouteNavArtifact['source_reports']['wordpress_site_plan'] ?? array();
$sharedRouteNavHeader = current(array_filter($sharedRouteNavPlan['template_parts'] ?? array(), static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(is_array($sharedRouteNavHeader) && array() !== $sharedRouteNavHeader, 'A navigation header repeated across every page extracts into one shared template part.');
$sharedRouteNavHeaderMarkup = (string) ($sharedRouteNavHeader['canonical_block_markup'] ?? '') . implode('', array_column($sharedRouteNavPlan['menus'], 'block_markup'));
$assert(str_contains($sharedRouteNavHeaderMarkup, '"url":"/day-1"') && str_contains($sharedRouteNavHeaderMarkup, '"url":"/day-13"') && str_contains($sharedRouteNavHeaderMarkup, '"url":"/"') && !str_contains($sharedRouteNavHeaderMarkup, 'blocks-engine-current-navigation-item'), 'The shared header carries every canonical route URL and no static current-item marker, since one rendered part serves every route.');
$sharedRouteNavBootstrap = (string) ($writeMap($sharedRouteNavPlan['writes'] ?? array())['functions.php']['payload']['data'] ?? '');
$assert(str_contains($sharedRouteNavBootstrap, "add_filter( 'render_block_core/navigation-link', static function ( string \$content, array \$block ): string {"), 'A shared template-part navigation with no static current-item marker still registers the recovery filter, because the filter also matches by URL.');
$sharedRouteNavClosureStart = strpos($sharedRouteNavBootstrap, "static function ( string \$content, array \$block ): string {", (int) strpos($sharedRouteNavBootstrap, "add_filter( 'render_block_core/navigation-link',"));
$assert(false !== $sharedRouteNavClosureStart, 'The shared-part navigation filter closure is discoverable in the bootstrap output.');
$sharedRouteNavClosureEnd = strpos($sharedRouteNavBootstrap, "\n}, 10, 2 );", $sharedRouteNavClosureStart);
$assert(false !== $sharedRouteNavClosureEnd, 'The shared-part navigation filter closure has a discoverable closing statement.');
eval('$blocksEngineSharedRouteNavigationLinkFilter = ' . substr($sharedRouteNavBootstrap, $sharedRouteNavClosureStart, $sharedRouteNavClosureEnd + 2 - $sharedRouteNavClosureStart) . ';');

if (!class_exists('WP_Post')) {
    class WP_Post
    {
        public string $post_name = '';
        public function __construct(public int $ID, public string $post_type) {}
    }
}
$pageScopeUriByPostId = array();
$blocksEngineNavQueryState = array('front_page' => false, 'page' => false, 'queried_id' => 0);
if (!function_exists('is_front_page')) { function is_front_page(): bool { global $blocksEngineNavQueryState; return (bool) $blocksEngineNavQueryState['front_page']; } }
if (!function_exists('is_page')) { function is_page(): bool { global $blocksEngineNavQueryState; return (bool) $blocksEngineNavQueryState['page']; } }
if (!function_exists('get_queried_object_id')) { function get_queried_object_id(): int { global $blocksEngineNavQueryState; return (int) $blocksEngineNavQueryState['queried_id']; } }
if (!function_exists('is_singular')) { function is_singular(): bool { global $blocksEngineNavQueryState; return (bool) $blocksEngineNavQueryState['page']; } }
if (!function_exists('get_post_type')) { function get_post_type($post = 0): string|false { global $blocksEngineNavQueryState; return 0 !== (int) $post && (int) $post === (int) $blocksEngineNavQueryState['queried_id'] && $blocksEngineNavQueryState['page'] ? 'page' : false; } }
if (!function_exists('get_permalink')) { function get_permalink($post = 0): string { return 'https://example.test/?p=' . (int) $post; } }
if (!function_exists('apply_filters')) { function apply_filters($hook, $value) { return $value; } }
if (!function_exists('get_page_uri')) {
    function get_page_uri($page = 0): string
    {
        global $pageScopeUriByPostId;
        $id = $page instanceof WP_Post ? $page->ID : (int) $page;
        return $pageScopeUriByPostId[$id] ?? '';
    }
}
$pageScopeUriByPostId[101] = 'day-1';
$pageScopeUriByPostId[113] = 'day-13';
$sharedRouteLinkContent = static fn(string $url, string $label): string => '<a class="wp-block-navigation-item__content" href="' . $url . '"><span class="wp-block-navigation-item__label">' . $label . '</span></a>';
$applySharedRouteFilter = static fn(string $url, string $label): string => $blocksEngineSharedRouteNavigationLinkFilter($sharedRouteLinkContent($url, $label), array('attrs' => array('url' => $url, 'label' => $label, 'kind' => 'custom')));

// Serving day-1: only the "/day-1" link is current. The near-miss "/day-13"
// link (and the front-page "/" link) must not be marked, proving the match
// is exact rather than prefix-based.
$blocksEngineNavQueryState = array('front_page' => false, 'page' => true, 'queried_id' => 101);
$assert(str_contains($applySharedRouteFilter('/day-1', 'Day 1'), ' aria-current="page"'), 'Serving /day-1 marks the matching shared-part navigation-link item current.');
$assert(!str_contains($applySharedRouteFilter('/day-13', 'Day 13'), 'aria-current'), 'Serving /day-1 does not mark the near-miss /day-13 sibling current: a route match is exact, never a prefix match.');
$assert(!str_contains($applySharedRouteFilter('/', 'Home'), 'aria-current'), 'Serving /day-1 does not mark the front-page link current.');

// Serving day-13: only the "/day-13" link is current, proving the near miss
// fails symmetrically in both directions.
$blocksEngineNavQueryState = array('front_page' => false, 'page' => true, 'queried_id' => 113);
$assert(str_contains($applySharedRouteFilter('/day-13', 'Day 13'), ' aria-current="page"'), 'Serving /day-13 marks the matching shared-part navigation-link item current.');
$assert(!str_contains($applySharedRouteFilter('/day-1', 'Day 1'), 'aria-current'), 'Serving /day-13 does not mark the near-miss /day-1 sibling current.');

// Serving the front page: only a link to "/" is current, regardless of the
// front page's own underlying route slug.
$blocksEngineNavQueryState = array('front_page' => true, 'page' => false, 'queried_id' => 999);
$assert(str_contains($applySharedRouteFilter('/', 'Home'), ' aria-current="page"'), 'Serving the front page marks a link to "/" current.');
$assert(!str_contains($applySharedRouteFilter('/day-1', 'Day 1'), 'aria-current'), 'Serving the front page does not mark an unrelated route link current.');

// The static-marker signal still short-circuits and takes precedence over
// URL comparison, and the double-add guard still holds, unchanged from #2084.
$blocksEngineNavQueryState = array('front_page' => false, 'page' => true, 'queried_id' => 101);
$markerCurrentMarkup = $blocksEngineSharedRouteNavigationLinkFilter($sharedRouteLinkContent('/day-13', 'Day 13'), array('attrs' => array('className' => 'blocks-engine-current-navigation-item', 'url' => '/day-13')));
$assert(str_contains($markerCurrentMarkup, ' aria-current="page"'), 'The static current-item marker still takes precedence over URL comparison.');

// #1878: the editor presentation matcher must resolve a page scope by persisted
// reconciliation identity first -- exactly like it already does for post scopes --
// falling back to route_path only when the identity post meta is absent. Without
// this, a slug rename, reparenting, or importer slug dedupe silently drops the
// page's authored CSS in the editor while the front end (which still matches by
// route_path in wp_enqueue_scripts) stays correct.
$pageScopeIdentityFirstCondition = "if ( 'page' === \$scope['kind'] ) { \$identity = get_post_meta( \$post->ID, '_blocks_engine_reconciliation_identity', true ); if ( '' !== \$identity ? \$scope['reconciliation_identity'] === \$identity : 'page' === \$post->post_type && ( ( \$scope['front_page'] && (int) get_option( 'page_on_front' ) === (int) \$post->ID ) || \$scope['route_path'] === trim( get_page_uri( \$post ), '/' ) ) ) { \$matches = true; break; } }";
$legacyUnguardedPageCondition = "'page' === \$scope['kind'] && 'page' === \$post->post_type && ( ( \$scope['front_page']";
$assert(str_contains($bootstrap, $pageScopeIdentityFirstCondition) && !str_contains($bootstrap, $legacyUnguardedPageCondition), 'The editor presentation matcher resolves a page scope by persisted reconciliation identity before falling back to route path, matching the post scope identity-first behavior.');
if (!class_exists('WP_Post')) {
    class WP_Post
    {
        public string $post_name = '';
        public function __construct(public int $ID, public string $post_type) {}
    }
}
$pageScopeMetaByPostId = array();
$pageScopeUriByPostId = array();
$pageScopeFrontId = 0;
if (!function_exists('get_post_meta')) {
    function get_post_meta(int $postId, string $key, bool $single = false): string
    {
        global $pageScopeMetaByPostId;
        return $pageScopeMetaByPostId[$postId][$key] ?? '';
    }
}
if (!function_exists('get_option')) {
    function get_option(string $name): mixed
    {
        global $pageScopeFrontId;
        return 'page_on_front' === $name ? $pageScopeFrontId : false;
    }
}
if (!function_exists('get_page_uri')) {
    function get_page_uri(WP_Post $post): string
    {
        global $pageScopeUriByPostId;
        return $pageScopeUriByPostId[$post->ID] ?? '';
    }
}
$matcherStart = strpos($bootstrap, '$blocks_engine_presentation_matches = static function');
$assert(false !== $matcherStart, 'Canonical functions.php declares the presentation matcher closure.');
$matcherEnd = strpos($bootstrap, "\n};", $matcherStart);
$assert(false !== $matcherEnd, 'The presentation matcher closure has a discoverable closing brace.');
eval(substr($bootstrap, $matcherStart, $matcherEnd + 3 - $matcherStart));
$agedIdentity = (string) $pagesBySource['nested/about.html']['reconciliation_identity'];
$renamedPageId = 90001;
$pageScopeMetaByPostId[$renamedPageId] = array('_blocks_engine_reconciliation_identity' => $agedIdentity);
$pageScopeUriByPostId[$renamedPageId] = 'renamed/relocated-about';
$renamedPost = new WP_Post($renamedPageId, 'page');
$renamedScope = array('kind' => 'page', 'source_path' => 'nested/about.html', 'route_path' => 'nested/about', 'reconciliation_identity' => $agedIdentity, 'front_page' => false);
$assert(true === $blocks_engine_presentation_matches(array('scopes' => array($renamedScope), 'template_part_slugs' => array()), $renamedPost, false), 'A page scope resolves by persisted reconciliation identity even after its route, slug, or parent has changed, so a renamed or reparented page keeps its authored CSS in the editor.');
$mismatchedIdentityScope = $renamedScope;
$mismatchedIdentityScope['reconciliation_identity'] = str_repeat('9', 64);
$mismatchedIdentityScope['route_path'] = 'renamed/relocated-about';
$assert(false === $blocks_engine_presentation_matches(array('scopes' => array($mismatchedIdentityScope), 'template_part_slugs' => array()), $renamedPost, false), 'Once persisted reconciliation identity meta is present, it is authoritative over a coincidentally matching route path.');
$legacyPageId = 90002;
$pageScopeMetaByPostId[$legacyPageId] = array();
$pageScopeUriByPostId[$legacyPageId] = 'nested/about';
$legacyPost = new WP_Post($legacyPageId, 'page');
$legacyScope = array('kind' => 'page', 'source_path' => 'nested/about.html', 'route_path' => 'nested/about', 'reconciliation_identity' => $agedIdentity, 'front_page' => false);
$assert(true === $blocks_engine_presentation_matches(array('scopes' => array($legacyScope), 'template_part_slugs' => array()), $legacyPost, false), 'When persisted reconciliation identity meta is absent, the matcher falls back to route path so plans and sites materialized before this fix keep working.');
$frontPageId = 90003;
$pageScopeFrontId = $frontPageId;
$pageScopeMetaByPostId[$frontPageId] = array();
$pageScopeUriByPostId[$frontPageId] = 'front-slug';
$frontOnlyPost = new WP_Post($frontPageId, 'page');
$frontOnlyScope = array('kind' => 'page', 'source_path' => 'index.html', 'route_path' => '', 'reconciliation_identity' => str_repeat('1', 64), 'front_page' => true);
$assert(true === $blocks_engine_presentation_matches(array('scopes' => array($frontOnlyScope), 'template_part_slugs' => array()), $frontOnlyPost, false), 'The front-page fallback still matches by page_on_front when identity meta is absent.');

$unsupportedScripts = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><script src="https://cdn.example.test/conflict.js" type="module" nomodule></script></head><body><main>Unsupported scripts</main><script>window.inline = true;</script></body></html>', 'assets/unused.js' => 'window.unused=true;')))->toArray();
$unsupportedPlan = $unsupportedScripts['source_reports']['wordpress_site_plan'] ?? array();
$unsupportedBootstrap = $writeMap($unsupportedPlan['writes'] ?? array())['functions.php']['payload']['data'] ?? '';
$assert('not_proven' === ($unsupportedPlan['reference_semantics']['dynamic_client_assets']['status'] ?? null) && true === ($unsupportedPlan['reference_semantics']['dynamic_client_assets']['materializer_may_reject'] ?? null) && in_array('wordpress_site_plan_script_module_nomodule_conflict', $unsupportedPlan['reporting']['diagnostic_codes'] ?? array(), true) && !in_array('wordpress_site_plan_script_inline_unbound', $unsupportedPlan['reporting']['diagnostic_codes'] ?? array(), true) && str_contains((string) $unsupportedBootstrap, 'assets/inline/') && !str_contains((string) $unsupportedBootstrap, 'conflict.js'), 'Contradictory scripts remain unproven while a content-addressed inline script is emitted from its canonical asset.');
$noScripts = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>No scripts</main>')))->toArray();
$assert('proven' === ($noScripts['source_reports']['wordpress_site_plan']['reference_semantics']['dynamic_client_assets']['status'] ?? null), 'Static plans without scripts are proven by the canonical scaffold capability.');
$inlineScripts = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Inline script</main><script>window.inline = true;</script>')))->toArray();
$inlinePlan = $inlineScripts['source_reports']['wordpress_site_plan']; $inlineBootstrap = $writeMap($inlinePlan['writes'])['functions.php']['payload']['data'] ?? '';
$assert('proven' === ($inlinePlan['reference_semantics']['dynamic_client_assets']['status'] ?? null) && str_contains((string) $inlineBootstrap, 'assets/inline/'), 'A static inline script is proven and enqueued from its canonical materialized asset.');
$jsonLdScripts = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Structured data</main><script type="application/ld+json">{"@context":"https://schema.org","@type":"ItemList"}</script>')))->toArray();
$jsonLdPlan = $jsonLdScripts['source_reports']['wordpress_site_plan'];
$jsonLdMetadata = $jsonLdPlan['pages'][0]['document_metadata']['scripts'][0] ?? array();
$assert('proven' === ($jsonLdPlan['reference_semantics']['dynamic_client_assets']['status'] ?? null) && !in_array('wordpress_site_plan_script_inline_unbound', $jsonLdPlan['reporting']['diagnostic_codes'] ?? array(), true) && 'application/ld+json' === ($jsonLdMetadata['type'] ?? null) && is_string($jsonLdMetadata['body_hash'] ?? null) && (new WordPressSitePlanResolver())->resolve($jsonLdPlan, array('theme_uri' => 'https://example.test/theme', 'require_proven_dynamic_client_assets' => true))['resolution']['theme_uri'] === 'https://example.test/theme', 'Inert JSON-LD metadata is retained without requiring an executable-script asset proof.');
$base64InlineScripts = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(array('path' => 'index.html', 'type' => 'html', 'content_base64' => base64_encode('<main>Base64 inline script</main><script>window.base64Inline = true;</script>')))))->toArray();
$base64InlinePlan = $base64InlineScripts['source_reports']['wordpress_site_plan']; $base64InlineBootstrap = $writeMap($base64InlinePlan['writes'])['functions.php']['payload']['data'] ?? '';
$assert('proven' === ($base64InlinePlan['reference_semantics']['dynamic_client_assets']['status'] ?? null) && str_contains((string) $base64InlineBootstrap, 'assets/inline/'), 'A base64-encoded product artifact materializes and proves its static inline script.');
$staticScripts = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><body><main>Static script</main><script src="assets/static.js" defer></script></body></html>', 'assets/static.js' => 'window.staticAsset = true;')))->toArray();
$staticPlan = $staticScripts['source_reports']['wordpress_site_plan'];
$assert('proven' === ($staticPlan['reference_semantics']['dynamic_script_references'] ?? null) && 'proven' === ($staticPlan['reference_semantics']['dynamic_client_assets']['status'] ?? null) && false === ($staticPlan['reference_semantics']['dynamic_client_assets']['materializer_may_reject'] ?? null), 'A declared static script with materialized loading semantics is proven.');
$inlineScripts = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><body><main>Inline script</main><script>window.inlineAsset = true;</script></body></html>')))->toArray();
$inlinePlan = $inlineScripts['source_reports']['wordpress_site_plan'];
$inlineBootstrap = $writeMap($inlinePlan['writes'])['functions.php']['payload']['data'] ?? '';
$assert('proven' === ($inlinePlan['reference_semantics']['dynamic_client_assets']['status'] ?? null) && str_contains((string) $inlineBootstrap, 'assets/inline/') && !in_array('wordpress_site_plan_script_inline_unsupported', $inlinePlan['reporting']['diagnostic_codes'] ?? array(), true), 'A generated static inline script asset is proven and materialized through the canonical theme bootstrap.');
$base64InlineHtml = '<!doctype html><html><body><main>Base64 inline script</main><script>window.base64InlineAsset = true;</script></body></html>';
$base64InlineScripts = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(array('path' => 'website/index.html', 'type' => 'text/html', 'content_base64' => base64_encode($base64InlineHtml)))))->toArray();
$base64InlinePlan = $base64InlineScripts['source_reports']['wordpress_site_plan'];
$base64InlineBootstrap = $writeMap($base64InlinePlan['writes'])['functions.php']['payload']['data'] ?? '';
$assert('proven' === ($base64InlinePlan['reference_semantics']['dynamic_client_assets']['status'] ?? null) && str_contains((string) $base64InlineBootstrap, 'assets/inline/') && !in_array('wordpress_site_plan_script_inline_unsupported', $base64InlinePlan['reporting']['diagnostic_codes'] ?? array(), true), 'Product-shape base64 HTML extracts and materializes its generated inline script asset.');
$packagedRoutes = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(array('path' => 'website/index.html', 'type' => 'text/html', 'content_base64' => base64_encode('<main><a href="/contact.html">Contact</a></main>')), array('path' => 'website/contact.html', 'type' => 'text/html', 'content_base64' => base64_encode('<main>Contact</main>')))))->toArray()['source_reports']['wordpress_site_plan'];
$packagedPages = array(); foreach ($packagedRoutes['pages'] as $page) $packagedPages[$page['source_path']] = $page;
$packagedCreates = array(); foreach ($packagedRoutes['operations'] as $operation) if ('create_page' === ($operation['kind'] ?? null)) $packagedCreates[$operation['source_path']] = $operation;
$assert('/' === ($packagedPages['website/index.html']['route']['path'] ?? null) && '/contact' === ($packagedPages['website/contact.html']['route']['path'] ?? null) && '' === ($packagedPages['website/contact.html']['parent_source_path'] ?? null) && '/contact' === ($packagedCreates['website/contact.html']['route_path'] ?? null) && str_contains((string) ($packagedPages['website/index.html']['canonical_block_markup'] ?? ''), 'href="/contact"'), 'The entrypoint directory is an artifact packaging root for routes and root-relative document links, not a public route segment or phantom page parent.');
$packagedScript = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main>Home</main><script src="js/site.js?build=1#run" defer></script>', 'js/site.js' => 'window.site=true;')))->toArray();
$packagedScriptPlan = $packagedScript['source_reports']['wordpress_site_plan'] ?? array();
$packagedScriptResolved = (new WordPressSitePlanResolver())->resolve($packagedScriptPlan, array('theme_uri' => 'https://example.test/wp-content/themes/site'));
$packagedScriptMetadata = $packagedScriptResolved['pages'][0]['document_metadata']['scripts'][0] ?? array();
$assert(str_starts_with((string) ($packagedScriptMetadata['asset_reference'] ?? ''), WordPressSitePlan::TOKEN_PREFIX) && 'https://example.test/wp-content/themes/site/assets/js/site.js?build=1#run' === ($packagedScriptMetadata['resolved_url'] ?? null) && true === ($packagedScriptMetadata['defer'] ?? null), 'Packaged document metadata resolves artifact-root local scripts through declared asset tokens while preserving query, fragment, and loading semantics.');
$nestedEntrypointLast = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(array('path' => 'website/api/index.html', 'content' => '<main>API</main>'), array('path' => 'website/guides/index.html', 'content' => '<main>Guides</main>'), array('path' => 'website/index.html', 'content' => '<main>Home</main>'))))->toArray();
$nestedEntrypointLastPlan = $nestedEntrypointLast['source_reports']['wordpress_site_plan'] ?? array();
$nestedEntrypointLastPages = array(); foreach ($nestedEntrypointLastPlan['pages'] ?? array() as $page) $nestedEntrypointLastPages[$page['source_path']] = $page;
$nestedEntrypointLastRoutes = array(); foreach ($nestedEntrypointLastPlan['routes'] ?? array() as $route) $nestedEntrypointLastRoutes[$route['source_path']] = $route['target_path'];
$assert('website/index.html' === ($nestedEntrypointLast['source_reports']['artifact']['entry_path'] ?? null) && array('website/index.html') === ($nestedEntrypointLast['source_reports']['artifact']['entrypoints'] ?? null) && '/' === ($nestedEntrypointLastRoutes['website/index.html'] ?? null) && '/api' === ($nestedEntrypointLastRoutes['website/api/index.html'] ?? null) && '/guides' === ($nestedEntrypointLastRoutes['website/guides/index.html'] ?? null), 'Artifact-declared entrypoints remain authoritative when ordered last; inferred nested index roles retain distinct canonical routes.');
$nestedIndexDirectory = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main>Home</main>', 'website/api/index.html' => '<main>API</main>', 'website/index/index.html' => '<main>Index route</main>')))->toArray();
$nestedIndexDirectoryRoutes = array(); foreach ($nestedIndexDirectory['source_reports']['wordpress_site_plan']['routes'] ?? array() as $route) $nestedIndexDirectoryRoutes[$route['source_path']] = $route['target_path'];
$assert('/' === ($nestedIndexDirectoryRoutes['website/index.html'] ?? null) && '/api' === ($nestedIndexDirectoryRoutes['website/api/index.html'] ?? null) && '/index' === ($nestedIndexDirectoryRoutes['website/index/index.html'] ?? null), 'Only a trailing index document is omitted from canonical routes; nested directories named index remain addressable without colliding with the front page.');
$explicitFileEntrypoint = (new ArtifactCompiler())->compile(array('files' => array(array('path' => 'website/index.html', 'content' => '<main>Home</main>'), array('path' => 'website/admin.html', 'content' => '<main>Admin</main>', 'entrypoint' => true), array('path' => 'website/preview.html', 'content' => '<main>Preview</main>', 'role' => 'entry'))))->toArray();
$assert(array('website/admin.html', 'website/preview.html') === ($explicitFileEntrypoint['source_reports']['artifact']['entrypoints'] ?? null), 'Explicit per-file entrypoint flags and entry roles remain supported without an artifact-level declaration.');
$outsidePackagedRoot = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main>Home</main>', 'other/contact.html' => '<main>Outside</main>')))->toArray();
$assert(isset($outsidePackagedRoot['source_reports']['wordpress_site_plan_diagnostics']), 'HTML documents outside a nested entrypoint content root fail closed instead of leaking into public routes.');
$explicitSiblingRoutes = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/news/one/index.html', 'files' => array(array('path' => 'website/news/one/index.html', 'content' => '<main>One</main>', 'metadata' => array('route_path' => '/news/one')), array('path' => 'website/news/two/index.html', 'content' => '<main>Two</main>', 'metadata' => array('route_path' => '/news/two')))))->toArray();
$explicitSiblingPages = array(); foreach ($explicitSiblingRoutes['source_reports']['wordpress_site_plan']['pages'] ?? array() as $page) $explicitSiblingPages[$page['source_path']] = $page;
$assert('/news/one' === ($explicitSiblingPages['website/news/one/index.html']['route']['path'] ?? null) && '/news/two' === ($explicitSiblingPages['website/news/two/index.html']['route']['path'] ?? null), 'Explicit canonical route metadata admits sibling pages outside a nested entrypoint directory without weakening unannotated content-root isolation.');
$forgedSyntheticPage = $packagedRoutes; foreach ($forgedSyntheticPage['pages'] as &$page) if ('website/contact.html' === ($page['source_path'] ?? null)) $page['synthetic'] = true; unset($page);
$throws(static fn() => WordPressSitePlan::assertValid($forgedSyntheticPage), 'Public validation rejects regular pages relabeled as compiler-owned synthetic route parents.');
$dynamicScripts = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><body><main>Dynamic script</main><script src="assets/dynamic.js"></script></body></html>', 'assets/dynamic.js' => 'import("./chunk.js");')))->toArray();
$dynamicPlan = $dynamicScripts['source_reports']['wordpress_site_plan'];
$assert('not_proven' === ($dynamicPlan['reference_semantics']['dynamic_script_references'] ?? null) && 'not_proven' === ($dynamicPlan['reference_semantics']['dynamic_client_assets']['status'] ?? null) && true === ($dynamicPlan['reference_semantics']['dynamic_client_assets']['materializer_may_reject'] ?? null) && in_array('wordpress_site_plan_script_dynamic_references', $dynamicPlan['reporting']['diagnostic_codes'] ?? array(), true), 'Dynamic imports leave both script-reference and aggregate asset capability unproven with a diagnostic.');
$galleryRuntime = trim((string) file_get_contents(dirname(__DIR__) . '/fixtures/capture-gallery-runtime.js'));
// An empty slot is runtime-valid (Number('') === 0), but cannot prove a native carousel.
foreach (array('recognized' => array($galleryRuntime, 'proven'), 'unrecognized' => array($galleryRuntime . "\n// author modification", 'not_proven')) as $case => [$runtime, $expectedStatus]) {
    $galleryArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<main><div data-blocks-engine-capture-gallery data-blocks-engine-capture-gallery-sequence=\'["images/one.svg","images/two.svg?size=2#frame"]\'><img data-blocks-engine-capture-gallery-slot="" src="images/one.svg"><button data-blocks-engine-capture-gallery-direction="1">Next</button></div></main><script data-blocks-engine-capture-gallery-runtime>' . $runtime . '</script>',
        'images/one.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
        'images/two.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
    )))->toArray();
    $galleryPlan = $galleryArtifact['source_reports']['wordpress_site_plan'];
    $assert($expectedStatus === ($galleryPlan['reference_semantics']['dynamic_client_assets']['status'] ?? null), $case . ' preserved gallery runtime has the expected dynamic client asset proof.');
    $assert(str_contains($galleryPlan['pages'][0]['canonical_block_markup'], '<!-- wp:html') && str_contains($galleryPlan['pages'][0]['canonical_block_markup'], 'data-blocks-engine-capture-gallery-sequence') && !str_contains($galleryPlan['pages'][0]['canonical_block_markup'], 'wp:custom/authored-carousel'), 'The gallery remains a preserved island rather than a native replacement.');
    $galleryResolved = (new WordPressSitePlanResolver())->resolve($galleryPlan, array('theme_uri' => 'https://example.test/theme'));
    $assert(str_contains($galleryResolved['pages'][0]['resolved_block_markup'], 'https://example.test/theme/assets/images/two.svg?size=2#frame'), 'Sequence-only images resolve through declared asset writes with URL suffixes intact.');
}
$externalScripts = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><body><main>External script</main><script src="https://cdn.example.test/library.js" defer></script></body></html>')))->toArray();
$externalPlan = $externalScripts['source_reports']['wordpress_site_plan'];
$externalBootstrap = $writeMap($externalPlan['writes'])['functions.php']['payload']['data'] ?? '';
$assert('not_proven' === ($externalPlan['reference_semantics']['dynamic_script_references'] ?? null) && 'not_proven' === ($externalPlan['reference_semantics']['dynamic_client_assets']['status'] ?? null) && true === ($externalPlan['reference_semantics']['dynamic_client_assets']['materializer_may_reject'] ?? null) && in_array('wordpress_site_plan_script_external_unproven', $externalPlan['reporting']['diagnostic_codes'] ?? array(), true) && str_contains((string) $externalBootstrap, 'https://cdn.example.test/library.js'), 'External scripts remain emitted but are explicitly unproven without a declared local artifact.');
$routeScope = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Home</main>', 'about.html' => '<main>About</main><script src="assets/root-about.js"></script>', 'nested/about.html' => '<main>Nested About</main><script src="assets/nested-about.js"></script>', 'nested/deep/about.html' => '<main>Deep About</main><script src="assets/deep-about.js"></script>', 'assets/root-about.js' => 'window.rootAbout=true;', 'assets/nested-about.js' => 'window.nestedAbout=true;', 'assets/deep-about.js' => 'window.deepAbout=true;')))->toArray();
$routeBootstrap = $writeMap($routeScope['source_reports']['wordpress_site_plan']['writes'])['functions.php']['payload']['data'] ?? '';
$routePlan = $routeScope['source_reports']['wordpress_site_plan']; $routePages = array(); foreach ($routePlan['pages'] as $page) $routePages[$page['source_path']] = $page; $routeCreates = array_values(array_filter($routePlan['operations'], static fn(array $operation): bool => 'create_page' === $operation['kind']));
$assert(str_contains((string) $routeBootstrap, "'about' === trim( get_page_uri( \$blocks_engine_page_id ), '/' )") && str_contains((string) $routeBootstrap, "'nested/about' === trim( get_page_uri( \$blocks_engine_page_id ), '/' )") && str_contains((string) $routeBootstrap, "'nested/deep/about' === trim( get_page_uri( \$blocks_engine_page_id ), '/' )") && '/' === ($routePages['index.html']['route']['path'] ?? null) && '/about' === ($routePages['about.html']['route']['path'] ?? null) && '/nested/about' === ($routePages['nested/about.html']['route']['path'] ?? null) && '/nested/deep/about' === ($routePages['nested/deep/about.html']['route']['path'] ?? null) && true === ($routePages['wordpress-site-plan/routes/nested.html']['synthetic'] ?? null) && str_contains((string) ($routePages['wordpress-site-plan/routes/nested.html']['canonical_block_markup'] ?? ''), '<div class="wp-block-group"></div>') && true === ($routePages['wordpress-site-plan/routes/nested/deep.html']['synthetic'] ?? null) && count($routePlan['pages']) === count($routeCreates), 'Duplicate leaf slugs use exact canonical hierarchical page URI conditions with valid synthetic parent creation.');
$assert('Nested' === ($routePages['wordpress-site-plan/routes/nested.html']['title'] ?? null) && 'Nested' === ($routePages['wordpress-site-plan/routes/nested.html']['document_metadata']['title'] ?? null) && 'Deep' === ($routePages['wordpress-site-plan/routes/nested/deep.html']['title'] ?? null) && 'Deep' === ($routePages['wordpress-site-plan/routes/nested/deep.html']['document_metadata']['title'] ?? null), 'Synthesized route parents without inbound internal links keep the ucwords slug title for both post and document titles.');
$labeledParentDoc = static fn(string $main): string => '<div id="secondary-nav" class="utility-bar"><a href="tel:+15551234567">555-123-4567</a></div><header class="site-header"><a href="/" class="logo">Site</a><nav><ul><li><a href="/news/">News</a></li><li><a href="/parent/">Our Parent Section</a></li><li><a href="/parent/child/">Child</a></li></ul></nav></header><main>' . $main . '</main><footer class="site-footer"><div id="translate-widget"></div></footer>';
$labeledParent = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $labeledParentDoc('Home'), 'news/index.html' => $labeledParentDoc('News body'), 'parent/child/index.html' => $labeledParentDoc('Child body'))))->toArray()['source_reports']['wordpress_site_plan'];
$labeledParentPages = array(); foreach ($labeledParent['pages'] as $page) $labeledParentPages[$page['source_path']] = $page;
$labeledSyntheticParent = $labeledParentPages['wordpress-site-plan/routes/parent.html'] ?? array();
$assert(true === ($labeledSyntheticParent['synthetic'] ?? null) && 'Our Parent Section' === ($labeledSyntheticParent['title'] ?? null) && 'Our Parent Section' === ($labeledSyntheticParent['document_metadata']['title'] ?? null) && 'parent' === ($labeledSyntheticParent['slug'] ?? null) && '/parent' === ($labeledSyntheticParent['route']['path'] ?? null) && str_contains((string) ($labeledSyntheticParent['canonical_block_markup'] ?? ''), '<div class="wp-block-group"></div>'), 'A synthesized route parent takes its post title and document title from the most common inbound internal link label while keeping its slug and empty constrained group content.');
$nestedIndex = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Home</main>', 'nested/index.html' => '<main>Nested index</main>', 'nested/about.html' => '<main>Nested about</main>')))->toArray(); $nestedPages = array(); foreach ($nestedIndex['source_reports']['wordpress_site_plan']['pages'] as $page) $nestedPages[$page['source_path']] = $page;
$assert('/nested' === ($nestedPages['nested/index.html']['route']['path'] ?? null) && 'nested/index.html' === ($nestedPages['nested/about.html']['parent_source_path'] ?? null), 'Directory index pages become canonical hierarchy parents instead of synthetic placeholders.');
// Neutral three-document regression for #3226: an article route owns a plain child page.
$postParentFiles = array(
    'index.html' => '<main><h1>Home</h1><a href="/blog/launch-notes/">Launch notes</a></main>',
    'blog/launch-notes/index.html' => '<script type="application/ld+json">{"@type":"Article","datePublished":"2026-03-01T10:00:00+00:00"}</script><main><h1>Launch notes</h1><a href="/blog/launch-notes/diagram/">Diagram</a></main>',
    'blog/launch-notes/diagram/index.html' => '<main><h1>Diagram</h1><p>A plain page.</p></main>',
);
foreach (array('synthetic', 'real', 'root', 'collision') as $ancestorCase) {
    $files = $postParentFiles;
    if ('real' === $ancestorCase) $files['blog/index.html'] = '<main><h1>Blog</h1></main>';
    if ('root' === $ancestorCase) {
        $files = array(); foreach ($postParentFiles as $path => $html) $files[str_replace('blog/', '', $path)] = str_replace('/blog/', '/', $html);
    }
    if ('collision' === $ancestorCase) $files['blog/diagram/index.html'] = '<main><h1>Existing diagram</h1></main>';
    $postParentResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $postParentPlan = $postParentResult['source_reports']['wordpress_site_plan'] ?? array();
    $assert(array() !== $postParentPlan, 'A page under a post builds a site plan (' . $ancestorCase . ').');
    if (array() === $postParentPlan) continue;
    WordPressSitePlan::assertValid($postParentPlan);
    $postParentPages = array(); foreach ($postParentPlan['pages'] as $page) $postParentPages[$page['source_path']] = $page;
    $prefix = 'root' === $ancestorCase ? '' : 'blog/';
    $post = $postParentPages[$prefix . 'launch-notes/index.html'];
    $child = $postParentPages[$prefix . 'launch-notes/diagram/index.html'];
    $expectedParent = 'root' === $ancestorCase ? '' : ('real' === $ancestorCase ? 'blog/index.html' : 'wordpress-site-plan/routes/blog.html');
    $expectedRoute = ('root' === $ancestorCase ? '' : '/blog') . '/diagram' . ('collision' === $ancestorCase ? '-2' : '');
    $paths = array_column(array_column($postParentPlan['pages'], 'route'), 'path');
    $assert('post' === $post['post_type'] && '/' . $prefix . 'launch-notes' === $post['route']['path'] && 'page' === $child['post_type'] && $expectedParent === $child['parent_source_path'] && $expectedRoute === $child['route']['path'] && basename($expectedRoute) === $child['slug'] && $child['slug'] === $child['route']['slug'] && count($paths) === count(array_unique($paths)), 'Post identity is retained and its child takes a unique route under a valid page or root (' . $ancestorCase . ').');
    $moves = array_values(array_filter($postParentPlan['diagnostics'], static fn(array $diagnostic): bool => 'wordpress_site_plan_page_hierarchy_flattened' === ($diagnostic['code'] ?? null)));
    $assert(1 === count($moves) && 'warning' === $moves[0]['severity'] && $child['source_path'] === $moves[0]['source_path'] && '/' . $prefix . 'launch-notes/diagram' === $moves[0]['route_path'] && $expectedRoute === $moves[0]['resolved_route_path'] && 'page_hierarchy_flattened' === $moves[0]['reason_code'] && 'site_plan_route' === $moves[0]['pattern_family'] && 'restore_canonical_route_identity' === $moves[0]['repair_bucket'], 'A warning records the original and repaired child route (' . $ancestorCase . ').');
}
$decisionArtifact = array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => '<main>Home</main>'),
    array('path' => 'notes/index.html', 'content' => '<main>Notes</main>'),
    array('path' => 'notes/essay.html', 'content' => '<main><article>Essay<time itemprop="datePublished" datetime="2024-03-02T10:30:00-05:00"></time></article></main><script src="assets/post.js"></script>'),
    array('path' => 'json.html', 'content' => '<script type="application/ld+json">{"@type":"BlogPosting","datePublished":"2024-03-03T08:00:00+01:00"}</script><main>JSON</main>'),
    array('path' => 'json-unquoted.html', 'content' => '<script type=application/ld+json>{"@type":"Article","datePublished":"2024-03-03T08:00:00+01:00"}</script><main>JSON</main>'),
    array('path' => 'microdata.html', 'content' => '<main><article itemtype="https://schema.org/Article">Microdata<time itemprop="datePublished" datetime="2024-03-04"></time></article></main>'),
    array('path' => 'time.html', 'content' => '<main>Time<time itemprop="datePublished" datetime="2024-03-05T00:00:00Z"></time></main>'),
    array('path' => 'bare-time.html', 'content' => '<main>Time<time datetime="2024-03-05T00:00:00Z"></time></main>'),
    array('path' => 'two-time-article.html', 'content' => '<main><article itemtype="https://schema.org/Article"><time itemprop="datePublished" datetime="2024-03-05"></time><time itemprop="dateModified" datetime="2024-03-08"></time>Article</article></main>'),
    array('path' => 'product-page/item.html', 'content' => '<main><article itemtype="https://schema.org/Product">Product detail</article></main>'),
    array('path' => 'events/event.html', 'content' => '<script type="application/ld+json">{"@type":"Event","startDate":"2026-11-05T19:00:00-0500","endDate":"2026-11-05T21:30:00-0500"}</script><main><time class="event-date" datetime="2026-11-05">November 5, 2026</time></main>'),
    array('path' => 'events/single-card.html', 'content' => '<main><article><a href="/events/show">Show</a><time datetime="2026-11-05">November 5, 2026</time></article></main>'),
    array('path' => 'events/explicit-publication.html', 'content' => '<meta property="article:published_time" content="2024-03-06T12:00:00Z"><script type="application/ld+json">{"@type":"Event","startDate":"2026-11-05"}</script><main><time datetime="2026-11-05">November 5, 2026</time></main>'),
    array('path' => 'events/index.html', 'content' => '<main><article><a href="/events/one">One</a><time datetime="2026-11-05">November 5</time></article><article><a href="/events/two">Two</a><time datetime="2026-11-06">November 6</time></article></main>'),
    array('path' => '2024/03/explicit-page.html', 'content' => '<main><article>Explicit page<time datetime="2024-03-01T12:00:00+02:00"></time></article></main>', 'metadata' => array('post_type' => 'page')),
    array('path' => 'post.html', 'content' => '<main>Explicit post</main>', 'metadata' => array('post_type' => 'post')),
    array('path' => 'relative.html', 'content' => '<meta property="article:published_time" content="yesterday"><main>Relative</main>'),
    array('path' => 'partial.html', 'content' => '<meta property="article:published_time" content="2024-03"><main>Partial</main>'),
    array('path' => 'invalid-date.html', 'content' => '<meta property="article:published_time" content="2023-02-29"><main>Invalid</main>'),
    array('path' => 'invalid-time.html', 'content' => '<meta property="article:published_time" content="2024-01-01T24:00:00Z"><main>Invalid</main>'),
    array('path' => 'inert.html', 'content' => '<!-- <article>comment</article> --><script>const markup = "<article>script</article>";</script><main>Inert</main>'),
    array('path' => 'assets/post.js', 'content' => 'window.postAsset=true;'),
    array('path' => 'one/essay.html', 'content' => '<main><article>One<time itemprop="datePublished" datetime="2024-03-07"></time></article></main><script src="assets/one.js"></script>'),
    array('path' => 'two/essay.html', 'content' => '<main><article>Two<time itemprop="datePublished" datetime="2024-03-08"></time></article></main><script src="assets/two.js"></script>'),
    array('path' => 'assets/one.js', 'content' => 'window.one=true;'), array('path' => 'assets/two.js', 'content' => 'window.two=true;'),
));
$decisionResult = (new ArtifactCompiler())->compile($decisionArtifact)->toArray(); $decisionFirst = $decisionResult['source_reports']['wordpress_site_plan']; $decisionSecond = (new ArtifactCompiler())->compile($decisionArtifact)->toArray()['source_reports']['wordpress_site_plan']; $decisionPages = array(); foreach ($decisionFirst['pages'] as $page) $decisionPages[$page['source_path']] = $page; $decisionBootstrap = $writeMap($decisionFirst['writes'])['functions.php']['payload']['data'] ?? '';
$decisionOperations = array_column($decisionFirst['operations'], null, 'source_path');
$assert($decisionFirst === $decisionSecond && 'page' === ($decisionPages['2024/03/explicit-page.html']['post_type'] ?? null) && 'declared' === ($decisionPages['2024/03/explicit-page.html']['content_decision']['state'] ?? null) && 'metadata:post_type' === ($decisionPages['2024/03/explicit-page.html']['content_decision']['provenance'] ?? null) && 'post' === ($decisionPages['post.html']['post_type'] ?? null) && 'declared' === ($decisionPages['post.html']['content_decision']['state'] ?? null) && 'post' === ($decisionPages['notes/essay.html']['post_type'] ?? null) && 'create_page' === ($decisionOperations['notes/essay.html']['kind'] ?? null) && 'post' === ($decisionOperations['notes/essay.html']['post_type'] ?? null) && '' === ($decisionPages['notes/essay.html']['parent_source_path'] ?? null) && !isset($decisionPages['wordpress-site-plan/routes/notes.html']) && '2024-03-02T15:30:00Z' === ($decisionPages['notes/essay.html']['publication_timestamp'] ?? null) && str_contains((string) $decisionBootstrap, "is_singular( 'post' ) && '" . $decisionPages['notes/essay.html']['reconciliation_identity'] . "' === get_post_meta( get_queried_object_id(), '_blocks_engine_reconciliation_identity', true )") && 'post' === ($decisionPages['json.html']['post_type'] ?? null) && 'post' === ($decisionPages['json-unquoted.html']['post_type'] ?? null) && '2024-03-03T07:00:00Z' === ($decisionPages['json.html']['publication_timestamp'] ?? null) && 'post' === ($decisionPages['microdata.html']['post_type'] ?? null) && '2024-03-04T00:00:00Z' === ($decisionPages['microdata.html']['publication_timestamp'] ?? null) && 'post' === ($decisionPages['time.html']['post_type'] ?? null) && 'page' === ($decisionPages['relative.html']['post_type'] ?? null) && 'page' === ($decisionPages['partial.html']['post_type'] ?? null) && 'page' === ($decisionPages['invalid-date.html']['post_type'] ?? null) && 'page' === ($decisionPages['invalid-time.html']['post_type'] ?? null) && 'page' === ($decisionPages['inert.html']['post_type'] ?? null) && $decisionPages['one/essay.html']['reconciliation_identity'] !== $decisionPages['two/essay.html']['reconciliation_identity'] && str_contains((string) $decisionBootstrap, $decisionPages['one/essay.html']['reconciliation_identity']) && str_contains((string) $decisionBootstrap, $decisionPages['two/essay.html']['reconciliation_identity']), 'Content decisions preserve explicit page and post intent, reject clock-dependent or invalid timestamps and inert markup, parse quoted and unquoted JSON-LD, export authoritative post operations, and scope duplicate post slugs by persisted reconciliation identity.');
$assert('page' === ($decisionPages['product-page/item.html']['post_type'] ?? null), 'A structural product article without publication evidence remains a route-preserving page.');
$assert('page' === ($decisionPages['bare-time.html']['post_type'] ?? null) && 'post' === ($decisionPages['two-time-article.html']['post_type'] ?? null) && '2024-03-05T00:00:00Z' === ($decisionPages['two-time-article.html']['publication_timestamp'] ?? null), 'A bare time is not publication evidence, while an Article with published and modified times uses only datePublished.');
$assert('page' === ($decisionPages['events/event.html']['post_type'] ?? null) && !isset($decisionPages['events/event.html']['publication_timestamp']) && 'page' === ($decisionPages['events/index.html']['post_type'] ?? null) && !isset($decisionPages['events/index.html']['publication_timestamp']) && 'page' === ($decisionPages['events/single-card.html']['post_type'] ?? null) && !isset($decisionPages['events/single-card.html']['publication_timestamp']) && 'post' === ($decisionPages['events/explicit-publication.html']['post_type'] ?? null) && '2024-03-06T12:00:00Z' === ($decisionPages['events/explicit-publication.html']['publication_timestamp'] ?? null), 'Event occurrence dates, including a one-card listing, are not publication evidence; explicit publication metadata remains authoritative.');
$undatedArticle = static fn(string $title): string => '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"' . $title . '"}</script><main><h1>' . $title . '</h1></main>';
$servicePlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<main>Home</main>',
    'services/index.html' => '<main>Services</main>',
    'services/alpha/index.html' => $undatedArticle('Alpha'),
    'services/beta/index.html' => $undatedArticle('Beta'),
)))->toArray()['source_reports']['wordpress_site_plan'];
$servicePages = array_column($servicePlan['pages'], null, 'source_path');
$assert('page' === ($servicePages['services/alpha/index.html']['post_type'] ?? null) && 'page' === ($servicePages['services/beta/index.html']['post_type'] ?? null) && 'services/index.html' === ($servicePages['services/alpha/index.html']['parent_source_path'] ?? null), 'Undated Article JSON-LD on sibling pages under a page parent stays child pages, not posts.');
$blogPostTypes = static function (array $files) use ($undatedArticle): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Home</main>') + $files))->toArray()['source_reports']['wordpress_site_plan'];
    return array_column($plan['pages'], 'post_type', 'source_path');
};
$cards = '<main><article><h2><a href="/stories-a/one/">One</a></h2><p>Excerpt one</p><a href="/stories-a/one/">Read more</a></article><article><h2><a href="/stories-a/two/">Two</a></h2><p>Excerpt two</p><a href="/stories-a/two/">Read more</a></article></main>';
$blogRoute = $blogPostTypes(array('blog/index.html' => '<main>Blog</main>', 'blog/one/index.html' => $undatedArticle('One'), 'blog/two/index.html' => $undatedArticle('Two')));
$assert('post' === ($blogRoute['blog/one/index.html'] ?? null) && 'post' === ($blogRoute['blog/two/index.html'] ?? null), 'Undated Article JSON-LD under a blog-like route segment stays posts.');
$blogCards = $blogPostTypes(array('stories-a/index.html' => $cards, 'stories-a/one/index.html' => $undatedArticle('One'), 'stories-a/two/index.html' => $undatedArticle('Two')));
$assert('post' === ($blogCards['stories-a/one/index.html'] ?? null) && 'post' === ($blogCards['stories-a/two/index.html'] ?? null), 'Undated Article JSON-LD under a parent listing of article cards with read-more links stays posts.');
$dateArchiveFiles = array(
    'index.html' => '<main><p><a href="/2023/04/02/index.html">April archive</a></p></main>',
    '2023/04/01/first/index.html' => '<meta property="article:published_time" content="2023-04-01T12:00:00Z"><main><article><h1>First</h1><p>First body.</p></article></main>',
    '2023/04/02/second/index.html' => '<meta property="article:published_time" content="2023-04-02T12:00:00Z"><main><article><h1>Second</h1><p>Second body.</p></article></main>',
    '2023/04/02/index.html' => '<html><head><title>April 2, 2023 – Site</title></head><body class="archive date"><main><h1>April 2, 2023</h1></main></body></html>',
);
$dateArchiveResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $dateArchiveFiles))->toArray();
$dateArchivePlan = $dateArchiveResult['source_reports']['wordpress_site_plan'];
$dateArchivePages = array_column($dateArchivePlan['pages'], null, 'source_path');
$assert(str_contains($dateArchivePages['index.html']['canonical_block_markup'], 'href="/2023/04/02/"'), 'Captured date archive index links resolve through the retained document-root route identity.');
$assert(2 === count(array_filter($dateArchivePages, static fn(array $page): bool => 'post' === $page['post_type'])) && !isset($dateArchivePages['2023/04/02/index.html']), 'A WordPress date archive is never materialized as a page or post beside its two dated posts.');
$assert(array() === $dateArchivePlan['taxonomy_entities'], 'Date route segments must not invent taxonomy terms.');
$assert(!in_array('2023/04/02/index.html', array_column($dateArchivePlan['routes'], 'source_path'), true), 'The native date archive route has no imported route override or redirect.');
$assert(str_contains(ThemeTemplates::rendered($dateArchivePlan)['date'], '"inherit":true'), 'Core date archives render the native query listing.');
$assert(in_array('2023/04/02/index.html', array_column($dateArchivePlan['source']['source_documents'], 'source_path'), true), 'The omitted date archive retains its captured source provenance.');
foreach ($dateArchiveResult['source_reports']['compiled_site']['pages'] as &$dateArchiveDocument) unset($dateArchiveDocument['html']);
unset($dateArchiveDocument);
$dateArchiveResult['source_reports']['conversion_report']['core_html_fallback_evidence'] = $dateArchiveResult['source_reports']['core_html_fallback_evidence'] ?? array();
$dateArchiveStagedPlan = (new WordPressSitePlan())->fromResult($dateArchiveResult);
$assert(!in_array('2023/04/02/index.html', array_column($dateArchiveStagedPlan['pages'], 'source_path'), true), 'Retained WordPress body metadata also excludes date archives when staged documents omit source HTML.');
$dateRootDocuments = $dateArchivePlan['theme']['document_roots'] ?? array();
$assert(in_array('2023/04/02', array_map(static fn(array $row): string => trim($row['route']['path'], '/'), $dateRootDocuments), true), 'Date captures keep root context independently of page projection.');
// Execute the emitted document resolver against canonical archive links, not request URLs.
function is_category(): bool { return 'category' === ($GLOBALS['rootArchiveKind'] ?? ''); }
function is_tag(): bool { return 'tag' === ($GLOBALS['rootArchiveKind'] ?? ''); }
function is_tax(): bool { return false; }
function is_author(): bool { return 'author' === ($GLOBALS['rootArchiveKind'] ?? ''); }
function is_date(): bool { return false; }
function get_queried_object(): object { return $GLOBALS['rootQueriedObject'] ?? (object) array('term_id' => 970); }
function get_term_link($term): string { return 'https://example.test/' . $GLOBALS['rootArchivePath'] . '/'; }
function get_author_posts_url($id): string { return 'https://example.test/author/zapier/'; }
function wp_make_link_relative(string $url): string { return (string) parse_url($url, PHP_URL_PATH); }
// WordPress term identity proves existence independently of reciprocal membership.
foreach (array(' – ', ' | ', ' - ') as $termTitleSeparator) {
    $termIdentityFiles = array(
        array('path' => 'assets/archive.css', 'content' => '.archive-logo { margin-bottom: 0; }'),
        array('path' => 'index.html', 'content' => '<title>Home' . $termTitleSeparator . 'Example Site</title><link rel="stylesheet" href="/assets/archive.css"><main>Home</main>'),
        array('path' => '2023/04/01/first/index.html', 'content' => '<title>First' . $termTitleSeparator . 'Example Site</title><meta property="article:published_time" content="2023-04-01T12:00:00Z"><main><article><h1>First</h1><p>No term links.</p></article></main>'),
        array('path' => '2023/04/02/second/index.html', 'content' => '<title>Second' . $termTitleSeparator . 'Example Site</title><meta property="article:published_time" content="2023-04-02T12:00:00Z"><main><article><h1>Second</h1><p>No term links.</p></article></main>'),
        array('path' => 'topics/x/index.html', 'content' => '<main><h1>X</h1></main>', 'metadata' => array('route_path' => '/tag/x')),
        array('path' => 'tag/wrong/index.html', 'content' => '<title>Wrong</title><body class="archive tag tag-other"><main>Wrong archive</main></body>'),
    );
    foreach (array('tag/ai' => array('archive tag tag-ai tag-970', 'AI'), 'category/blog' => array('archive category category-blog', 'Blog')) as $termIdentityRoute => $termIdentity) {
        $termIdentityFiles[] = array('path' => $termIdentityRoute . '/index.html', 'content' => '<html><head><title>' . $termIdentity[1] . $termTitleSeparator . 'Example Site</title><link rel="stylesheet" href="/assets/archive.css"></head><body class="' . $termIdentity[0] . '">' . ('tag/ai' === $termIdentityRoute ? '<img src="/assets/logo.png" alt="Logo">' : '') . '</body></html>');
        $termIdentityFiles[] = array('path' => $termIdentityRoute . '/page/2/index.html', 'content' => '<body class="' . $termIdentity[0] . ' paged"></body>');
    }
    foreach ($termIdentityFiles as &$termIdentityFile) if (str_ends_with($termIdentityFile['path'], '.html') && !str_contains($termIdentityFile['content'], '/assets/archive.css')) $termIdentityFile['content'] = '<link rel="stylesheet" href="/assets/archive.css">' . $termIdentityFile['content'];
    unset($termIdentityFile);
    $termIdentityResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $termIdentityFiles))->toArray();
    $termIdentityPlan = $termIdentityResult['source_reports']['wordpress_site_plan'];
    $termIdentityBootstrap = (string) ($writeMap($termIdentityPlan['writes'])['functions.php']['payload']['data'] ?? '');
    $archiveSupport = array_values(array_filter($termIdentityPlan['assets'], static fn(array $asset): bool => 'engine-support' === ($asset['source'] ?? '') && 1 === preg_match('/\.blocks-engine-synthetic-image-figure(?::where\(:root:is\([^)]*\)\))?\{margin:0\}/', $asset['content'] ?? '') && str_contains((string) json_encode($asset['scopes'] ?? array()), 'tag\\/ai')));
    $assert(array() !== $archiveSupport, 'Captured tag documents own generated synthetic-image support CSS.');
    foreach ($archiveSupport as $support) {
        $supportHandle = 'blocks-engine-' . substr(hash('sha256', $support['target_path']), 0, 12);
        // Folded support may load on more routes, where it matches nothing,
        // but always under the canonical archive condition or unconditionally.
        $assert(1 === preg_match("/if \\( (true|[^\\n]*'tag\\/ai' === blocks_engine_archive_path\\(\\)[^\\n]*) \\) wp_enqueue_style\\( '" . preg_quote($supportHandle, '/') . "'/", $termIdentityBootstrap), 'Generated archive support CSS enqueues under the canonical archive condition.');
    }
    $rootStart = strpos($termIdentityBootstrap, 'global $blocks_engine_document_roots');
    $rootEnd = strpos($termIdentityBootstrap, "add_filter( 'language_attributes'", $rootStart);
    unset($blocks_engine_document_roots, $blocks_engine_document_attributes, $blocks_engine_document_fallback);
    eval(substr($termIdentityBootstrap, $rootStart, $rootEnd - $rootStart) . "\n}");
    $termRootRows = array_column($blocks_engine_document_roots, null, 'path');
    $tagRoot = $termRootRows['tag/ai'] ?? array();
    $expectedTagBody = \Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity::projectRoot(array('class' => 'archive tag tag-ai tag-970'));
    $assert($expectedTagBody === ($tagRoot['body_attributes'] ?? null) && !empty($tagRoot['identity']) && in_array('be-r', explode(' ', $tagRoot['attributes']['class'] ?? ''), true), 'Projected tag archives retain their canonical path, root attributes, body source classes and identity in the emitted registry.');
    // Select the tag block explicitly; other captured documents may precede it.
    preg_match("/if \\( ('tag\\/ai' === blocks_engine_archive_path\\(\\)) \\) /", $termIdentityBootstrap, $archiveStyleMatch);
    $assert(isset($archiveStyleMatch[1]), 'A captured tag archive emits an ordered instance stylesheet route block.');
    $archiveStyleCondition = $archiveStyleMatch[1] ?? 'false';
    $assert(1 === substr_count($termIdentityBootstrap, 'function blocks_engine_archive_path()'), 'The root resolver and stylesheet scopes share one generated canonical archive helper.');
    $savedNavQuery = $blocksEngineNavQueryState;
    $blocksEngineNavQueryState = array('page' => false, 'front_page' => false, 'queried_id' => 970);
    $GLOBALS['rootArchiveKind'] = 'tag';
    $GLOBALS['rootArchivePath'] = 'tag/ai';
    foreach (array('/tag/ai/', '/tag/ai/page/2/?ignored=1') as $archiveRequest) {
        $_SERVER['REQUEST_URI'] = $archiveRequest;
        $blocks_engine_route_styles = eval('return ' . $archiveStyleCondition . ';');
        $assert($blocks_engine_route_styles, 'Tag and pagination queries select the captured archive stylesheet block.');
        $assert(($tagRoot['body_attributes'] ?? null) === $blocks_engine_document_attributes('body') && ($tagRoot['attributes'] ?? null) === $blocks_engine_document_attributes('html'), 'Tag archive queries and pagination resolve the captured document via the canonical queried term link.');
    }
    $GLOBALS['rootArchivePath'] = 'category/blog';
    $GLOBALS['rootArchiveKind'] = 'category';
    $assert($termRootRows['category/blog']['body_attributes'] === $blocks_engine_document_attributes('body'), 'Category archives resolve their captured document root.');
    $GLOBALS['rootArchiveKind'] = 'author';
    $blocks_engine_document_roots['author-test'] = array('identity' => 'author-test', 'path' => 'author/zapier', 'front_page' => false, 'attributes' => array('class' => 'author-root'), 'body_attributes' => array('class' => 'author-body'));
    $assert(array('class' => 'author-body') === $blocks_engine_document_attributes('body'), 'Author archive queries resolve the canonical author link.');
    $GLOBALS['rootArchiveKind'] = 'tag';
    $GLOBALS['rootArchivePath'] = 'tag/uncaptured';
    $_SERVER['REQUEST_URI'] = '/tag/ai/';
    $blocks_engine_route_styles = eval('return ' . $archiveStyleCondition . ';');
    $assert(!$blocks_engine_route_styles && str_contains($termIdentityBootstrap, 'if ( ! $blocks_engine_route_styles ) wp_enqueue_style('), 'An uncaptured archive selects the global stylesheet fallback, independently of REQUEST_URI.');
    $assert($blocks_engine_document_fallback['body_attributes'] === $blocks_engine_document_attributes('body'), 'An uncaptured archive keeps shared fallback even when the raw request URL names a captured archive.');
    $GLOBALS['rootArchiveKind'] = '';
    $blocksEngineNavQueryState = $savedNavQuery;
    $termIdentityEntities = array_column($termIdentityPlan['taxonomy_entities'], null, 'slug');
    $assert(2 === count($termIdentityEntities) && 'post_tag' === ($termIdentityEntities['ai']['taxonomy'] ?? null) && 'AI' === ($termIdentityEntities['ai']['name'] ?? null) && 'category' === ($termIdentityEntities['blog']['taxonomy'] ?? null) && 'Blog' === ($termIdentityEntities['blog']['name'] ?? null) && array() === $termIdentityEntities['ai']['membership_source_paths'] && array() === $termIdentityEntities['blog']['membership_source_paths'], 'WordPress body identity proves empty tag/category terms and names them from titles with the shared site suffix removed.');
    foreach (array('tag/ai', 'category/blog') as $termIdentityRoute) foreach (array('/index.html', '/page/2/index.html') as $termIdentitySuffix) {
        $termIdentitySource = $termIdentityRoute . $termIdentitySuffix;
        $assert(!in_array($termIdentitySource, array_column($termIdentityPlan['pages'], 'source_path'), true) && !in_array($termIdentitySource, array_column($termIdentityPlan['routes'], 'source_path'), true) && in_array($termIdentitySource, array_column($termIdentityPlan['source']['source_documents'], 'source_path'), true), 'Native term archives and pagination have no imported page or route and retain source provenance.');
    }
    $termIdentityUnproven = array_column(array_filter($termIdentityPlan['diagnostics'], static fn(array $row): bool => 'wordpress_site_plan_taxonomy_archive_unproven' === $row['code']), 'source_path');
    $assert(in_array('topics/x/index.html', $termIdentityUnproven, true) && in_array('tag/wrong/index.html', $termIdentityUnproven, true), 'Missing body identity and a mismatched body slug keep the existing unproven diagnostic.');
    $assert(2 === count(array_filter($termIdentityPlan['pages'], static fn(array $page): bool => 'post' === $page['post_type'])), 'Empty term archives do not change the two dated posts.');
    foreach ($termIdentityResult['source_reports']['compiled_site']['pages'] as &$termIdentityDocument) unset($termIdentityDocument['html']);
    unset($termIdentityDocument);
    $termIdentityResult['source_reports']['conversion_report']['core_html_fallback_evidence'] = $termIdentityResult['source_reports']['core_html_fallback_evidence'] ?? array();
    $termIdentityStagedPlan = (new WordPressSitePlan())->fromResult($termIdentityResult);
    $assert($termIdentityBootstrap === ($writeMap($termIdentityStagedPlan['writes'])['functions.php']['payload']['data'] ?? ''), 'Archive stylesheet route blocks round-trip through staged bootstrap validation.');
    $assert($termIdentityPlan['taxonomy_entities'] === $termIdentityStagedPlan['taxonomy_entities'], 'Retained body classes and head titles also prove empty terms when staged documents omit HTML.');
}
// A captured archive under a source prefix (`blog/tag/sample`) is served by
// WordPress at its own term link (`tag/sample`). Its route-owned styles, such
// as inline card positions, and its root context still follow the queried term.
$prefixedArchiveResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => '<title>Home – Example Site</title><main><h1>Home</h1><a href="/blog/tag/sample/">Sample</a></main>'),
    array('path' => 'blog/first/index.html', 'content' => '<title>First – Example Site</title><meta property="article:published_time" content="2024-01-01T12:00:00Z"><main><article><h1>First</h1><p>Tagged <a href="/blog/tag/sample/">Sample</a></p></article></main>'),
    array('path' => 'blog/second/index.html', 'content' => '<title>Second – Example Site</title><meta property="article:published_time" content="2024-02-01T12:00:00Z"><main><article><h1>Second</h1><p>Tagged <a href="/blog/tag/sample/">Sample</a></p></article></main>'),
    array('path' => 'blog/tag/sample/index.html', 'content' => '<html><head><title>Sample – Example Site</title></head><body class="archive tag tag-sample"><main><h1>Sample</h1><div class="cards" style="position:relative;height:640px"><article class="card" style="position:absolute;top:0;left:0;width:30%"><h2><a href="/blog/first/">First</a></h2></article><article class="card" style="position:absolute;top:0;left:35%;width:30%"><h2><a href="/blog/second/">Second</a></h2></article></div></main></body></html>'),
)))->toArray();
$prefixedArchivePlan = $prefixedArchiveResult['source_reports']['wordpress_site_plan'];
$prefixedArchiveBootstrap = (string) ($writeMap($prefixedArchivePlan['writes'])['functions.php']['payload']['data'] ?? '');
$prefixedEntity = array_column($prefixedArchivePlan['taxonomy_entities'], null, 'slug')['sample'] ?? array();
$assert('post_tag' === ($prefixedEntity['taxonomy'] ?? null) && 'blog/tag/sample/index.html' === ($prefixedEntity['archive']['source_path'] ?? null), 'A prefixed tag capture projects a native tag archive.');
preg_match("/if \\( ('blog\\/tag\\/sample' === blocks_engine_archive_path\\(\\)) \\) /", $prefixedArchiveBootstrap, $prefixedStyleMatch);
$assert(isset($prefixedStyleMatch[1]), 'A prefixed tag archive emits a route stylesheet block for its captured route.');
$rootStart = strpos($prefixedArchiveBootstrap, 'global $blocks_engine_document_roots');
$rootEnd = strpos($prefixedArchiveBootstrap, "add_filter( 'language_attributes'", $rootStart);
unset($blocks_engine_document_roots, $blocks_engine_document_attributes, $blocks_engine_document_fallback, $blocks_engine_archive_routes);
eval(substr($prefixedArchiveBootstrap, $rootStart, $rootEnd - $rootStart) . "\n}");
$prefixedRoot = array_column($blocks_engine_document_roots, null, 'path')['blog/tag/sample'] ?? array();
$savedNavQuery = $blocksEngineNavQueryState;
$blocksEngineNavQueryState = array('page' => false, 'front_page' => false, 'queried_id' => 971);
$GLOBALS['rootArchiveKind'] = 'tag';
$GLOBALS['rootArchivePath'] = 'tag/sample';
$GLOBALS['rootQueriedObject'] = (object) array('term_id' => 971, 'taxonomy' => 'post_tag', 'slug' => 'sample');
$assert('blog/tag/sample' === blocks_engine_archive_path(), 'A tag archive served at the WordPress term link resolves to its captured route.');
$assert(true === eval('return ' . ($prefixedStyleMatch[1] ?? 'false') . ';'), 'The captured archive stylesheet block loads at the WordPress term link.');
$assert(array() !== $prefixedRoot && $prefixedRoot['body_attributes'] === $blocks_engine_document_attributes('body'), 'The captured archive root context resolves at the WordPress term link.');
$GLOBALS['rootQueriedObject'] = (object) array('term_id' => 972, 'taxonomy' => 'post_tag', 'slug' => 'other');
$GLOBALS['rootArchivePath'] = 'tag/other';
$assert('tag/other' === blocks_engine_archive_path() && false === eval('return ' . ($prefixedStyleMatch[1] ?? 'false') . ';'), 'An uncaptured term keeps its WordPress link path and does not load another archive\'s styles.');
unset($GLOBALS['rootQueriedObject']);
$GLOBALS['rootArchiveKind'] = '';
$blocksEngineNavQueryState = $savedNavQuery;
// A tag archive whose cards a runtime layout placed (absolute top/left per
// card) becomes a Query Loop. The post template repeats one card for every
// post, so a per-card placement must not travel with it.
$placedCardsPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => '<title>Home – Example Site</title><main><h1>Home</h1><a href="/blog/tag/sample/">Sample</a></main>'),
    array('path' => 'blog/first/index.html', 'content' => '<title>First – Example Site</title><meta property="article:published_time" content="2024-01-01T12:00:00Z"><main><article><h1>First</h1><p>Tagged <a href="/blog/tag/sample/">Sample</a></p></article></main>'),
    array('path' => 'blog/second/index.html', 'content' => '<title>Second – Example Site</title><meta property="article:published_time" content="2024-02-01T12:00:00Z"><main><article><h1>Second</h1><p>Tagged <a href="/blog/tag/sample/">Sample</a></p></article></main>'),
    array('path' => 'blog/tag/sample/index.html', 'content' => '<html><head><title>Sample – Example Site</title></head><body class="archive tag tag-sample"><main><h1>Sample</h1><div class="cards" style="position:relative;height:640px"><article class="card" style="position:absolute;top:0;left:0;width:30%"><h2><a href="/blog/first/">First</a></h2></article><article class="card" style="position:absolute;top:0;left:35%;width:30%"><h2><a href="/blog/second/">Second</a></h2></article></div></main></body></html>'),
)))->toArray()['source_reports']['wordpress_site_plan'];
$placedCardsTemplate = (string) (array_column($placedCardsPlan['templates'], 'canonical_block_markup', 'slug')['tag-sample'] ?? '');
preg_match('~<!-- wp:post-template -->(.*?)<!-- /wp:post-template -->~s', $placedCardsTemplate, $placedCardsLoop);
$assert(isset($placedCardsLoop[1]) && str_contains($placedCardsLoop[1], '"className":"card"') && !str_contains($placedCardsLoop[1], 'be-inline-geometry-'), 'A post template drops the per-card placement of absolutely positioned cards, so every post flows instead of stacking at the first card\'s position.');
$feedHead = '<link rel="alternate" type="application/rss+xml" href="/feed.xml">';
$blogFeed = $blogPostTypes(array('hub/index.html' => '<main>Hub</main>', 'hub/one/index.html' => $feedHead . $undatedArticle('One'), 'hub/two/index.html' => $feedHead . $undatedArticle('Two')));
$assert('post' === ($blogFeed['hub/one/index.html'] ?? null) && 'post' === ($blogFeed['hub/two/index.html'] ?? null), 'Undated Article JSON-LD on pages that advertise a feed stays posts.');
$blogOgType = $blogPostTypes(array('hub2/index.html' => '<main>Hub</main>', 'hub2/one/index.html' => '<meta property="og:type" content="article">' . $undatedArticle('One'), 'hub2/two/index.html' => '<meta property="og:type" content="article">' . $undatedArticle('Two')));
$assert('post' === ($blogOgType['hub2/one/index.html'] ?? null) && 'post' === ($blogOgType['hub2/two/index.html'] ?? null), 'Undated Article JSON-LD with og:type article stays posts.');
$listedJournal = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<main>Home</main>',
    'journal/index.html' => '<main><img src="assets/card.png" alt="Card"><article><div class="blog-header"><h2><a href="/journal/missing/index.html">It has been a while...</a></h2><p class="blog-date"><span class="date-text">4/8/2019</span></p></div><p>Orphan card body.</p></article><article><div class="blog-header"><h2><a href="/journal/first/index.html">First</a></h2><p class="blog-date"><span class="date-text">5/20/2018</span></p><p class="blog-comments"><a href="/journal/first/index.html#comments">0 Comments</a></p></div><p>First body with the full card.</p></article><article><div class="blog-header"><h2><a href="/journal/second/index.html">Second</a></h2><p class="blog-date"><span class="date-text">3/12/2018</span></p><p class="blog-comments"><a href="/journal/second/index.html#comments">0 Comments</a></p></div><p>Second body.</p></article><h2>Archives</h2><p class="blog-archive-list"><a href="/journal/archives/05-2018">May 2018</a><br><a href="/journal/archives/03-2018">March 2018</a></p><h2>Categories</h2><p class="blog-category-list"><a href="/journal/category/all">All</a></p><p class="blog-feed-link"><a href="/journal/rss.xml">RSS Feed</a></p></main><link rel="alternate" type="application/rss+xml" title="Feed" href="/journal/rss.xml">',
    'journal/first/index.html' => '<!doctype html><html><head><meta property="og:url" content="https://example.test/1/post/2018/05/first.html"></head><body><main><article><h1>First</h1><p class="blog-date"><span class="date-text">5/20/2018</span></p><p>First body.</p><div class="blog-social"><a href="https://example.test/share/first">Share</a></div><div class="blog-comment-area"><h2>Leave a Reply.</h2></div></article><aside class="blog-sidebar"><h2>Author</h2><p>A traveller from Hong Kong exploring Ankara</p><h2>Archives</h2><p class="blog-archive-list"><a href="/journal/archives/05-2018">May 2018</a><br><a href="/journal/archives/03-2018">March 2018</a></p></aside></main></body></html>',
    'journal/second/index.html' => '<!doctype html><html><head><meta property="og:url" content="https://example.test/1/post/2018/03/second.html"></head><body><main><article><h1>Second</h1><p class="blog-date"><span class="date-text">3/12/2018</span></p><p>Second body.</p><div class="blog-social"><a href="https://example.test/share/second">Share</a></div><div class="blog-comment-area"><h2>Leave a Reply.</h2></div></article><aside class="blog-sidebar"><h2>Author</h2><p>A traveller from Hong Kong exploring Ankara</p><h2>Archives</h2><p class="blog-archive-list"><a href="/journal/archives/05-2018">May 2018</a><br><a href="/journal/archives/03-2018">March 2018</a></p></aside></main></body></html>',
    'lone-date.html' => '<main><h1>About</h1><p class="date">3/12/2018</p><p>A dated page that is not part of a listing.</p></main>',
    'archive.html' => '<main><article><h2>One</h2></article><article><h2>Two</h2></article></main>',
    'assets/card.png' => array('content_base64' => base64_encode('image'), 'mime_type' => 'image/png'),
)))->toArray();
$listedPages = array(); foreach ($listedJournal['source_reports']['wordpress_site_plan']['pages'] ?? array() as $page) $listedPages[$page['source_path']] = $page;
$listedWrites = $writeMap($listedJournal['source_reports']['wordpress_site_plan']['writes'] ?? array());
$listedMarkup = (string) ($listedPages['journal/index.html']['canonical_block_markup'] ?? '');
$assert('post' === ($listedPages['journal/first/index.html']['post_type'] ?? null) && '2018-05-20T00:00:00Z' === ($listedPages['journal/first/index.html']['publication_timestamp'] ?? null) && '' === ($listedPages['journal/first/index.html']['parent_source_path'] ?? 'missing') && 'inferred' === ($listedPages['journal/first/index.html']['content_decision']['state'] ?? null), 'A dated article under a listing materializes as a parentless post with its visible day, not the og:url month.');
$assert('post' === ($listedPages['journal/second/index.html']['post_type'] ?? null) && '2018-03-12T00:00:00Z' === ($listedPages['journal/second/index.html']['publication_timestamp'] ?? null) && '' === ($listedPages['journal/second/index.html']['parent_source_path'] ?? 'missing'), 'A second dated listing child is also a parentless post.');
$assert('page' === ($listedPages['journal/index.html']['post_type'] ?? null) && 'defaulted' === ($listedPages['journal/index.html']['content_decision']['state'] ?? null) && str_contains($listedMarkup, WordPressSitePlan::TOKEN_PREFIX) && str_contains($listedMarkup, '<!-- wp:query') && str_contains($listedMarkup, '"postType":"post"') && str_contains($listedMarkup, '"inherit":false') && str_contains($listedMarkup, '"perPage":2') && str_contains($listedMarkup, '<!-- wp:post-template') && str_contains($listedMarkup, '<!-- wp:post-title') && str_contains($listedMarkup, '<!-- wp:post-date') && str_contains($listedMarkup, '"format":"n/j/Y"') && str_contains($listedMarkup, '<!-- wp:post-content') && 1 === substr_count($listedMarkup, '<!-- wp:post-template') && !str_contains($listedMarkup, 'First body with the full card') && str_contains($listedMarkup, '0 Comments') && str_contains($listedMarkup, '<!-- wp:archives') && str_contains($listedMarkup, 'All') && str_contains($listedMarkup, 'RSS Feed') && !str_contains($listedMarkup, '<!-- wp:categories') && !str_contains($listedMarkup, '<!-- wp:rss') && str_contains((string) ($listedWrites['functions.php']['payload']['data'] ?? ''), ThemeBootstrap::LISTING_QUERY_CSS), 'A listing of dated articles stays a page whose repeated cards become a native Query Loop that reuses one card template, keeps non-card chrome, and converts a matching month list to archives.');
$assert('/journal/first' === ($listedPages['journal/first/index.html']['route']['path'] ?? null) && '/journal/second' === ($listedPages['journal/second/index.html']['route']['path'] ?? null), 'Listed posts keep source route paths for the importer’s redirect materializer.');
$assert('page' === ($listedPages['lone-date.html']['post_type'] ?? null) && 'page' === ($listedPages['archive.html']['post_type'] ?? null) && 'page' === ($listedPages['index.html']['post_type'] ?? null), 'Visible dates without a listing, and listing landmarks without dates, remain pages.');
$assert(isset($listedWrites['templates/single.html']), 'Posts from a listing cause the generic single template to be generated.');
$firstPostMarkup = (string) ($listedPages['journal/first/index.html']['canonical_block_markup'] ?? '');
$secondPostMarkup = (string) ($listedPages['journal/second/index.html']['canonical_block_markup'] ?? '');
$singleMarkup = (string) ($listedWrites['templates/single.html']['payload']['data'] ?? '');
$assert(str_contains($firstPostMarkup, 'First body') && !str_contains($firstPostMarkup, 'blog-date') && !str_contains($firstPostMarkup, 'Author') && !str_contains($firstPostMarkup, '<!-- wp:heading') && !str_contains($firstPostMarkup, 'Leave a Reply') && str_contains($secondPostMarkup, 'Second body') && !str_contains($secondPostMarkup, 'Author'), 'Post content is the article body only: shared title, date, and sidebar chrome leave the post.');
$assert(str_contains($singleMarkup, '<!-- wp:post-title') && str_contains($singleMarkup, '<!-- wp:post-date') && str_contains($singleMarkup, '<!-- wp:post-content') && str_contains($singleMarkup, 'Author') && str_contains($singleMarkup, '<!-- wp:archives') && str_contains($singleMarkup, 'Leave a Reply') && str_contains($listedMarkup, 'It has been a while') && is_int(strpos($listedMarkup, 'It has been a while')) && is_int(strpos($listedMarkup, '<!-- wp:query')) && strpos($listedMarkup, 'It has been a while') < strpos($listedMarkup, '<!-- wp:query'), 'The single template owns post title, date, and shared sidebar chrome; an unmatched listing card stays static before the Query Loop.');
$strippedListed = $listedJournal; foreach ($strippedListed['source_reports']['compiled_site']['pages'] as &$page) unset($page['html']); unset($page);
$strippedListed['source_reports']['conversion_report']['core_html_fallback_evidence'] = $strippedListed['source_reports']['core_html_fallback_evidence'] ?? array();
$strippedPlan = (new WordPressSitePlan())->fromResult($strippedListed); $strippedPages = array(); foreach ($strippedPlan['pages'] as $page) $strippedPages[$page['source_path']] = $page;
$assert('post' === ($strippedPages['journal/first/index.html']['post_type'] ?? null) && '2018-05-20T00:00:00Z' === ($strippedPages['journal/first/index.html']['publication_timestamp'] ?? null) && 'page' === ($strippedPages['journal/index.html']['post_type'] ?? null) && str_contains((string) ($strippedPages['journal/index.html']['canonical_block_markup'] ?? ''), '<!-- wp:query') && str_contains((string) ($strippedPages['journal/index.html']['canonical_block_markup'] ?? ''), '<!-- wp:post-content'), 'Staged compiled pages without retained source HTML still classify listing children from block markup and replace listing cards with a Query Loop.');
$boundListing = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<main>Home</main>',
    'journal/index.html' => '<main><article><h2><a href="/journal/first/index.html">First</a></h2><p>First summary</p></article><article><h2><a href="/journal/second/index.html">Second</a></h2><p>Second summary</p></article><form method="post" action="/subscribe"><label>Email <input type="email" name="email"></label><button type="submit">Subscribe</button></form></main>',
    'journal/first/index.html' => '<meta property="article:published_time" content="2024-03-07T12:00:00Z"><main><article><h1>First</h1><p>First body</p></article></main>',
    'journal/second/index.html' => '<meta property="article:published_time" content="2024-03-08T12:00:00Z"><main><article><h1>Second</h1><p>Second body</p></article></main>',
)))->toArray();
$boundListingPlan = $boundListing['source_reports']['wordpress_site_plan'] ?? array();
$boundListingPages = array_column($boundListingPlan['pages'] ?? array(), null, 'source_path');
$boundListingMarkup = $boundListingPages['journal/index.html']['canonical_block_markup'] ?? '';
$boundListingBindings = array();
foreach ($boundListingPlan['runtime_declarations'] ?? array() as $declaration) foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) if ('journal/index.html' === ($binding['source_path'] ?? null)) $boundListingBindings[] = $binding;
$assert('failed' !== ($boundListing['status'] ?? null) && str_contains($boundListingMarkup, '<!-- wp:query') && 1 === count($boundListingBindings) && BindingAnchors::positionMatches($boundListingBindings[0]['position'] ?? null, new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($boundListingMarkup), $boundListingBindings[0]['search_block_markup'] ?? ''), 'A page-owned form after converted listing cards keeps its exact block position after Query Loop replacement: ' . json_encode(array('status' => $boundListing['status'], 'query' => str_contains($boundListingMarkup, '<!-- wp:query'), 'bindings' => count($boundListingBindings), 'diagnostics' => $boundListing['source_reports']['wordpress_site_plan_diagnostics'] ?? array())));
$escapedVisibleDate = $listedJournal;
foreach ($escapedVisibleDate['source_reports']['compiled_site']['pages'] as &$page) {
    if ('journal/first/index.html' !== ($page['source_path'] ?? null)) {
        continue;
    }
    unset($page['html']);
    $page['block_markup'] = '<!-- wp:group {"content":"<p class=\\"blog-date\\"><span class=\\"date-text\\">5/20/2018</span></p><p>Escaped body.</p>"} /-->';
}
unset($page);
$escapedVisibleDate['source_reports']['conversion_report']['core_html_fallback_evidence'] = $escapedVisibleDate['source_reports']['core_html_fallback_evidence'] ?? array();
$escapedVisiblePlan = (new WordPressSitePlan())->fromResult($escapedVisibleDate);
$escapedVisiblePage = current(array_filter($escapedVisiblePlan['pages'], static fn(array $page): bool => 'journal/first/index.html' === ($page['source_path'] ?? null)));
$assert('post' === ($escapedVisiblePage['post_type'] ?? null) && '2018-05-20T00:00:00Z' === ($escapedVisiblePage['publication_timestamp'] ?? null), 'A M/D/YYYY visible date in escaped companion markup wins over a month-granularity og:url.');
$frontmatterInput = $decisionResult; foreach ($frontmatterInput['source_reports']['compiled_site']['pages'] as &$page) if ('post.html' === ($page['source_path'] ?? null)) $page['metadata']['frontmatter'] = array('type' => 'page'); unset($page); $frontmatterPlan = (new WordPressSitePlan())->fromResult($frontmatterInput); $frontmatterPage = current(array_filter($frontmatterPlan['pages'], static fn(array $page): bool => 'post.html' === ($page['source_path'] ?? null)));
$assert('page' === ($frontmatterPage['post_type'] ?? null) && 'declared' === ($frontmatterPage['content_decision']['state'] ?? null) && 'frontmatter:type' === ($frontmatterPage['content_decision']['provenance'] ?? null), 'Explicit frontmatter page intent overrides producer defaults and publication-like source routes.');
$legacyCompatiblePlan = $decisionFirst; foreach ($legacyCompatiblePlan['pages'] as &$page) { unset($page['content_decision'], $page['publication_timestamp']); } unset($page); $legacyCompatiblePlan['plan_identity'] = WordPressSitePlan::planIdentity($legacyCompatiblePlan); WordPressSitePlan::assertValid($legacyCompatiblePlan);
$assert(true, 'The additive decision fields may be ignored by v2 consumers without invalidating the existing plan contract.');
$malformedDecision = $decisionFirst; foreach ($malformedDecision['pages'] as &$page) if ('notes/essay.html' === ($page['source_path'] ?? null)) { $page['content_decision']['post_type'] = 'page'; break; } unset($page); $throws(static fn() => WordPressSitePlan::assertValid($malformedDecision), 'Validation rejects content decisions that contradict the materialization post type.');
$malformedEvidence = $decisionFirst; foreach ($malformedEvidence['pages'] as &$page) if ('notes/essay.html' === ($page['source_path'] ?? null)) { $page['publication_timestamp'] = 'yesterday'; break; } unset($page); $throws(static fn() => WordPressSitePlan::assertValid($malformedEvidence), 'Validation rejects non-UTC or relative publication timestamps.');
$postParentArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Home</main>', '2024/03.html' => '<main>Post route</main>', array('path' => '2024/03/page.html', 'content' => '<main>Page route</main>', 'metadata' => array('post_type' => 'page')))))->toArray();
$assert(isset($postParentArtifact['source_reports']['wordpress_site_plan']) && !isset($postParentArtifact['source_reports']['wordpress_site_plan_diagnostics']), 'A page below a decided post route imports without inheriting a post ancestor.');
$wrappedRoot = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'entry_path' => 'website/index.html', 'files' => array('website/index.html' => '<main>Home</main>', 'website/contact.html' => '<main>Contact</main>', 'website/merch.html' => '<main>Merch</main>', 'website/about/index.html' => '<main>About</main>', 'website/about/team/index.html' => '<main>Team</main>')))->toArray(); $wrappedPages = array(); foreach ($wrappedRoot['source_reports']['wordpress_site_plan']['pages'] as $page) $wrappedPages[$page['source_path']] = $page;
$assert('/' === ($wrappedPages['website/index.html']['route']['path'] ?? null) && 'home' === ($wrappedPages['website/index.html']['slug'] ?? null) && '' === ($wrappedPages['website/index.html']['parent_source_path'] ?? null) && '/contact' === ($wrappedPages['website/contact.html']['route']['path'] ?? null) && '' === ($wrappedPages['website/contact.html']['parent_source_path'] ?? null) && '/merch' === ($wrappedPages['website/merch.html']['route']['path'] ?? null) && '' === ($wrappedPages['website/merch.html']['parent_source_path'] ?? null), 'The entrypoint wrapper directory is the web root: sibling pages are top-level routes, not nested under the front page, and the front page slug is home.');
$assert('/about' === ($wrappedPages['website/about/index.html']['route']['path'] ?? null) && 'about' === ($wrappedPages['website/about/index.html']['slug'] ?? null) && '' === ($wrappedPages['website/about/index.html']['parent_source_path'] ?? null) && '/about/team' === ($wrappedPages['website/about/team/index.html']['route']['path'] ?? null) && 'team' === ($wrappedPages['website/about/team/index.html']['slug'] ?? null) && 'website/about/index.html' === ($wrappedPages['website/about/team/index.html']['parent_source_path'] ?? null), 'Nested index pages align materialized slugs and parent identity with their canonical routes.');
$capitalizedRoutes = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'entry_path' => 'website/index.html', 'files' => array('website/index.html' => '<main>Home</main>', 'website/About/index.html' => '<main>About</main>', 'website/Services/index.html' => '<main>Services</main>', 'website/FAQ/index.html' => '<main>FAQ</main>', 'website/About/Our_Team/index.html' => '<main>Team</main>')))->toArray(); $capitalizedPages = array(); foreach ($capitalizedRoutes['source_reports']['wordpress_site_plan']['pages'] ?? array() as $page) $capitalizedPages[$page['source_path']] = $page;
$assert('success' === ($capitalizedRoutes['status'] ?? null) && '/about' === ($capitalizedPages['website/About/index.html']['route']['path'] ?? null) && 'about' === ($capitalizedPages['website/About/index.html']['slug'] ?? null) && '/services' === ($capitalizedPages['website/Services/index.html']['route']['path'] ?? null) && 'services' === ($capitalizedPages['website/Services/index.html']['slug'] ?? null) && '/faq' === ($capitalizedPages['website/FAQ/index.html']['route']['path'] ?? null) && 'faq' === ($capitalizedPages['website/FAQ/index.html']['slug'] ?? null) && '/about/our_team' === ($capitalizedPages['website/About/Our_Team/index.html']['route']['path'] ?? null) && 'our_team' === ($capitalizedPages['website/About/Our_Team/index.html']['slug'] ?? null), 'Capitalized source path segments lowercase into canonical routes instead of losing their uppercase characters, and the underscores WordPress keeps in a post slug stay.');
// A route collision is information about two pages, not about the plan.
// blocks-engine#2066: one Duda "duplicate page" whose copy kept a trailing `_`
// aborted a 136-page import and materialized nothing. So the first route in
// document order is kept and later ones take a deterministic `-2` suffix, the
// way WordPress resolves a duplicate `post_name`, with one warning naming both
// source paths -- the same occurrence disambiguation the duplicate product grid
// already prefers over aborting (#718/#1975/#2024). Two explicit, contradicting
// `metadata.route_path` values remain the one authored ambiguity that fails closed.
$routeCollision = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Home</main>', 'nested/about.html' => '<main>One</main>', 'nested/about.htm' => '<main>Two</main>')))->toArray();
$routeCollisionPages = array(); foreach ($routeCollision['source_reports']['wordpress_site_plan']['pages'] ?? array() as $page) $routeCollisionPages[$page['source_path']] = $page;
$routeCollisionDiagnostics = array_values(array_filter($routeCollision['source_reports']['wordpress_site_plan']['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'wordpress_site_plan_colliding_page_route' === ($diagnostic['code'] ?? null)));
ConversionFindingContract::assertFindings($routeCollisionDiagnostics, 'route collision diagnostics');
$assert('failed' !== ($routeCollision['status'] ?? null) && isset($routeCollision['source_reports']['wordpress_site_plan']) && !isset($routeCollision['source_reports']['wordpress_site_plan_diagnostics']) && '/nested/about' === ($routeCollisionPages['nested/about.html']['route']['path'] ?? null) && 'about' === ($routeCollisionPages['nested/about.html']['slug'] ?? null) && '/nested/about-2' === ($routeCollisionPages['nested/about.htm']['route']['path'] ?? null) && 'about-2' === ($routeCollisionPages['nested/about.htm']['slug'] ?? null), 'Two documents deriving one route both materialize: the first in document order keeps the route and the second takes a deterministic suffix.');
$assert(1 === count($routeCollisionDiagnostics) && 'warning' === ($routeCollisionDiagnostics[0]['severity'] ?? null) && 'nested/about.htm' === ($routeCollisionDiagnostics[0]['source_path'] ?? null) && 'nested/about.html' === ($routeCollisionDiagnostics[0]['colliding_source_path'] ?? null) && '/nested/about' === ($routeCollisionDiagnostics[0]['route_path'] ?? null) && '/nested/about-2' === ($routeCollisionDiagnostics[0]['resolved_route_path'] ?? null) && str_contains((string) ($routeCollisionDiagnostics[0]['message'] ?? ''), 'nested/about.html') && str_contains((string) ($routeCollisionDiagnostics[0]['message'] ?? ''), 'nested/about.htm') && in_array('wordpress_site_plan_colliding_page_route', $routeCollision['source_reports']['wordpress_site_plan']['reporting']['diagnostic_codes'] ?? array(), true), 'One warning per collision names both colliding source paths, the shared route, and the route the later page took.');
$routeCollisionRepeat = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Home</main>', 'nested/about.html' => '<main>One</main>', 'nested/about.htm' => '<main>Two</main>')))->toArray();
$assert(($routeCollisionRepeat['source_reports']['wordpress_site_plan'] ?? null) === ($routeCollision['source_reports']['wordpress_site_plan'] ?? false), 'Collision disambiguation derives from document order, so the same artifact always produces the same routes.');

// The real shape from blocks-engine#2066: a duplicated source page whose copy
// kept a trailing `_`. The underscore stays, so the two pages derive distinct
// routes and materialize side by side with no manufactured suffix.
$duplicatedPage = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'entry_path' => 'website/index.html', 'files' => array('website/index.html' => '<main>Home</main>', 'website/servicio/sistema-de-espesor-capilar/index.html' => '<main><h1>Sistema de espesor capilar</h1></main>', 'website/servicio/sistema-de-espesor-capilar_/index.html' => '<main><h1>Terapia para el cabello</h1></main>')))->toArray();
$duplicatedPageRoutes = array(); foreach ($duplicatedPage['source_reports']['wordpress_site_plan']['pages'] ?? array() as $page) $duplicatedPageRoutes[$page['source_path']] = $page['route']['path'];
$assert('failed' !== ($duplicatedPage['status'] ?? null) && '/servicio/sistema-de-espesor-capilar' === ($duplicatedPageRoutes['website/servicio/sistema-de-espesor-capilar/index.html'] ?? null) && '/servicio/sistema-de-espesor-capilar_' === ($duplicatedPageRoutes['website/servicio/sistema-de-espesor-capilar_/index.html'] ?? null), 'A duplicated source page whose copy kept a trailing underscore materializes both pages at their own routes instead of aborting every other page in the site.');

// Segments fold rather than delete, so a separator or a diacritic keeps the
// author's words and two pages that differ only by one stay two routes.
$foldedSegments = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'entry_path' => 'website/index.html', 'files' => array('website/index.html' => '<main>Home</main>', 'website/servicios/Alisados%20Org%C3%A1nicos/index.html' => '<main>A</main>', 'website/servicios/Para%20ellos/index.html' => '<main>B</main>', 'website/servicios/paraellos.html' => '<main>C</main>', 'website/ma%C3%B1ana.html' => '<main>D</main>', 'website/maana.html' => '<main>E</main>')))->toArray();
$foldedRoutes = array(); foreach ($foldedSegments['source_reports']['wordpress_site_plan']['pages'] ?? array() as $page) $foldedRoutes[$page['source_path']] = $page['route']['path'];
$foldedCollisions = array_values(array_filter($foldedSegments['source_reports']['wordpress_site_plan']['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'wordpress_site_plan_colliding_page_route' === ($diagnostic['code'] ?? null)));
$assert('failed' !== ($foldedSegments['status'] ?? null) && '/servicios/alisados-organicos' === ($foldedRoutes['website/servicios/Alisados%20Org%C3%A1nicos/index.html'] ?? null) && '/servicios/para-ellos' === ($foldedRoutes['website/servicios/Para%20ellos/index.html'] ?? null) && '/servicios/paraellos' === ($foldedRoutes['website/servicios/paraellos.html'] ?? null) && '/manana' === ($foldedRoutes['website/ma%C3%B1ana.html'] ?? null) && '/maana' === ($foldedRoutes['website/maana.html'] ?? null) && array() === $foldedCollisions, 'Accents fold onto ASCII and runs of disallowed characters collapse to one separator, so slugs stay readable and no collision is manufactured.');

// A segment written entirely outside ASCII used to delete down to nothing and
// collapse its route onto the front page, losing every page of such a site.
$nonLatinSegments = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'entry_path' => 'website/index.html', 'files' => array('website/index.html' => '<main>Home</main>', 'website/%E4%BA%A7%E5%93%81/index.html' => '<main>A</main>', 'website/%E6%9C%8D%E5%8A%A1/index.html' => '<main>B</main>')))->toArray();
$nonLatinRoutes = array(); foreach ($nonLatinSegments['source_reports']['wordpress_site_plan']['pages'] ?? array() as $page) $nonLatinRoutes[$page['source_path']] = $page['route']['path'];
$assert('failed' !== ($nonLatinSegments['status'] ?? null) && '/' === ($nonLatinRoutes['website/index.html'] ?? null) && '/' !== ($nonLatinRoutes['website/%E4%BA%A7%E5%93%81/index.html'] ?? '/') && '/' !== ($nonLatinRoutes['website/%E6%9C%8D%E5%8A%A1/index.html'] ?? '/') && ($nonLatinRoutes['website/%E4%BA%A7%E5%93%81/index.html'] ?? null) !== ($nonLatinRoutes['website/%E6%9C%8D%E5%8A%A1/index.html'] ?? null) && 3 === count($nonLatinRoutes), 'A segment with no ASCII alphanumerics keeps a stable derived route instead of collapsing onto the front page.');

// An authored route is the one identity the plan may not silently rename.
$explicitRouteCollision = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Home</main>', array('path' => 'one.html', 'content' => '<main>One</main>', 'metadata' => array('route_path' => '/shared')), array('path' => 'two.html', 'content' => '<main>Two</main>', 'metadata' => array('route_path' => '/shared')))))->toArray();
$explicitRouteDiagnostics = array_values(array_filter($explicitRouteCollision['diagnostics'], static fn(array $diagnostic): bool => 'wordpress_site_plan_not_self_contained' === ($diagnostic['code'] ?? null)));
$assert('failed' === ($explicitRouteCollision['status'] ?? null) && !isset($explicitRouteCollision['source_reports']['wordpress_site_plan']) && 1 === count($explicitRouteDiagnostics) && 'error' === ($explicitRouteDiagnostics[0]['severity'] ?? null) && str_contains((string) ($explicitRouteDiagnostics[0]['message'] ?? ''), 'one.html') && str_contains((string) ($explicitRouteDiagnostics[0]['message'] ?? ''), 'two.html') && str_contains((string) ($explicitRouteDiagnostics[0]['message'] ?? ''), '/shared'), 'Two explicit route declarations naming one route are an authored contradiction that still fails closed, naming both colliding paths.');
$emptyIdentityFiles = array();
$emptyIdentityPaths = array();
for ($emptyPage = 0; $emptyPage < 16; ++$emptyPage) {
    $emptyPath = 0 === $emptyPage ? 'website/index.html' : 'website/page-' . $emptyPage . '.html';
    $emptyIdentityPaths[] = $emptyPath;
    $emptyIdentityFiles[$emptyPath] = '';
}
$emptyIdentityFiles['parts/sidebar.html'] = '';
$emptyIdentity = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $emptyIdentityFiles))->toArray();
$emptyIdentityDiagnostics = array_values(array_filter($emptyIdentity['diagnostics'], static fn(array $diagnostic): bool => 'wordpress_site_plan_not_self_contained' === ($diagnostic['code'] ?? null)));
$emptyIdentityByPath = array();
foreach ($emptyIdentityDiagnostics as $diagnostic) {
    if (is_string($diagnostic['source_path'] ?? null) && '' !== $diagnostic['source_path']) {
        $emptyIdentityByPath[$diagnostic['source_path']] = $diagnostic;
    }
}
ConversionFindingContract::assertFindings($emptyIdentityDiagnostics, 'empty document identity diagnostics');
$assert('failed' === ($emptyIdentity['status'] ?? null) && !isset($emptyIdentity['source_reports']['wordpress_site_plan']) && 17 === count($emptyIdentityDiagnostics) && 17 === count($emptyIdentityByPath) && $emptyIdentityDiagnostics === ($emptyIdentity['source_reports']['wordpress_site_plan_diagnostics'] ?? null), 'Empty compiled documents fail closed with one diagnostic per page and template part.');
foreach ($emptyIdentityPaths as $emptyPath) {
    $diagnostic = $emptyIdentityByPath[$emptyPath] ?? array();
    $assert('empty_block_markup' === ($diagnostic['reason'] ?? null) && 'page' === ($diagnostic['document_kind'] ?? null) && 17 === ($diagnostic['document_count'] ?? null) && str_contains((string) ($diagnostic['message'] ?? ''), $emptyPath) && str_contains((string) ($diagnostic['message'] ?? ''), 'empty block markup') && 'site_plan_document' === ($diagnostic['pattern_family'] ?? null) && ArtifactCompiler::class === ($diagnostic['source'] ?? null) && '' === (string) ($emptyIdentity['source_reports']['compiled_site']['pages'][array_search($emptyPath, array_column($emptyIdentity['source_reports']['compiled_site']['pages'], 'source_path'), true)]['block_markup'] ?? 'missing'), 'Empty page diagnostics name the source path, empty-markup condition, and total document count.');
}
$emptyPartDiagnostic = $emptyIdentityByPath['parts/sidebar.html'] ?? array();
$assert('empty_block_markup' === ($emptyPartDiagnostic['reason'] ?? null) && 'template_part' === ($emptyPartDiagnostic['document_kind'] ?? null) && str_contains((string) ($emptyPartDiagnostic['message'] ?? ''), 'parts/sidebar.html'), 'Empty template parts are named with the markup condition and document kind.');
$emptyIdentityWithFont = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="assets/fonts.css">', 'assets/fonts.css' => '@font-face{font-family:Test;src:url("font.woff2")}', 'assets/font.woff2' => 'font-data')))->toArray();
$assert('failed' === ($emptyIdentityWithFont['status'] ?? null) && !isset($emptyIdentityWithFont['source_reports']['wordpress_site_plan']) && array() !== ($emptyIdentityWithFont['source_reports']['font_materialization'] ?? array()) && 'blocks-engine/php-transformer/font-materialization-plan/v1' === ($emptyIdentityWithFont['source_reports']['font_materialization']['schema'] ?? null), 'Identity-failure results retain established report-only font materialization evidence.');
$mixedIdentity = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Home</main>', 'about.html' => '', 'contact.html' => '')))->toArray();
$mixedIdentityDiagnostics = array_values(array_filter($mixedIdentity['diagnostics'], static fn(array $diagnostic): bool => 'wordpress_site_plan_not_self_contained' === ($diagnostic['code'] ?? null)));
$assert(array('about.html', 'contact.html') === array_column($mixedIdentityDiagnostics, 'source_path') && array('empty_block_markup', 'empty_block_markup') === array_column($mixedIdentityDiagnostics, 'reason') && 2 === ($mixedIdentityDiagnostics[0]['document_count'] ?? null), 'Identity diagnostics name every empty document and omit pages that compiled to block markup.');
$unsafeIdentityInput = $first;
$unsafeIdentityInput['source_reports']['compiled_site']['pages'][0]['source_path'] = '../escape.html';
$unsafeIdentityInput['source_reports']['compiled_site']['pages'][1]['source_path'] = '/absolute.html';
try {
    (new WordPressSitePlan())->fromResult($unsafeIdentityInput);
    $assert(false, 'Unsafe compiled identities fail closed before site-plan assembly.');
} catch (DocumentIdentityException $unsafeIdentityException) {
    $unsafeIdentityDiagnostics = $unsafeIdentityException->diagnostics();
    ConversionFindingContract::assertFindings($unsafeIdentityDiagnostics, 'unsafe document identity diagnostics');
    $assert(array('../escape.html', '/absolute.html') === array_column($unsafeIdentityDiagnostics, 'source_path') && array('unsafe_identity', 'unsafe_identity') === array_column($unsafeIdentityDiagnostics, 'reason') && 2 === ($unsafeIdentityDiagnostics[0]['document_count'] ?? null) && str_contains((string) ($unsafeIdentityDiagnostics[0]['message'] ?? ''), 'safe source path') && str_contains($unsafeIdentityException->getMessage(), '2 compiled site document'), 'Unsafe identities name every offending source path and the unsafe-identity condition.');
}
$emptyPlanInput = $first;
foreach ($emptyPlanInput['source_reports']['compiled_site']['pages'] as &$emptyPlanPage) {
    $emptyPlanPage['block_markup'] = '';
}
unset($emptyPlanPage);
try {
    (new WordPressSitePlan())->fromResult($emptyPlanInput);
    $assert(false, 'Empty compiled markup fails closed during site-plan assembly.');
} catch (DocumentIdentityException $emptyPlanException) {
    $emptyPlanDiagnostics = $emptyPlanException->diagnostics();
    $assert(count($emptyPlanInput['source_reports']['compiled_site']['pages']) === count($emptyPlanDiagnostics) && array('empty_block_markup') === array_values(array_unique(array_column($emptyPlanDiagnostics, 'reason'))) && $emptyPlanInput['source_reports']['compiled_site']['pages'][0]['source_path'] === ($emptyPlanDiagnostics[0]['source_path'] ?? null), 'Site-plan assembly reports every empty compiled page, not only the first.');
}
$boundedIdentityInput = $first;
$boundedIdentityPages = array();
for ($boundedPage = 0; $boundedPage < DocumentIdentity::MAX_DIAGNOSTICS + 10; ++$boundedPage) {
    $boundedIdentityPages[] = array('source_path' => 'page-' . $boundedPage . '.html', 'block_markup' => '', 'slug' => 'page-' . $boundedPage, 'title' => 'Page ' . $boundedPage);
}
$boundedIdentityInput['source_reports']['compiled_site']['pages'] = $boundedIdentityPages;
$boundedIdentityInput['source_reports']['compiled_site']['template_parts'] = array();
try {
    (new WordPressSitePlan())->fromResult($boundedIdentityInput);
    $assert(false, 'Oversized empty-document sets fail closed with bounded diagnostics.');
} catch (DocumentIdentityException $boundedIdentityException) {
    $boundedIdentityDiagnostics = $boundedIdentityException->diagnostics();
    $boundedRetained = array_values(array_filter($boundedIdentityDiagnostics, static fn(array $diagnostic): bool => 'truncated' !== ($diagnostic['reason'] ?? null)));
    $boundedTruncation = array_values(array_filter($boundedIdentityDiagnostics, static fn(array $diagnostic): bool => 'truncated' === ($diagnostic['reason'] ?? null)));
    $assert(DocumentIdentity::MAX_DIAGNOSTICS === count($boundedRetained) && 1 === count($boundedTruncation) && (DocumentIdentity::MAX_DIAGNOSTICS + 10) === ($boundedTruncation[0]['document_count'] ?? null) && 10 === ($boundedTruncation[0]['omitted_count'] ?? null) && !isset($boundedIdentityDiagnostics[0]['block_markup']), 'Identity diagnostics stay bounded by document count and omit compiled markup payloads.');
}
$encodedRoute = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Home</main>', 'nested%2fabout.html' => '<main>Encoded</main>')))->toArray();
$assert(isset($encodedRoute['source_reports']['wordpress_site_plan_diagnostics']), 'Encoded source paths fail closed before they can become ambiguous page routes.');
// A percent sequence inside one path segment is the author's title punctuation that
// the source CMS slugified into a filename, not path structure. It decodes into the
// author's words instead of failing the whole plan.
$encodedTitles = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main>Home</main>', "website/press/starvault%3A-the-world's-first-service/index.html" => '<main>Colon</main>', 'website/press/lonestar%E2%80%99s-data-center/index.html' => '<main>Apostrophe</main>', 'website/press/%245m-raised/index.html' => '<main>Currency</main>', 'website/press/dr.-jose-hernandez%2C-joins-main-board/index.html' => '<main>Comma</main>', 'website/press/starfield-is-headed-to-the-moon-are-you%3F/index.html' => '<main>Question</main>')))->toArray();
$encodedTitlePages = array(); foreach (($encodedTitles['source_reports']['wordpress_site_plan']['pages'] ?? array()) as $page) $encodedTitlePages[$page['source_path']] = $page;
$assert(!isset($encodedTitles['source_reports']['wordpress_site_plan_diagnostics']) && 6 === count(array_filter($encodedTitlePages, static fn(array $page): bool => empty($page['synthetic']))) && '/press/starvault-the-worlds-first-service' === ($encodedTitlePages["website/press/starvault%3A-the-world's-first-service/index.html"]['route']['path'] ?? null) && '/press/lonestars-data-center' === ($encodedTitlePages['website/press/lonestar%E2%80%99s-data-center/index.html']['route']['path'] ?? null) && '/press/5m-raised' === ($encodedTitlePages['website/press/%245m-raised/index.html']['route']['path'] ?? null) && '/press/dr-jose-hernandez-joins-main-board' === ($encodedTitlePages['website/press/dr.-jose-hernandez%2C-joins-main-board/index.html']['route']['path'] ?? null) && '/press/starfield-is-headed-to-the-moon-are-you' === ($encodedTitlePages['website/press/starfield-is-headed-to-the-moon-are-you%3F/index.html']['route']['path'] ?? null) && 'dr-jose-hernandez-joins-main-board' === ($encodedTitlePages['website/press/dr.-jose-hernandez%2C-joins-main-board/index.html']['slug'] ?? null), 'Encoded title punctuation in a source path segment slugifies into the authored route instead of aborting the plan.');
// Decoding is exactly one pass and carries no meaning of its own: an encoded segment
// resolves to the route its decoded literal spelling already produces.
// `null` means the plan failed closed with a diagnostic; `''` means the plan
// succeeded but lost the page, which is never an acceptable outcome here.
$encodedRouteFor = static function (string $path): ?string { $compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main>Home</main>', $path => '<main>Encoded</main>')))->toArray(); if (isset($compiled['source_reports']['wordpress_site_plan_diagnostics'])) return null; foreach (($compiled['source_reports']['wordpress_site_plan']['pages'] ?? array()) as $page) if ($path === ($page['source_path'] ?? null)) return (string) $page['route']['path']; return ''; };
$assert($encodedRouteFor('website/%C3%BCber-uns.html') === $encodedRouteFor('website/über-uns.html') && $encodedRouteFor("website/starvault%3A-the-world's-first.html") === $encodedRouteFor("website/starvault:-the-world's-first.html"), 'An encoded source path resolves to the same canonical route as its decoded literal spelling.');
// Residue a single decode cannot resolve is inert punctuation the slugifier already
// strips, so it must not abort a plan either.
$assert('/100-organic' === $encodedRouteFor('website/100%-organic.html') && '/savezzbig' === $encodedRouteFor('website/save%ZZbig.html') && '/halfcut' === $encodedRouteFor('website/half%E2%80cut.html') && '/nested2fabout' === $encodedRouteFor('website/nested%252Fabout.html'), 'A literal percent, an invalid sequence, a truncated sequence, and a double-encoded separator stay inside one path segment.');
// The safety property the blanket rejection protected: one decode must never give a
// path structure the undecoded path did not have, so encoded separators, dot
// segments, and encoded NUL still fail closed on the rules `safePath()` enforces.
$assert(null === $encodedRouteFor('website/nested%2Fabout.html') && null === $encodedRouteFor('website/nested%5Cabout.html') && null === $encodedRouteFor('website/%2E%2E/escape.html') && null === $encodedRouteFor('website/%2E%2E%2Fescape.html') && null === $encodedRouteFor('website/nul%00byte.html'), 'Encoded separators, encoded dot segments, and encoded NUL bytes still fail closed instead of decoding into route structure.');
// Route *resolution* honors the same decoding contract as route derivation: a
// rebased canonical or body link that spells the artifact's literal `%XX` file
// name resolves verbatim to the page's decoded route instead of aborting the plan.
$encodedHref = 'press-release/lonestar%E2%80%99s-data-center%3A-ready/index.html';
$encodedReferences = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><head><link rel="canonical" href="/index.html"></head><body><main><h1>Home</h1><a href="/' . $encodedHref . '">Story</a></main></body>', 'website/' . $encodedHref => '<!doctype html><head><link rel="canonical" href="/' . $encodedHref . '"></head><body><main><h1>Story</h1></main></body>')))->toArray();
$encodedReferencePages = array(); foreach (($encodedReferences['source_reports']['wordpress_site_plan']['pages'] ?? array()) as $page) $encodedReferencePages[$page['source_path']] = $page;
$assert(!isset($encodedReferences['source_reports']['wordpress_site_plan_diagnostics']) && '/press-release/lonestars-data-center-ready' === ($encodedReferencePages['website/' . $encodedHref]['route']['path'] ?? null) && '/press-release/lonestars-data-center-ready' === ($encodedReferencePages['website/' . $encodedHref]['document_metadata']['links'][0]['url'] ?? null) && str_contains((string) ($encodedReferencePages['website/index.html']['canonical_block_markup'] ?? ''), 'href="/press-release/lonestars-data-center-ready"'), 'A head canonical and body link spelling an encoded artifact path resolve to the decoded route and the plan materializes.');
// A standards-encoded reference to a literally-named file resolves through one
// per-segment decode when no artifact path carries the encoded spelling.
$decodedFallback = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><a href="/press/hello%20world/index.html">Spaced</a></main>', 'website/press/hello world/index.html' => '<!doctype html><head><link rel="canonical" href="/press/hello%20world/index.html"></head><body><main>Spaced</main></body>')))->toArray();
$decodedFallbackPages = array(); foreach (($decodedFallback['source_reports']['wordpress_site_plan']['pages'] ?? array()) as $page) $decodedFallbackPages[$page['source_path']] = $page;
$assert(!isset($decodedFallback['source_reports']['wordpress_site_plan_diagnostics']) && '/press/hello-world' === ($decodedFallbackPages['website/press/hello world/index.html']['route']['path'] ?? null) && '/press/hello-world' === ($decodedFallbackPages['website/press/hello world/index.html']['document_metadata']['links'][0]['url'] ?? null) && str_contains((string) ($decodedFallbackPages['website/index.html']['canonical_block_markup'] ?? ''), 'href="/press/hello-world"'), 'An encoded reference to a literally-named artifact file resolves through the per-segment decoded fallback.');
// The safety property resolution inherits: one decode must never give a reference
// the path structure its raw spelling did not have. Encoded separators and dot
// segments stay unresolved — a canonical keeps failing closed, a navigation link
// keeps its authored bytes instead of decoding into a different page's route.
$structuralCanonical = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><head><link rel="canonical" href="/nested%2Fabout/index.html"></head><body><main>Home</main></body>', 'website/nested/about/index.html' => '<main>About</main>')))->toArray();
$structuralDotCanonical = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<!doctype html><head><link rel="canonical" href="/press/%2E%2E/index.html"></head><body><main>Home</main></body>', 'website/press/story/index.html' => '<main>Story</main>')))->toArray();
$structuralOmission = static fn(array $result): array => array_values(array_filter($result['source_reports']['wordpress_site_plan']['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'wordpress_site_plan_omitted_link_declaration' === ($diagnostic['code'] ?? null)));
$assert(isset($structuralCanonical['source_reports']['wordpress_site_plan']) && isset($structuralDotCanonical['source_reports']['wordpress_site_plan']) && array() === ($structuralCanonical['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['links'] ?? null) && array() === ($structuralDotCanonical['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['links'] ?? null), 'A canonical whose decode would introduce path structure stays unresolved: it is omitted rather than bound to a different page, and the plan survives.');
$assert('/nested%2Fabout/index.html' === ($structuralOmission($structuralCanonical)[0]['value'] ?? null) && 'unresolved_local_url' === ($structuralOmission($structuralCanonical)[0]['reason_code'] ?? null) && '/press/%2E%2E/index.html' === ($structuralOmission($structuralDotCanonical)[0]['value'] ?? null), 'The omitted structural canonical is reported with its authored, undecoded bytes.');
$structuralNavigation = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><a href="/nested%2Fabout/index.html">About</a></main>', 'website/nested/about/index.html' => '<main>About</main>')))->toArray();
$structuralNavigationMarkup = (string) (($structuralNavigation['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? ''));
$assert(str_contains($structuralNavigationMarkup, 'href="/nested%2Fabout/index.html"') && !str_contains($structuralNavigationMarkup, '"/nested/about"'), 'A navigation link whose decode would introduce path structure degrades with its authored bytes instead of resolving.');
$routeLinks = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Home</main>', 'about.html' => '<main>About</main>', 'nested/about.html' => '<!doctype html><head><link rel="alternate" href="../about.html?from=nested#bio"></head><body><main><a href="../about.html?from=nested#bio">Root about</a><form action="../about.html?from=form#submit" method="post"><label>Email <input name="email" type="email"></label><button type="submit">Submit</button></form></main></body>', 'nested/deep/about.html' => '<main><a href="/nested/about.html?from=root#top">Nested about</a></main>')))->toArray();
$routeLinkPlan = $routeLinks['source_reports']['wordpress_site_plan']; $routeLinkPages = array(); foreach ($routeLinkPlan['pages'] as $page) $routeLinkPages[$page['source_path']] = $page; $exportedRoutes = array(); foreach ($routeLinkPlan['routes'] as $route) $exportedRoutes[$route['source_path']] = $route['target_path'];
$assert('/nested/about' === ($exportedRoutes['nested/about.html'] ?? null) && '/nested/deep/about' === ($exportedRoutes['nested/deep/about.html'] ?? null) && str_contains((string) ($routeLinkPages['nested/about.html']['canonical_block_markup'] ?? ''), '/about?from=nested#bio') && str_contains((string) ($routeLinkPages['nested/about.html']['canonical_block_markup'] ?? ''), 'action="/about?from=form#submit"') && str_contains((string) ($routeLinkPages['nested/deep/about.html']['canonical_block_markup'] ?? ''), '/nested/about?from=root#top') && '/about?from=nested#bio' === ($routeLinkPages['nested/about.html']['document_metadata']['links'][0]['url'] ?? null), 'Canonical routes rewrite nested and root-relative document links, form actions, metadata hrefs, and query/fragment suffixes from one route map.');
$absoluteRouteLinks = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://source.example.test/'), 'files' => array('website/index.html' => '<main><a href="https://source.example.test/contact?from=home#form">Contact</a><a href="https://external.example.test/contact">External</a></main>', 'website/contact/index.html' => '<main>Contact</main>')))->toArray();
$absoluteRoutePage = $absoluteRouteLinks['source_reports']['wordpress_site_plan']['pages'][0] ?? array();
$assert(str_contains((string) ($absoluteRoutePage['canonical_block_markup'] ?? ''), 'href="/contact?from=home#form"') && str_contains((string) ($absoluteRoutePage['canonical_block_markup'] ?? ''), 'href="https://external.example.test/contact"') && 'https://source.example.test/' === ($absoluteRouteLinks['provenance'][0]['source_url'] ?? null), 'Proven same-origin absolute links become canonical routes while external origins remain unchanged.');
$absoluteCompanionRoutes = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://source.example.test/'), 'files' => array('website/index.html' => '<main><nav><a href="https://source.example.test/contact?from=nav#top">Contact</a></nav><form action="https://source.example.test/nested/team.html?from=form#submit" method="post"><input name="email"><button>Submit</button></form><a href="https://source.example.test/nested/team.html?from=image#bio"><img src="images/team.svg" data-pin-url="https://source.example.test/contact?from=pin#quote" alt="Team"></a><a href="https://external.example.test/contact">External</a></main>', 'website/contact/index.html' => '<main>Contact</main>', 'website/nested/team.html' => '<main>Team</main>', 'website/images/team.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>')))->toArray();
$absoluteCompanionMarkup = (string) (($absoluteCompanionRoutes['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? '')) . implode('', array_column($absoluteCompanionRoutes['source_reports']['wordpress_site_plan']['menus'], 'block_markup'));
$assert(!isset($absoluteCompanionRoutes['source_reports']['wordpress_site_plan_diagnostics']) && str_contains($absoluteCompanionMarkup, '"url":"/contact?from=nav#top"') && str_contains($absoluteCompanionMarkup, 'action="/nested/team?from=form#submit"') && str_contains($absoluteCompanionMarkup, 'href=\\u0022/nested/team?from=image#bio\\u0022') && str_contains($absoluteCompanionMarkup, 'data-pin-url=\\u0022/contact?from=pin#quote\\u0022') && str_contains($absoluteCompanionMarkup, 'https://external.example.test/contact') && !str_contains($absoluteCompanionMarkup, 'https://source.example.test/'), 'Same-origin absolute document URLs resolve through the canonical route map in native block attributes, normal markup, and escaped companion HTML while preserving root/nested query fragments and external origins.');
$ambiguousAbsoluteRoute = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main><a href="https://source.example.test/contact">Contact</a></main>', 'website/contact/index.html' => '<main>Contact</main>')))->toArray();
$ambiguousAbsoluteMarkup = (string) (($ambiguousAbsoluteRoute['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? ''));
$assert(!isset($ambiguousAbsoluteRoute['source_reports']['wordpress_site_plan_diagnostics']) && str_contains($ambiguousAbsoluteMarkup, 'https://source.example.test/contact') && !str_contains($ambiguousAbsoluteMarkup, '"url":"/contact"'), 'Absolute document URLs remain external when capture provenance does not establish their origin.');
$overrideInput = $routeLinks; foreach ($overrideInput['source_reports']['compiled_site']['pages'] as &$page) if ('about.html' === ($page['source_path'] ?? null)) $page['metadata']['route_path'] = '/company/about'; unset($page); $overridePlan = (new WordPressSitePlan())->fromResult($overrideInput);
$overridePages = array(); foreach ($overridePlan['pages'] as $page) $overridePages[$page['source_path']] = $page;
$assert('/company/about' === ($overridePages['about.html']['route']['path'] ?? null), 'A declared safe route override is the canonical route source before projection.');
$collisionOverride = $overrideInput; foreach ($collisionOverride['source_reports']['compiled_site']['pages'] as &$page) if ('nested/about.html' === ($page['source_path'] ?? null)) $page['metadata']['route_path'] = '/company/about'; unset($page);
$throws(static fn() => (new WordPressSitePlan())->fromResult($collisionOverride), 'Colliding explicit route overrides fail before document projection.');
$duplicates = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><body><main>Duplicate scripts</main><script src="https://cdn.example.test/duplicate.js"></script><script src="https://cdn.example.test/duplicate.js"></script></body></html>')))->toArray();
$duplicateBootstrap = $writeMap($duplicates['source_reports']['wordpress_site_plan']['writes'] ?? array())['functions.php']['payload']['data'] ?? '';
$assert(2 === substr_count((string) $duplicateBootstrap, 'https://cdn.example.test/duplicate.js') && 2 === substr_count((string) $duplicateBootstrap, 'wp_register_script'), 'Repeated declarations retain their deterministic distinct registrations rather than colliding or silently deduplicating execution.');

$malformed = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<head><link rel=stylesheet href=assets/site.css broken="unterminated><link rel=stylesheet href=assets/site.css media=""></head><body><main><h1>Malformed</h1></main><script src=assets/app.js type=module defer></script></body>', 'assets/site.css' => 'body{}', 'assets/app.js' => 'window.app=true;')))->toArray();
$malformedPlan = $malformed['source_reports']['wordpress_site_plan'] ?? array();
$malformedPage = $malformedPlan['pages'][0] ?? array();
$assert(1 === count($malformedPage['document_metadata']['links'] ?? array()) && str_starts_with((string) ($malformedPage['document_metadata']['links'][0]['asset_reference'] ?? ''), WordPressSitePlan::TOKEN_PREFIX) && true === ($malformedPage['document_metadata']['scripts'][0]['module'] ?? null) && true === ($malformedPage['document_metadata']['scripts'][0]['defer'] ?? null), 'Markup inside a malformed quoted value remains attribute text, while the real local link and later module defer semantics remain intact.');

$rootRelative = (new ArtifactCompiler())->compile(array('entrypoint' => 'nested/index.html', 'files' => array(
    'nested/index.html' => '<!doctype html><head><link rel="stylesheet" href="/assets/site.css?theme=1#main"><script src="/assets/app.js?build=2#run"></script></head><body><img src="/assets/logo.svg?width=40#hero" srcset="/assets/logo.svg?one=1#one 1x, /assets/logo.svg?two=2#two 2x" poster="/assets/poster.jpg"><div style="background-image:url(&quot;/assets/logo.svg&quot;)"></div><a href="/application-route#anchor">Route</a><a href="#local">Local</a><a href="https://example.test/external">External</a><a href="//cdn.example.test/library.js">Protocol</a><a href="mailto:test@example.test">Mail</a><a href="tel:+15551212">Tel</a><img src="data:image/svg+xml,svg"><img src="blob:https://example.test/blob"></body>',
    'assets/site.css' => '@import "/assets/import.css?version=3#import"; @font-face{src:url("/assets/font.woff2?font=1#face")} main{background:url(/assets/logo.svg?background=1#image)} .quoted{background:url("/assets/logo(1).svg?quoted=1#image")} .unquoted{background:url(/assets/logo.svg?unquoted=1#image)} .escaped{background:url("/assets/logo\\(1\\).svg?escaped=1#image")} .malformed{background:url("/assets/logo(1).svg?broken=1#image"}',
    'assets/import.css' => 'main{background:url(/assets/logo.svg)}',
    'assets/app.js' => 'window.app=true;',
    'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
    'assets/logo(1).svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
    'assets/poster.jpg' => 'poster',
    'assets/font.woff2' => 'font',
)))->toArray();
$rootPlan = $rootRelative['source_reports']['wordpress_site_plan'] ?? array();
$assert(array() !== $rootPlan && !isset($rootRelative['source_reports']['wordpress_site_plan_diagnostics']), 'SSI WebsiteArtifact document-metadata smoke fixture emits a self-contained WordPress site plan.');
$rootPage = $rootPlan['pages'][0] ?? array();
$rootCss = $writeMap($rootPlan['writes'])['assets/assets/site.css']['payload']['data'] ?? '';
$assert(str_contains((string) $rootCss, WordPressSitePlan::TOKEN_PREFIX) && str_contains((string) $rootCss, '?version=3#import') && str_contains((string) $rootCss, '?font=1#face') && str_contains((string) $rootCss, '?background=1#image') && str_contains((string) $rootCss, '}}?quoted=1#image') && str_contains((string) $rootCss, '}}?unquoted=1#image') && str_contains((string) $rootCss, '}}?escaped=1#image') && str_contains((string) $rootCss, '/assets/logo(1).svg?broken=1#image'), 'Bounded CSS URL parsing canonicalizes quoted, unquoted, and escaped assets while preserving malformed calls and suffixes.');
$packagedExternal = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => '<main>Home</main>', 'website/_external/www.example.test/404.html' => '<head><link rel="apple-touch-icon" href="images/logo.jpg"></head><main>Missing</main>', 'website/images/logo.jpg' => 'image')))->toArray();
$packagedExternalPages = array(); foreach ($packagedExternal['source_reports']['wordpress_site_plan']['pages'] ?? array() as $page) $packagedExternalPages[$page['source_path']] = $page;
$assert(str_starts_with((string) ($packagedExternalPages['website/_external/www.example.test/404.html']['document_metadata']['links'][0]['asset_reference'] ?? ''), WordPressSitePlan::TOKEN_PREFIX), 'Packaged external documents resolve entry-root asset metadata after relative resolution misses.');
$base64Binary = "\xff\xd8binary\0image";
$base64Artifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    array('path' => 'website/index.html', 'type' => 'text/html', 'content_base64' => base64_encode('<link rel="stylesheet" href="files/main.css"><main><div class="hero"><div class="content"><h1>Base64 fixture</h1><p>Body</p></div></div></main>')),
    array('path' => 'website/files/main.css', 'type' => 'text/css', 'content_base64' => base64_encode('.hero{width:100%;height:640px;background:url(theme/images/default-bg.jpg) center/cover no-repeat}h1{cursor:url(theme/images/default-bg.jpg),auto}')),
    array('path' => 'website/files/theme/images/default-bg.jpg', 'type' => 'image/jpeg', 'content_base64' => base64_encode($base64Binary)),
    array('path' => 'website/files/app.js', 'type' => 'application/javascript', 'content_base64' => base64_encode('const replacement = "$1";')),
    array('path' => 'website/files/plain.js', 'type' => 'application/javascript', 'content' => 'const template = \'<img src="\\/ajax\\/api\\/JsonRPC\\/">\';'),
)))->toArray();
$base64Plan = $base64Artifact['source_reports']['wordpress_site_plan'] ?? array();
$base64Writes = $writeMap($base64Plan['writes'] ?? array());
$assert(array() !== $base64Plan && 'utf8' === ($base64Writes['assets/website/files/main.css']['payload']['encoding'] ?? null) && str_contains((string) ($base64Writes['assets/website/files/main.css']['payload']['data'] ?? ''), WordPressSitePlan::TOKEN_PREFIX), 'Base64-transported text assets are decoded and canonicalized into self-contained UTF-8 writes.');
$assert(! str_contains((string) ($base64Plan['pages'][0]['canonical_block_markup'] ?? ''), 'blocks-engine-background-image'), 'Stylesheet-owned backgrounds on content containers are not duplicated as in-flow image blocks.');
$assert('base64' === ($base64Writes['assets/website/files/theme/images/default-bg.jpg']['payload']['encoding'] ?? null) && $base64Binary === base64_decode((string) ($base64Writes['assets/website/files/theme/images/default-bg.jpg']['payload']['data'] ?? ''), true), 'Base64-transported binary assets remain byte-for-byte base64 writes.');
$assert('base64' === ($base64Writes['assets/website/files/app.js']['payload']['encoding'] ?? null) && 'const replacement = "$1";' === base64_decode((string) ($base64Writes['assets/website/files/app.js']['payload']['data'] ?? ''), true), 'Base64-transported scripts retain their opaque transport and bytes.');
$assert('utf8' === ($base64Writes['assets/website/files/plain.js']['payload']['encoding'] ?? null), 'UTF-8 scripts remain materializable without applying HTML and CSS reference parsing to JavaScript syntax.');
$emptyVisualLeaves = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    'website/index.html' => '<link rel="stylesheet" href="css/site.css"><main><p class="eyebrow"><span class="eyebrow-marker"></span> Architecture overview</p><div class="fallback-model"><div><span class="signal green"></span><strong>Green</strong></div><div><span class="signal amber"></span><strong>Amber</strong></div><div><span class="signal purple"></span><strong>Purple</strong></div><div><span class="signal red"></span><strong>Red</strong></div><span class="transparent-noise"></span><span class="zero-size-noise"></span><span class="transparent-border-noise"></span></div></main>',
    'website/css/site.css' => '.eyebrow{display:flex;gap:.65rem}.eyebrow-marker{display:block;width:24px;height:2px;background:#1f6b4f}.fallback-model{display:grid}.signal{display:block;width:24px;height:4px;border-radius:999px}.signal.green{background:#1f6b4f}.signal.amber{background:#ff8d62}.signal.purple{background:#7866d5}.signal.red{background:#d85f56}.transparent-noise{display:block;width:24px;height:4px;background:transparent}.zero-size-noise{display:block;width:0;height:4px;background:#111}.transparent-border-noise{display:block;width:24px;height:4px;border:1px solid transparent}',
)))->toArray();
$emptyVisualLeavesPlan = $emptyVisualLeaves['source_reports']['wordpress_site_plan'] ?? array();
$emptyVisualLeavesMarkup = (string) ($emptyVisualLeavesPlan['pages'][0]['canonical_block_markup'] ?? '');
$emptyVisualLeavesCss = implode("\n", array_map(static fn (array $write): string => str_ends_with((string) ($write['target_path'] ?? ''), '.css') ? (string) ($write['payload']['data'] ?? '') : '', $emptyVisualLeavesPlan['writes'] ?? array()));
$assert(1 === substr_count($emptyVisualLeavesMarkup, '<!-- wp:paragraph {"className":"eyebrow"') && str_contains($emptyVisualLeavesMarkup, 'eyebrow-marker') && strpos($emptyVisualLeavesMarkup, 'eyebrow-marker') < strpos($emptyVisualLeavesMarkup, 'Architecture overview'), 'Linked stylesheet retains a painted empty eyebrow marker in source order inside one native paragraph shell.');
$assert(! str_contains($emptyVisualLeavesMarkup, 'wp-block-group eyebrow') && ! preg_match('/<p class="[^"]*eyebrow[^\"]*blocks-engine-synthetic-paragraph/', $emptyVisualLeavesMarkup), 'Painted RichText markers do not add group or synthetic-paragraph geometry to the source paragraph.');
$assert(4 === substr_count($emptyVisualLeavesMarkup, '<p class="blocks-engine-synthetic-paragraph"><strong>'), 'Standalone inline signal labels use synthetic paragraphs without UA margins.');
$assert(4 === substr_count($emptyVisualLeavesMarkup, 'wp-block-spacer signal'), 'Linked stylesheet preserves each bounded, painted empty visual leaf as a directly rendered native spacer.');
$assert(str_contains($emptyVisualLeavesMarkup, 'signal green') && str_contains($emptyVisualLeavesMarkup, 'signal amber') && str_contains($emptyVisualLeavesMarkup, 'signal purple') && str_contains($emptyVisualLeavesMarkup, 'signal red'), 'Linked stylesheet preserves the final native save shape for each visual leaf.');
$assert(4 === substr_count($emptyVisualLeavesMarkup, 'wp-block-spacer') && str_contains($emptyVisualLeavesMarkup, 'height:4px;width:24px') && strpos($emptyVisualLeavesMarkup, 'wp-block-spacer signal green') < strpos($emptyVisualLeavesMarkup, '<strong>Green</strong>') && ! str_contains($emptyVisualLeavesMarkup, 'wp-block-group signal'), 'Final frontend save markup keeps each signal as its rendered source-class carrier before its card label, without a wrapper-only group.');
$assert(str_contains($emptyVisualLeavesCss, 'width:24px;height:4px') && str_contains($sourceCss($emptyVisualLeavesCss), 'background:#1f6b4f') && str_contains($sourceCss($emptyVisualLeavesCss), 'background:#d85f56'), 'Frontend stylesheet preserves signal dimensions and paint for the saved signal carriers.');
$assert(! str_contains($emptyVisualLeavesMarkup, 'transparent-noise'), 'Transparent empty leaves remain dropped.');
$assert(! str_contains($emptyVisualLeavesMarkup, 'zero-size-noise'), 'Zero-size empty leaves remain dropped.');
$assert(! str_contains($emptyVisualLeavesMarkup, 'transparent-border-noise'), 'Transparent-border empty leaves remain dropped.');
$assert(! str_contains($emptyVisualLeavesMarkup, '<!-- wp:html'), 'Bounded visual leaves retain native Gutenberg blocks without core/html fallback.');
WordPressSitePlan::assertValid($emptyVisualLeavesPlan);
$classOnlyPaintedSpacers = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    'website/index.html' => '<link rel="stylesheet" href="css/site.css"><main><span class="mark-a"></span><span class="mark-b"></span><span class="mark-c"></span><span class="mark-d"></span><span class="clear-mark"></span><span class="flat-mark"></span></main>',
    'website/css/site.css' => '.mark-a,.mark-b,.mark-c,.mark-d,.clear-mark,.flat-mark{display:block;width:24px;height:4px}.mark-a{background:#163}span.mark-b{background:#f86}.mark-c{background-color:#75c}.mark-d{background:#d55}.clear-mark{background:transparent}.flat-mark{width:0;background:#111}',
)))->toArray();
$classOnlyPaintedSpacersPlan = $classOnlyPaintedSpacers['source_reports']['wordpress_site_plan'] ?? array();
$classOnlyPaintedSpacersMarkup = (string) ($classOnlyPaintedSpacersPlan['pages'][0]['canonical_block_markup'] ?? '');
$classOnlyPaintedSpacersCss = implode("\n", array_map(static fn (array $write): string => str_ends_with((string) ($write['target_path'] ?? ''), '.css') ? (string) ($write['payload']['data'] ?? '') : '', $classOnlyPaintedSpacersPlan['writes'] ?? array()));
$assert(4 === substr_count($classOnlyPaintedSpacersMarkup, 'wp-block-spacer'), 'Class-only 24x4 painted leaves without border radius retain native spacer blocks for each paint variant.');
$assert(! str_contains($classOnlyPaintedSpacersMarkup, 'background-color:#163') && str_contains($sourceCss($classOnlyPaintedSpacersCss), 'background:#163') && str_contains($sourceCss($classOnlyPaintedSpacersCss), 'background:#f86') && str_contains($sourceCss($classOnlyPaintedSpacersCss), 'background-color:#75c') && str_contains($sourceCss($classOnlyPaintedSpacersCss), 'background:#d55'), 'Resolved class-owned spacer paints remain in deterministic projected CSS when spacer metadata rejects native background support.');
$assert(! str_contains($classOnlyPaintedSpacersMarkup, 'clear-mark') && ! str_contains($classOnlyPaintedSpacersMarkup, 'flat-mark') && ! str_contains($classOnlyPaintedSpacersMarkup, '<!-- wp:html'), 'Transparent and zero-size class-only leaves remain omitted without HTML fallback.');
WordPressSitePlan::assertValid($classOnlyPaintedSpacersPlan);
$rootResolved = (new WordPressSitePlanResolver())->resolve($rootPlan, array('theme_uri' => 'https://example.test/wp-content/themes/root'));
$assert(true === (static function () use ($rootResolved): bool { WordPressSitePlan::assertValid($rootResolved); return true; })(), 'Public validation accepts root-relative metadata resolutions with query and fragment suffixes.');
$rootResolvedPage = $rootResolved['pages'][0] ?? array();
$assert('https://example.test/wp-content/themes/root/assets/assets/site.css?theme=1#main' === ($rootResolvedPage['document_metadata']['links'][0]['resolved_url'] ?? null) && 'https://example.test/wp-content/themes/root/assets/assets/app.js?build=2#run' === ($rootResolvedPage['document_metadata']['scripts'][0]['resolved_url'] ?? null), 'Resolved metadata URLs use the declared write URL and preserve query and fragment suffixes.');
$rootResolvedCss = $writeMap($rootResolved['writes'])['assets/assets/site.css']['payload']['data'] ?? '';
$assert(str_contains((string) $rootResolvedCss, 'logo(1).svg?quoted=1#image') && str_contains((string) $rootResolvedCss, 'logo(1).svg?escaped=1#image') && !str_contains((string) $rootResolvedCss, 'https://example.test'), 'Quoted and escaped parenthesized CSS URLs resolve through portable declared asset writes.');
$rootBootstrap = $writeMap($rootPlan['writes'])['functions.php']['payload']['data'] ?? '';
$assert(str_contains((string) $rootBootstrap, "get_theme_file_uri( 'assets/assets/app.js' )") && str_contains((string) $rootBootstrap, "'?build=2#run'"), 'Canonical script writes preserve root-relative local source identity and query/fragment suffixes without resolver-specific URLs.');
$canonicalizer = new \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetReferenceCanonicalizer($rootPlan['reference_tokens']);
$rootLogo = $canonicalizer->reference('/assets/logo.svg?width=40#hero', 'nested/index.html');
$markupReferences = $canonicalizer->content('<img src="/assets/logo.svg?width=40#hero" srcset="/assets/logo.svg?one=1#one 1x, /assets/logo.svg?two=2#two 2x" poster="/assets/poster.jpg"><a href="/application-route#anchor">Route</a>', 'nested/index.html');
$assert(is_string($rootLogo) && str_ends_with($rootLogo, '?width=40#hero') && str_contains($markupReferences, WordPressSitePlan::TOKEN_PREFIX) && str_contains($markupReferences, '?two=2#two') && str_contains($markupReferences, '/application-route#anchor') && null !== $canonicalizer->reference('../assets/logo.svg', 'nested/index.html') && null === $canonicalizer->reference('/application-route#anchor', 'nested/index.html') && null === $canonicalizer->reference('#local', 'nested/index.html') && null === $canonicalizer->reference('https://example.test/external', 'nested/index.html') && null === $canonicalizer->reference('//cdn.example.test/library.js', 'nested/index.html') && null === $canonicalizer->reference('data:image/svg+xml,svg', 'nested/index.html') && null === $canonicalizer->reference('blob:https://example.test/blob', 'nested/index.html') && null === $canonicalizer->reference('mailto:test@example.test', 'nested/index.html') && null === $canonicalizer->reference('tel:+15551212', 'nested/index.html') && null === $canonicalizer->reference('/assets%2flogo.svg', 'nested/index.html') && null === $canonicalizer->reference('/../assets/logo.svg', 'nested/index.html'), 'Canonical matching resolves root-relative and nested markup asset identities only, preserving browser routes, anchors, external schemes, encoded separators, and traversal references.');
$siteRootCanonicalizer = new AssetReferenceCanonicalizer(array(array('source_path' => 'website/js/main.js', 'token' => 'asset-0123456789abcdef'), array('source_path' => 'secret.svg', 'token' => 'asset-fedcba9876543210')), 'website');
$assert(WordPressSitePlan::TOKEN_PREFIX . 'asset-0123456789abcdef}}' === $siteRootCanonicalizer->reference('/nested/../js/main.js', 'website/index.html') && null === $siteRootCanonicalizer->reference('/../secret.svg', 'website/index.html'), 'Site-root normalization retains in-root references while rejecting traversal to artifact siblings.');
$videoCanonicalizer = new AssetReferenceCanonicalizer(array(array('source_path' => 'website/_videos/v1/hero.mp4', 'token' => 'asset-0123456789abcdef')), 'website');
$escapedVideoBlock = '<!-- wp:video {"src":"\\/_videos\\/v1\\/hero.mp4","autoplay":true} --><figure class="wp-block-video"><video src="/_videos/v1/hero.mp4" autoplay="autoplay"></video></figure><!-- /wp:video -->';
$canonicalVideoBlock = $videoCanonicalizer->content($escapedVideoBlock, 'website/index.html');
$assert(2 === substr_count($canonicalVideoBlock, WordPressSitePlan::TOKEN_PREFIX . 'asset-0123456789abcdef}}') && ! str_contains($canonicalVideoBlock, '\\/_videos\\/v1\\/hero.mp4'), 'Escaped root-relative URLs in native block JSON and save markup resolve through the same site-root asset token.');
$companionCanonicalizer = new AssetReferenceCanonicalizer(array(array('source_path' => 'website/uploads/logo.png', 'token' => 'asset-0123456789abcdef')), 'website');
$escapedCompanionBlock = '<!-- wp:blocks-engine/responsive-layout ' . json_encode(array('content' => '<picture><source srcset="/uploads/logo.png 1x, /uploads/logo.png?retina=1 2x"><img src="/uploads/logo.png" style="background-image:url(/uploads/logo.png)"></picture>')) . ' /-->';
$canonicalCompanionBlock = $companionCanonicalizer->content($escapedCompanionBlock, 'website/index.html');
$assert(4 === substr_count($canonicalCompanionBlock, WordPressSitePlan::TOKEN_PREFIX . 'asset-0123456789abcdef}}') && !str_contains($canonicalCompanionBlock, '\\/uploads\\/logo.png'), 'Default JSON slash escaping does not hide companion HTML assets from canonicalization.');
// Mirrored HTML must retain non-asset attributes in both JSON quote transports.
$mirroredHtml = '<picture><source data-srcset="/uploads/logo.png 1x" srcset="/uploads/logo.png 1x"><img data-src="/uploads/logo.png" src="/uploads/logo.png" data-poster="/uploads/logo.png" poster="/uploads/logo.png" data-style="background:url(/uploads/logo.png)" style="background:url(/uploads/logo.png)"><a data-href="/uploads/logo.png" href="/uploads/logo.png"></a></picture>';
foreach (array(0, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS | JSON_UNESCAPED_SLASHES) as $jsonFlags) {
    $mirroredBlock = '<!-- wp:custom/accessible-link ' . json_encode(array('content' => $mirroredHtml), $jsonFlags) . ' -->' . $mirroredHtml . '<!-- /wp:custom/accessible-link -->';
    $canonicalMirror = $companionCanonicalizer->content($mirroredBlock, 'website/index.html');
    preg_match('~^<!-- wp:custom/accessible-link (.*?) -->(.*)<!-- /wp:custom/accessible-link -->$~s', $canonicalMirror, $mirrorParts);
    $mirrorAttributes = json_decode($mirrorParts[1], true);
    $expectedMirror = str_replace(array(' srcset="/uploads/logo.png', ' src="/uploads/logo.png', ' poster="/uploads/logo.png', ' style="background:url(/uploads/logo.png)', ' href="/uploads/logo.png'), array(' srcset="' . WordPressSitePlan::TOKEN_PREFIX . 'asset-0123456789abcdef}}', ' src="' . WordPressSitePlan::TOKEN_PREFIX . 'asset-0123456789abcdef}}', ' poster="' . WordPressSitePlan::TOKEN_PREFIX . 'asset-0123456789abcdef}}', ' style="background:url(' . WordPressSitePlan::TOKEN_PREFIX . 'asset-0123456789abcdef}})', ' href="' . WordPressSitePlan::TOKEN_PREFIX . 'asset-0123456789abcdef}}'), $mirroredHtml);
    $assert($expectedMirror === $mirrorParts[2] && $expectedMirror === $mirrorAttributes['content'], 'Mirrored block HTML canonicalizes exact asset attributes identically while preserving data-* attributes across JSON quote transports.');
}
$unicodeCanonicalizer = new AssetReferenceCanonicalizer(array(array('source_path' => 'assets/JOHN-OATES-‘ARKANSAS.jpg', 'token' => 'asset-0123456789abcdef')));
$assert(WordPressSitePlan::TOKEN_PREFIX . 'asset-0123456789abcdef}}' === $unicodeCanonicalizer->reference('../assets/JOHN-OATES-%E2%80%98ARKANSAS.jpg', 'pages/home.html'), 'Canonical matching resolves percent-encoded Unicode references to declared artifact paths.');
$authorLayoutReference = array('source_path' => 'assets/materialized-svg/logo.svg', 'target_path' => 'assets/materialized-svg/logo.svg', 'token' => 'materialized-svg');
$authorLayoutCanonicalizer = new \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetReferenceCanonicalizer(array($authorLayoutReference));
$authorLayoutImage = '<!-- wp:blocks-engine/author-layout {"content":"<img src=\\u0022assets/materialized-svg/logo.svg\\u0022 srcset=\\u0022assets/materialized-svg/logo.svg 1x, assets/materialized-svg/logo.svg?retina=1 2x, https://cdn.example.test/logo.svg 3x\\u0022>","contentMode":"rich-text","tagName":"a","url":"/"} --><a href="/" class="wp-block-blocks-engine-author-layout logo"><img src="assets/materialized-svg/logo.svg"></a><!-- /wp:blocks-engine/author-layout -->';
$resolvedAuthorLayoutImage = WordPressSitePlanResolver::resolvePayload($authorLayoutCanonicalizer->content($authorLayoutImage, 'index.html'), WordPressSitePlanResolver::references(array($authorLayoutReference), 'https://example.test/wp-content/themes/root'));
$resolvedMaterializedImage = 'https://example.test/wp-content/themes/root/assets/materialized-svg/logo.svg';
$assert(4 === substr_count($resolvedAuthorLayoutImage, $resolvedMaterializedImage) && str_contains($resolvedAuthorLayoutImage, $resolvedMaterializedImage . '?retina=1 2x') && str_contains($resolvedAuthorLayoutImage, 'https://cdn.example.test/logo.svg 3x') && str_contains($resolvedAuthorLayoutImage, 'href="/"') && !str_contains($resolvedAuthorLayoutImage, 'src=\\u0022assets/materialized-svg/logo.svg\\u0022') && !str_contains($resolvedAuthorLayoutImage, 'srcset=\\u0022assets/materialized-svg/logo.svg'), 'Author-layout RichText image attributes and saved markup resolve materialized srcset candidates and preserve descriptors, non-asset candidates, and authored links.');
$inertEscapedMarkup = '<!-- wp:html {"content":"<img src=\\u0022https://cdn.example.test/external.svg\\u0022>"} -->' . str_repeat('x', 1024 * 1024) . '<!-- /wp:html -->';
$assert($inertEscapedMarkup === $authorLayoutCanonicalizer->content($inertEscapedMarkup, 'index.html'), 'Large escaped markup without declared asset references remains byte-identical.');
$throws(static fn() => new \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetReferenceCanonicalizer(array(array('source_path' => 'assets/logo.svg', 'token' => 'asset-0000000000000000'), array('source_path' => 'assets\\logo.svg', 'token' => 'asset-1111111111111111'))), 'Canonical asset source identities reject normalized-separator collisions.');

$resolver = new WordPressSitePlanResolver();
$resolved = $resolver->resolve($plan, array('theme_uri' => 'https://example.test/wp-content/themes/site'));
$resolvedAgain = $resolver->resolve($plan, array('theme_uri' => 'https://example.test/wp-content/themes/site/'));
$assert($resolved === $resolvedAgain, 'Resolution is deterministic after theme URI normalization.');
WordPressSitePlan::assertValid($resolved);
$assert(true, 'A resolved plan with query and fragment token replacements remains publicly valid with refreshed write hashes.');
$assert('blocks-engine/wordpress-site-plan-resolution/v1' === ($resolved['resolution']['schema'] ?? null) && is_string($resolved['writes'][0]['canonical_payload'] ?? null), 'Resolver emits a schema-tagged projection with canonical write provenance.');
$binaryWrite = array_values(array_filter($resolved['writes'], static fn(array $write): bool => 'base64' === $write['payload']['encoding']))[0] ?? null;
$assert(is_array($binaryWrite) && ($binaryWrite['payload_hash'] ?? null) === hash('sha256', $binaryWrite['payload']['data']), 'Resolution leaves binary writes untouched with their original valid payload hashes.');
$about = (string) $resolved['pages'][0]['resolved_block_markup'];
$assert(str_contains($about, 'https://example.test/wp-content/themes/site/assets/assets/logo.svg'), 'Nested page markup resolves declared assets to the explicit theme URI.');
$resolvedWrites = $writeMap($resolved['writes']);
$assert(str_contains((string) $resolvedWrites['assets/assets/site.css']['payload']['data'], 'logo.svg') && !str_contains((string) $resolvedWrites['assets/assets/site.css']['payload']['data'], 'https://example.test'), 'Stylesheet references resolve through the same declared token as portable paths.');
$resolvedPages = array(); foreach ($resolved['pages'] as $page) $resolvedPages[$page['source_path']] = $page;
$assert('https://example.test/wp-content/themes/site/assets/assets/site.css' === ($resolvedPages['index.html']['document_metadata']['links'][0]['resolved_url'] ?? null) && 'https://example.test/wp-content/themes/site/assets/assets/async.js' === ($resolvedPages['index.html']['document_metadata']['scripts'][0]['resolved_url'] ?? null) && 'https://cdn.example.test/external.js' === ($resolvedPages['nested/about.html']['document_metadata']['scripts'][0]['url'] ?? null), 'Resolver resolves local document metadata references only through declared writes and preserves external URLs.');
$assert(!array_key_exists('resolved_url', $resolvedPages['nested/about.html']['document_metadata']['scripts'][0]), 'External metadata URLs remain canonical and do not gain a resolved alias.');

// A downstream consumer needs only this public plan and its own receipt to project a stable report.
$receipt = array('writes' => array_map(static fn(array $write): array => array('target_path' => $write['target_path'], 'status' => 'written'), $resolved['writes']), 'pages' => array_map(static fn(array $page): array => array('reconciliation_identity' => $page['reconciliation_identity'], 'status' => 'written'), $resolved['pages']));
$projection = ResolvedPlanProjection::fromPlanAndReceipt($resolved, $receipt);
$assert('Home title' === ($projection['documents'][0]['title'] ?? null) && count($resolved['pages']) === ($projection['reporting']['metrics']['source_document_count'] ?? null) && count($resolved['writes']) === $projection['write_count'], 'An independent consumer derives route-complete document/report content from only the resolved plan and synthetic receipt.');
$missingReceiptPage = $receipt; array_pop($missingReceiptPage['pages']);
$throws(static fn() => ResolvedPlanProjection::fromPlanAndReceipt($resolved, $missingReceiptPage), 'Independent projection rejects receipts that omit resolved pages.');
$extraReceiptWrite = $receipt; $extraReceiptWrite['writes'][] = array('target_path' => 'outside-plan.json', 'status' => 'written');
$throws(static fn() => ResolvedPlanProjection::fromPlanAndReceipt($resolved, $extraReceiptWrite), 'Independent projection rejects receipts that add undeclared writes.');

$destination = sys_get_temp_dir() . '/blocks-engine-site-plan-' . bin2hex(random_bytes(6));
foreach ($resolved['writes'] as $write) {
    $path = $destination . '/' . $write['target_path'];
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0777, true);
    file_put_contents($path, 'base64' === $write['payload']['encoding'] ? base64_decode($write['payload']['data'], true) : $write['payload']['data']);
}
foreach (array('style.css', 'theme.json', 'functions.php', 'templates/index.html', 'templates/page.html', 'parts/header.html', 'parts/footer.html', 'parts/sidebar.html', 'assets/assets/site.css', 'assets/assets/async.js', 'assets/assets/module.js', 'assets/assets/logo.svg', 'assets/assets/font.woff2') as $required) $assert(is_file($destination . '/' . $required), "Materialization writes {$required}.");
$assert(false === str_contains((string) file_get_contents($destination . '/assets/assets/site.css'), WordPressSitePlan::TOKEN_PREFIX), 'Materialized assets contain no unresolved resolver tokens.');
$runtime = array('pages' => array(), 'front_page' => null);
foreach ($resolved['pages'] as $page) $runtime['pages'][$page['reconciliation_identity']] = $page;
foreach ($resolved['operations'] as $operation) if ('site_reading' === $operation['kind']) $runtime['front_page'] = $runtime['pages'][$operation['front_page_reconciliation_identity']] ?? null;
$assert('index.html' === ($runtime['front_page']['source_path'] ?? null), 'Operations apply verbatim to the deterministic runtime harness.');

$throws(static fn() => $resolver->resolve($plan, array()), 'Resolution rejects missing destination context.');
$throws(static fn() => $resolver->resolve($plan, array('theme_uri' => '/themes/site')), 'Resolution rejects relative destination context.');
$throws(static fn() => $resolver->resolve($plan, array('theme_uri' => 'https://example.test/theme', 'require_proven_dynamic_client_assets' => true)), 'Materializers can reject unproven dynamic client assets.');
$assert($resolver->resolve($noScripts['source_reports']['wordpress_site_plan'], array('theme_uri' => 'https://example.test/theme', 'require_proven_dynamic_client_assets' => true))['resolution']['theme_uri'] === 'https://example.test/theme', 'Materializers accept a plan whose static client asset semantics are proven.');
$assert($resolver->resolve($staticPlan, array('theme_uri' => 'https://example.test/theme', 'require_proven_dynamic_client_assets' => true))['resolution']['theme_uri'] === 'https://example.test/theme', 'Resolver accepts a supported static script plan when proof is required.');
$throws(static fn() => $resolver->resolve($dynamicPlan, array('theme_uri' => 'https://example.test/theme', 'require_proven_dynamic_client_assets' => true)), 'Resolver rejects genuinely unproven dynamic script references.');
$throws(static fn() => $resolver->resolve($externalPlan, array('theme_uri' => 'https://example.test/theme', 'require_proven_dynamic_client_assets' => true)), 'Resolver rejects external script plans whose contents cannot be proven.');
foreach (array('https://example.test/theme?x=1', 'https://example.test/theme#x', 'https://user@example.test/theme', 'ftp://example.test/theme', 'https:///theme', 'https://example.test/a/../theme', "https://example.test/theme\n") as $uri) $throws(static fn() => $resolver->resolve($plan, array('theme_uri' => $uri)), 'Resolution rejects ambiguous runtime context.');
$undeclared = $plan; $undeclared['pages'][0]['canonical_block_markup'] .= '{{wordpress-site-plan:asset:asset-0000000000000000}}';
$throws(static fn() => WordPressSitePlan::assertValid($undeclared), 'Validation rejects undeclared tokens.');
$traversal = $plan; $traversal['writes'][0]['target_path'] = '../escape.css';
$throws(static fn() => WordPressSitePlan::assertValid($traversal), 'Validation rejects traversal writes.');
$collision = $plan; $collision['writes'][1]['target_path'] = $collision['writes'][0]['target_path'];
$throws(static fn() => WordPressSitePlan::assertValid($collision), 'Validation rejects colliding writes.');
$caseCollision = $plan; $caseCollision['writes'][1]['target_path'] = 'STYLE.css';
$throws(static fn() => WordPressSitePlan::assertValid($caseCollision), 'Validation rejects case-folded collisions.');
$invalidScaffold = $plan; $invalidScaffold['writes'][0]['kind'] = 'theme_asset';
$throws(static fn() => WordPressSitePlan::assertValid($invalidScaffold), 'Validation rejects malformed scaffold writes.');
$missingCreate = $plan; array_shift($missingCreate['operations']); foreach ($missingCreate['operations'] as $order => &$operation) $operation['order'] = $order; unset($operation);
$throws(static fn() => WordPressSitePlan::assertValid($missingCreate), 'Validation rejects plans that omit a declared page creation operation.');
$unresolvedLocal = $plan; $unresolvedLocal['pages'][0]['canonical_block_markup'] .= '<img src="images/missing.svg">'; $unresolvedLocal['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($unresolvedLocal['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($unresolvedLocal), 'Validation rejects unresolved local browser references.');
$jsonDataWritePlan = static function (string $href): array { $states = json_encode(array('snapshots' => array(array('html' => '<nav><a data-part="menu-item-link" href="' . $href . '">About</a></nav>'))), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); return (new WordPressSitePlanResolver())->resolve((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><h1>Home</h1></main>', 'data/menu-states.json' => $states)))->toArray()['source_reports']['wordpress_site_plan'], array('theme_uri' => 'https://example.test/wp-content/themes/site')); };
$assert(true === (static function () use ($jsonDataWritePlan): bool { WordPressSitePlan::assertValid($jsonDataWritePlan('https://source.example.test/my-site#about')); return true; })(), 'A JSON data write is validated as JSON, so an absolute URL inside JSON-escaped captured markup is not misread as a local reference.');
$jsonDataWriteDiagnostics = array_values(array_filter($jsonDataWritePlan('images/missing.svg')['diagnostics'], static fn(array $diagnostic): bool => 'wordpress_site_plan_unresolved_script_reference' === ($diagnostic['code'] ?? null)));
$assert(1 === count($jsonDataWriteDiagnostics) && 'warning' === ($jsonDataWriteDiagnostics[0]['severity'] ?? null) && 'images/missing.svg' === ($jsonDataWriteDiagnostics[0]['value'] ?? null) && 'data/menu-states.json' === ($jsonDataWriteDiagnostics[0]['source_path'] ?? null), 'Markup carried inside a JSON data write reports a genuinely unresolved local reference as a warning with its decoded value; the data file is published verbatim and the site still imports.');
$headStyleQuoteResult = static fn(string $url, bool $withImage = true): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><title>Home</title><style id="hero-background">.hero{background-image:url(\'' . $url . '\')}</style></head><body><main><h1>Home</h1><div class="hero">Welcome</div></main></body></html>') + ($withImage ? array('images/hero.svg' => '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8"/></svg>') : array())))->toArray();
$headStyleQuote = $headStyleQuoteResult('images/hero.svg');
$headStyleQuoteBootstrap = (string) ($writeMap($headStyleQuote['source_reports']['wordpress_site_plan']['writes'] ?? array())['functions.php']['payload']['data'] ?? '');
$headStyleQuoteWrite = array_values(array_filter($headStyleQuote['source_reports']['wordpress_site_plan']['writes'] ?? array(), static fn(array $write): bool => str_starts_with($write['target_path'], 'assets/inline/') && str_contains((string) ($write['payload']['data'] ?? ''), '.hero{')))[0] ?? array();
$headStyleQuoteCss = (string) ($headStyleQuoteWrite['payload']['data'] ?? '');
$assert(!isset($headStyleQuote['source_reports']['wordpress_site_plan_diagnostics']) && str_contains($headStyleQuoteCss, "url('" . WordPressSitePlan::TOKEN_PREFIX) && !str_contains($headStyleQuoteBootstrap, '.hero{') && str_contains($headStyleQuoteBootstrap, "'" . ($headStyleQuoteWrite['target_path'] ?? '') . "'"), 'A head style with a single-quoted local url() compiles; its written stylesheet carries the token and functions.php only enqueues it: ' . json_encode($headStyleQuote['source_reports']['wordpress_site_plan_diagnostics'] ?? null));
$assert(true === (static function () use ($headStyleQuote): bool { WordPressSitePlan::assertValid((new WordPressSitePlanResolver())->resolve($headStyleQuote['source_reports']['wordpress_site_plan'], array('theme_uri' => 'https://example.test/wp-content/themes/site'))); return true; })(), 'A PHP write is validated with its var_export() escapes undone, so an escaped quote around a head style token is not misread as a local reference.');
$headStyleMissing = array_values(array_filter($headStyleQuoteResult('images/missing.svg', false)['source_reports']['wordpress_site_plan']['diagnostics'] ?? array(), static fn(array $row): bool => 'wordpress_site_plan_missing_local_media' === ($row['code'] ?? null)))[0] ?? array();
$assert('inline/' . hash('sha256', "style\0\0.hero{background-image:url('images/missing.svg')}") . '.css' === ($headStyleMissing['source_path'] ?? null) && 'images/missing.svg' === ($headStyleMissing['value'] ?? null), 'A head style with a missing local image is reported against its written stylesheet, not functions.php: ' . json_encode($headStyleMissing));
$unresolvedLocalDiagnostic = $validationFailure(static fn() => WordPressSitePlan::assertValid($unresolvedLocal))->diagnostic();
$assert('index.html' === ($unresolvedLocalDiagnostic['source_path'] ?? null) && 'page' === ($unresolvedLocalDiagnostic['document_kind'] ?? null) && 'src' === ($unresolvedLocalDiagnostic['fields']['attribute'] ?? null) && 'images/missing.svg' === ($unresolvedLocalDiagnostic['fields']['value'] ?? null), 'Unresolved browser references expose bounded source, context, attribute, and value diagnostics.');
$duplicateLocalFirst = $plan; $duplicateLocalFirst['pages'][0]['canonical_block_markup'] .= '<img src="images/missing.svg" src="https://cdn.example.test/logo.svg">'; $duplicateLocalFirst['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($duplicateLocalFirst['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($duplicateLocalFirst), 'Validation honors the first duplicate browser attribute value.');
$duplicateExternalFirst = $plan; $duplicateExternalFirst['pages'][0]['canonical_block_markup'] .= '<img src="https://cdn.example.test/logo.svg" src="images/missing.svg">'; $duplicateExternalFirst['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($duplicateExternalFirst['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($duplicateExternalFirst); $assert(true, 'Validation ignores later duplicate browser attribute values.');
$formAction = $plan; $formAction['pages'][0]['canonical_block_markup'] .= '<form action="back"><button>Back</button></form>'; $formAction['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($formAction['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($formAction), 'Validation rejects unresolved local form action references.');
$customAction = $plan; $customAction['pages'][0]['canonical_block_markup'] .= '<fb:like action="like"></fb:like>'; $customAction['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($customAction['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($customAction); $assert(true, 'Validation ignores non-URL action metadata on custom elements.');
$escapedRootReference = $plan; $escapedRootReference['pages'][0]['canonical_block_markup'] .= '<!-- wp:html {\u0022href\u0022:\u0022\/2\/post\/example.html\u0022} /-->'; $escapedRootReference['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($escapedRootReference['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($escapedRootReference); $assert(true, 'Fallback block-comment validation decodes escaped root-relative references.');
$escapedLocalReference = $plan; $escapedLocalReference['pages'][0]['canonical_block_markup'] .= '<!-- wp:html {\u0022href\u0022:\u0022images\/missing.svg\u0022} /-->'; $escapedLocalReference['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($escapedLocalReference['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($escapedLocalReference), 'Fallback block-comment validation rejects escaped unresolved local references.');
$semanticAction = $plan; $semanticAction['pages'][0]['canonical_block_markup'] .= '<div data-options="{&quot;action&quot;:&quot;message&quot;}"></div>'; $semanticAction['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($semanticAction['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($semanticAction); $assert(true, 'Validation does not classify semantic JSON action values as browser references.');
$embeddedIframe = $plan; $embeddedIframe['pages'][0]['canonical_block_markup'] .= '<div data-html="&lt;iframe src=&quot;https://www.youtube.com/embed/hs5KoEYi0R8?feature=oembed&quot;&gt;&lt;/iframe&gt;"></div>'; $embeddedIframe['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($embeddedIframe['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($embeddedIframe); $assert(true, 'Validation does not scan entity-escaped iframe attributes embedded in data-html.');
$srcdocMarkup = $plan; $srcdocMarkup['pages'][0]['canonical_block_markup'] .= '<iframe srcdoc="&lt;img src=&quot;images/missing.svg&quot;&gt;"></iframe>'; $srcdocMarkup['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($srcdocMarkup['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($srcdocMarkup); $assert(true, 'Validation does not scan markup embedded in srcdoc.');
$deceptiveAttribute = $plan; $deceptiveAttribute['pages'][0]['canonical_block_markup'] .= '<div data-options="src=images/missing.svg href=missing.html"></div>'; $deceptiveAttribute['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($deceptiveAttribute['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($deceptiveAttribute); $assert(true, 'Validation does not scan attribute-looking text inside another attribute value.');
$rawTextMarkup = $plan; $rawTextMarkup['pages'][0]['canonical_block_markup'] .= '<script>const markup = "<img src=images/missing.svg>";</script><textarea><img src=images/missing.svg></textarea><title><img src=images/missing.svg></title><xmp><img src=images/missing.svg></xmp><iframe><img src=images/missing.svg></iframe><noembed><img src=images/missing.svg></noembed><noframes><img src=images/missing.svg></noframes><plaintext><img src=images/missing.svg>'; $rawTextMarkup['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($rawTextMarkup['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($rawTextMarkup); $assert(true, 'Validation does not scan tag-like strings inside raw-text and RCDATA elements.');
$afterRawText = $plan; $afterRawText['pages'][0]['canonical_block_markup'] .= '<script>"<img src=images/missing.svg>"</script><img src="images/missing.svg">'; $afterRawText['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($afterRawText['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($afterRawText), 'Validation resumes scanning after a raw-text element closes.');
$rawTextCloseShapes = array('</script/>', '</script data-x>', '</ScRiPt / >'); foreach ($rawTextCloseShapes as $close) { $rawTextClose = $plan; $rawTextClose['pages'][0]['canonical_block_markup'] .= '<script>"<img src=images/missing.svg>"' . $close . '<img src="images/missing.svg">'; $rawTextClose['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($rawTextClose['pages'][0]['canonical_block_markup']); $throws(static fn() => WordPressSitePlan::assertValid($rawTextClose), 'Validation recognizes an appropriate raw-text end tag and resumes after its closing bracket.'); }
$rawTextPrefix = $plan; $rawTextPrefix['pages'][0]['canonical_block_markup'] .= '<script></scripture><img src="images/missing.svg"></script>'; $rawTextPrefix['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($rawTextPrefix['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($rawTextPrefix); $assert(true, 'Validation does not treat a raw-text end-tag prefix as an appropriate end tag.');
$eofStartTag = $plan; $eofStartTag['pages'][0]['canonical_block_markup'] .= '<img src=images/missing.svg'; $eofStartTag['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($eofStartTag['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($eofStartTag), 'Validation emits an unterminated start tag at EOF.');
$selfClosingRawText = $plan; $selfClosingRawText['pages'][0]['canonical_block_markup'] .= '<script/><img src="images/missing.svg">'; $selfClosingRawText['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($selfClosingRawText['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($selfClosingRawText); $assert(true, 'Validation ignores the self-closing flag on non-void raw-text elements.');
$selfClosingRawTextClose = $plan; $selfClosingRawTextClose['pages'][0]['canonical_block_markup'] .= '<script/><img src="images/missing.svg"></script><img src="images/missing.svg">'; $selfClosingRawTextClose['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($selfClosingRawTextClose['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($selfClosingRawTextClose), 'Validation resumes after an actual end tag for a self-closing raw-text start tag.');
$svgCdata = $plan; $svgCdata['pages'][0]['canonical_block_markup'] .= '<svg><![CDATA[<img src="images/missing.svg">]]></svg>'; $svgCdata['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($svgCdata['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($svgCdata); $assert(true, 'Validation does not scan tag-like character data inside SVG CDATA declarations.');
$declarationThenImage = $plan; $declarationThenImage['pages'][0]['canonical_block_markup'] .= '<!DOCTYPE svg PUBLIC "example>quoted"><img src="images/missing.svg">'; $declarationThenImage['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($declarationThenImage['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($declarationThenImage), 'Validation resumes after quote-aware markup declarations.');
$noscriptMarkup = $plan; $noscriptMarkup['pages'][0]['canonical_block_markup'] .= '<noscript><img src="images/missing.svg"></noscript>'; $noscriptMarkup['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($noscriptMarkup['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($noscriptMarkup); $assert(true, 'Validation treats noscript contents as opaque for scripting-enabled browser validation.');
$afterNoscript = $plan; $afterNoscript['pages'][0]['canonical_block_markup'] .= '<noscript><img src="images/missing.svg"></noscript><img src="images/missing.svg">'; $afterNoscript['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($afterNoscript['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($afterNoscript), 'Validation resumes scanning after noscript closes.');
$dataSvg = $plan; $dataSvg['pages'][0]['canonical_block_markup'] .= '<div style="background-image:url(data:image/svg+xml,%3Csvg%3E%3C/svg%3E)"></div>'; $dataSvg['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($dataSvg['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($dataSvg); $assert(true, 'Validation preserves complete data URLs instead of treating the payload after its comma as a local reference.');
$encodedQuotedDataSvg = $plan; $encodedQuotedDataSvg['pages'][0]['canonical_block_markup'] .= '<div style="background-image:url(&quot;data:image/svg+xml,%3Csvg%3E%3C/svg%3E&quot;)"></div>'; $encodedQuotedDataSvg['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($encodedQuotedDataSvg['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($encodedQuotedDataSvg); $assert(true, 'Validation preserves data URLs with HTML-encoded CSS quotes.');
$unresolvedSrcset = $plan; $unresolvedSrcset['pages'][0]['canonical_block_markup'] .= '<img srcset="/images/first.svg 1x, images/missing.svg 2x">'; $unresolvedSrcset['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($unresolvedSrcset['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($unresolvedSrcset), 'Validation still rejects unresolved members of comma-separated srcset references.');
$dataSrcset = $plan; $dataSrcset['pages'][0]['canonical_block_markup'] .= '<img srcset="data:image/svg+xml,%3Csvg%3E%3C/svg%3E 1x, https://cdn.example.test/logo.svg 2x">'; $dataSrcset['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($dataSrcset['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($dataSrcset); $assert(true, 'Validation preserves commas in data URL srcset candidates while validating external candidates.');
$inlineSvgPath = $plan; $inlineSvgPath['pages'][0]['canonical_block_markup'] .= '<svg viewBox="0 0 10 10"><path d="M0 0 v5 h5"></path></svg>'; $inlineSvgPath['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($inlineSvgPath['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($inlineSvgPath); $assert(true, 'Validation ignores inline SVG geometry data.');
$unresolvedSvgHref = $plan; $unresolvedSvgHref['pages'][0]['canonical_block_markup'] .= '<svg><use href="icons/sprite.svg#mark"></use><use href="#local-mark"></use></svg>'; $unresolvedSvgHref['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($unresolvedSvgHref['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($unresolvedSvgHref), 'Validation rejects unresolved SVG href values while preserving fragment semantics.');
$unresolvedRootSvgHref = $plan; $unresolvedRootSvgHref['pages'][0]['canonical_block_markup'] .= '<svg><use href="/missing.svg"></use></svg>'; $unresolvedRootSvgHref['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($unresolvedRootSvgHref['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($unresolvedRootSvgHref), 'Validation rejects unresolved root-relative SVG resource href values.');
$svgCanonicalizer = new AssetReferenceCanonicalizer($plan['reference_tokens']);
$declaredSvgSprite = $svgCanonicalizer->content('<svg><use href="/assets/logo.svg#mark"></use></svg>', 'index.html');
$declaredSvgSpritePlan = $plan; $declaredSvgSpritePlan['pages'][0]['canonical_block_markup'] .= $declaredSvgSprite; $declaredSvgSpritePlan['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($declaredSvgSpritePlan['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($declaredSvgSpritePlan); $assert(str_contains($declaredSvgSprite, WordPressSitePlan::TOKEN_PREFIX), 'Declared SVG sprite href values tokenize through the asset reference canonicalizer.');
$anchorRootRoute = $plan; $anchorRootRoute['pages'][0]['canonical_block_markup'] .= '<a href="/about">About</a>'; $anchorRootRoute['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($anchorRootRoute['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($anchorRootRoute); $assert(true, 'Anchor root-relative href values retain route semantics.');
$unresolvedJsonMedia = $plan; $unresolvedJsonMedia['pages'][0]['canonical_block_markup'] .= '<!-- wp:image {"url":"/images/missing.svg"} /-->'; $unresolvedJsonMedia['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($unresolvedJsonMedia['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($unresolvedJsonMedia), 'Validation rejects unresolved root-relative Gutenberg media URLs.');
foreach (array('["images/missing.svg"]', '{"0":"images/missing.svg"}', '[42]') as $invalidSequence) {
    $invalidGallerySequence = $plan;
    $invalidGallerySequence['pages'][0]['canonical_block_markup'] .= '<div data-blocks-engine-capture-gallery-sequence="' . htmlspecialchars($invalidSequence, ENT_QUOTES, 'UTF-8') . '"></div>';
    $invalidGallerySequence['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($invalidGallerySequence['pages'][0]['canonical_block_markup']);
    $throws(static fn() => WordPressSitePlan::assertValid($invalidGallerySequence), 'Validation rejects unresolved or malformed capture gallery sequence inputs.');
}
$unresolvedGalleryImage = $plan; $unresolvedGalleryImage['pages'][0]['canonical_block_markup'] .= '<!-- wp:gallery {"images":[{"url":"/images/missing.svg"}]} /-->'; $unresolvedGalleryImage['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($unresolvedGalleryImage['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($unresolvedGalleryImage), 'Validation recursively rejects unresolved nested Gutenberg gallery image URLs.');
$galleryCanonicalizer = new AssetReferenceCanonicalizer($plan['reference_tokens']);
$sequenceBlockMarkup = $galleryCanonicalizer->content('<!-- wp:custom/authored-carousel {"sourceIdentityAttributes":{"data-blocks-engine-capture-gallery-sequence":"[\\"assets/logo.svg\\"]"}} /-->', 'index.html');
$assert(str_contains($sequenceBlockMarkup, WordPressSitePlan::TOKEN_PREFIX) && !str_contains($sequenceBlockMarkup, 'assets/logo.svg'), 'Gallery sequence URLs in saved block attributes share the declared markup reference contract.');
$declaredGalleryMarkup = $galleryCanonicalizer->content('<!-- wp:gallery {"images":[{"url":"assets/logo.svg"}]} /-->', 'index.html');
$declaredNestedGallery = $plan; $declaredNestedGallery['pages'][0]['canonical_block_markup'] .= $declaredGalleryMarkup; $declaredNestedGallery['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($declaredNestedGallery['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($declaredNestedGallery); $assert(str_contains($declaredGalleryMarkup, WordPressSitePlan::TOKEN_PREFIX), 'Nested Gutenberg gallery image URLs tokenize through declared assets before validation.');
$serializedNavigationRoute = $plan; $serializedNavigationRoute['pages'][0]['canonical_block_markup'] .= '<!-- wp:navigation-link {"label":"About","url":"/about"} /-->'; $serializedNavigationRoute['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($serializedNavigationRoute['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($serializedNavigationRoute); $assert(true, 'Validation preserves serialized navigation route URLs.');
$nestedNavigationRoute = $plan; $nestedNavigationRoute['pages'][0]['canonical_block_markup'] .= '<!-- wp:navigation {"items":[{"url":"/about"}]} /-->'; $nestedNavigationRoute['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($nestedNavigationRoute['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($nestedNavigationRoute), 'Unknown navigation container URL fields fail closed without a route-owning core schema.');
$coreRouteBlocks = $plan; $coreRouteBlocks['pages'][0]['canonical_block_markup'] .= '<!-- wp:navigation-submenu {"url":"/about"} /--><!-- wp:button {"url":"/about"} /--><!-- wp:social-link {"url":"/about"} /-->'; $coreRouteBlocks['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($coreRouteBlocks['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($coreRouteBlocks); $assert(true, 'Core navigation submenu, button, and social-link schemas retain root-relative route URLs.');
$customMediaUrl = $plan; $customMediaUrl['pages'][0]['canonical_block_markup'] .= '<!-- wp:example/media {"url":"/images/missing.svg"} /-->'; $customMediaUrl['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($customMediaUrl['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($customMediaUrl), 'Custom media block URL attributes fail closed without an explicit core route schema.');
$svgFragment = $plan; $svgFragment['pages'][0]['canonical_block_markup'] .= '<svg><use href="#local-mark"></use></svg>'; $svgFragment['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($svgFragment['pages'][0]['canonical_block_markup']);
WordPressSitePlan::assertValid($svgFragment); $assert(true, 'Validation preserves SVG fragment href values.');
$unresolvedCss = $plan; $unresolvedCss['pages'][0]['canonical_block_markup'] .= '<div style="background-image: url(images/missing.svg)"></div>'; $unresolvedCss['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($unresolvedCss['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($unresolvedCss), 'Validation rejects unresolved CSS URLs in style attributes.');
$entityQuotedCanonicalizer = new AssetReferenceCanonicalizer($rootPlan['reference_tokens']);
$entityQuotedStyles = '<div style="background:url(&quot;/assets/logo.svg&quot;);mask:url(&#34;/assets/logo.svg&#34;);border:url(&apos;/assets/logo.svg&apos;);cursor:url(&#39;/assets/logo.svg&#39;)"></div>';
$entityQuotedCanonical = $entityQuotedCanonicalizer->content($entityQuotedStyles, 'nested/index.html');
$assert(4 === substr_count($entityQuotedCanonical, WordPressSitePlan::TOKEN_PREFIX) && str_contains($entityQuotedCanonical, '&quot;') && str_contains($entityQuotedCanonical, '&#34;') && str_contains($entityQuotedCanonical, '&apos;') && str_contains($entityQuotedCanonical, '&#39;'), 'Named and numeric HTML-entity single and double CSS URL quotes canonicalize without changing attribute serialization.');
$entityQuotedToken = $entityQuotedCanonicalizer->reference('/assets/logo.svg', 'nested/index.html');
$assert(is_string($entityQuotedToken) && str_contains((string) json_encode($rootPlan), 'background-image') && str_contains((string) json_encode($rootPlan), $entityQuotedToken), 'A packaged artifact plan canonicalizes an entity-quoted root-relative CSS URL through its declared asset.');
$entityQuotedNegativeStyles = '<div style="background:url(&quot;https://cdn.example.test/logo.svg&quot;);mask:url(&#34;data:image/svg+xml,svg&#34;);border:url(&apos;/assets/logo.svg);cursor:url(&#39;/../assets/logo.svg&#39;)"></div>';
$entityQuotedNegatives = $entityQuotedCanonicalizer->content($entityQuotedNegativeStyles, 'index.html');
$assert($entityQuotedNegativeStyles === $entityQuotedNegatives, 'Entity-quoted external, data, malformed, and traversal CSS URLs remain unchanged by canonicalization.');
$entityQuotedTraversal = $rootPlan; $entityQuotedTraversal['pages'][0]['canonical_block_markup'] .= '<div style="background:url(&quot;/../assets/logo.svg&quot;)"></div>'; $entityQuotedTraversal['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($entityQuotedTraversal['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($entityQuotedTraversal), 'Validation rejects entity-quoted traversal CSS URLs.');
$entityQuotedUndeclared = $rootPlan; $entityQuotedUndeclared['pages'][0]['canonical_block_markup'] .= '<div style="background:url(&quot;{{wordpress-site-plan:asset:asset-0000000000000000}}&quot;)"></div>'; $entityQuotedUndeclared['pages'][0]['content_hash'] = WordPressSitePlan::contentHash($entityQuotedUndeclared['pages'][0]['canonical_block_markup']);
$throws(static fn() => WordPressSitePlan::assertValid($entityQuotedUndeclared), 'Validation rejects undeclared tokens in entity-quoted CSS URLs.');
$invalidMetadata = $plan; $invalidMetadata['pages'][0]['document_metadata']['scripts'][0]['asset_reference'] = '{{wordpress-site-plan:asset:asset-0000000000000000}}';
$throws(static fn() => WordPressSitePlan::assertValid($invalidMetadata), 'Validation rejects undeclared document metadata references.');
$invalidLoad = $plan; $invalidLoad['pages'][0]['document_metadata']['scripts'][0]['load'] = 'later';
$throws(static fn() => WordPressSitePlan::assertValid($invalidLoad), 'Validation rejects invalid document script load semantics.');
$invalidOrder = $plan; $invalidOrder['pages'][0]['document_metadata']['links'][0]['order'] = 1;
$throws(static fn() => WordPressSitePlan::assertValid($invalidOrder), 'Validation rejects non-deterministic document metadata ordering.');
$invalidOrderDiagnostic = $validationFailure(static fn() => WordPressSitePlan::assertValid($invalidOrder))->diagnostic();
$assert('wordpress_site_plan_invalid_declaration' === ($invalidOrderDiagnostic['code'] ?? null) && 'index.html' === ($invalidOrderDiagnostic['source_path'] ?? null) && 'page' === ($invalidOrderDiagnostic['document_kind'] ?? null) && 'link' === ($invalidOrderDiagnostic['declaration_kind'] ?? null) && 0 === ($invalidOrderDiagnostic['declaration_index'] ?? null) && 'invalid_order' === ($invalidOrderDiagnostic['reason'] ?? null), 'Public validation preserves InvalidArgumentException compatibility while exposing exact invalid link ordering context.');
$invalidField = $plan; $invalidField['pages'][0]['document_metadata']['links'][0][str_repeat('k', 100)] = str_repeat('x', 1024); for ($field = 0; $field < 25; ++$field) $invalidField['pages'][0]['document_metadata']['links'][0]['unexpected-' . $field] = $field;
$invalidFieldDiagnostic = $validationFailure(static fn() => WordPressSitePlan::assertValid($invalidField))->diagnostic();
$invalidFields = $invalidFieldDiagnostic['fields'] ?? array(); $invalidFieldKeys = array_keys($invalidFields); $fieldLengths = true; foreach ($invalidFields as $key => $value) if (strlen((string) $key) > 64 || (is_string($value) && strlen($value) > 256)) $fieldLengths = false;
$assert('unsupported_field' === ($invalidFieldDiagnostic['reason'] ?? null) && count($invalidFields) === 20 && $invalidFieldKeys === array_values(array_unique($invalidFieldKeys)) && $invalidFieldKeys === (static function (array $keys): array { $sorted = $keys; sort($sorted, SORT_STRING); return $sorted; })($invalidFieldKeys) && $fieldLengths && is_int($invalidFieldDiagnostic['fields_truncated'] ?? null) && 0 < $invalidFieldDiagnostic['fields_truncated'], 'Unsupported declaration fields are deterministically bounded by count and key/value length.');
$invalidScript = $plan; $invalidScript['pages'][0]['document_metadata']['scripts'][0]['order'] = 1;
$invalidScriptDiagnostic = $validationFailure(static fn() => WordPressSitePlan::assertValid($invalidScript))->diagnostic();
$assert('script' === ($invalidScriptDiagnostic['declaration_kind'] ?? null) && 'invalid_order' === ($invalidScriptDiagnostic['reason'] ?? null) && 'index.html' === ($invalidScriptDiagnostic['source_path'] ?? null), 'Script declaration failures expose the same exact structured context.');
$invalidScriptLoading = $plan; $invalidScriptLoading['pages'][0]['document_metadata']['scripts'][0]['effective_loading'] = 'blocking';
$assert('invalid_loading_semantics' === ($validationFailure(static fn() => WordPressSitePlan::assertValid($invalidScriptLoading))->diagnostic()['reason'] ?? null), 'Invalid script loading semantics expose structured context.');
$invalidScriptSupersession = $plan; $invalidScriptSupersession['pages'][0]['document_metadata']['scripts'][0]['superseded_by'] = '#invalid';
$assert('invalid_supersession_metadata' === ($validationFailure(static fn() => WordPressSitePlan::assertValid($invalidScriptSupersession))->diagnostic()['reason'] ?? null), 'Invalid script supersession metadata exposes structured context.');
$invalidScriptToken = $plan; $invalidScriptToken['pages'][0]['document_metadata']['scripts'][0]['asset_reference'] = '{{wordpress-site-plan:asset:asset-0000000000000000}}';
$assert('undeclared_asset_token' === ($validationFailure(static fn() => WordPressSitePlan::assertValid($invalidScriptToken))->diagnostic()['reason'] ?? null), 'Undeclared script asset tokens expose structured context.');
$invalidMeta = $plan; $invalidMeta['pages'][0]['source_path'] = str_repeat('source/', 100) . 'index.html'; $invalidMetaIndex = count($invalidMeta['pages'][0]['document_metadata']['meta']); $invalidMeta['pages'][0]['document_metadata']['meta'][] = array('order' => $invalidMetaIndex, 'placement' => 'head', str_repeat('k', 100) => str_repeat('x', 1024)); $invalidMetaDiagnostic = $validationFailure(static fn() => WordPressSitePlan::assertValid($invalidMeta))->diagnostic();
$assert('meta' === ($invalidMetaDiagnostic['declaration_kind'] ?? null) && 'unsupported_field' === ($invalidMetaDiagnostic['reason'] ?? null) && 256 === strlen((string) ($invalidMetaDiagnostic['source_path'] ?? '')) && 64 === strlen((string) array_key_first($invalidMetaDiagnostic['fields'] ?? array())) && 256 === strlen((string) ($invalidMetaDiagnostic['fields'][str_repeat('k', 64)] ?? '')), 'Meta diagnostics bound source context and field key/value lengths.');
$localMetadataUrl = $plan; $localMetadataUrl['pages'][0]['document_metadata']['links'][0]['asset_reference'] = null; $localMetadataUrl['pages'][0]['document_metadata']['links'][0]['url'] = 'assets/site.css';
$throws(static fn() => WordPressSitePlan::assertValid($localMetadataUrl), 'Validation rejects local metadata URLs without canonical references.');
$invalidCompiledAsset = $first; $invalidCompiledAsset['source_reports']['compiled_site']['assets'][0]['target_path'] = 'C:\\theme\\site.css';
$throws(static fn() => (new WordPressSitePlan())->fromResult($invalidCompiledAsset), 'Projection rejects unsafe compiled asset targets.');
$invalidQuality = $plan; $invalidQuality['quality']['pass'] = false;
$throws(static fn() => WordPressSitePlan::assertValid($invalidQuality), 'Validation rejects contradictory quality predicates.');
$invalidWriteIdentity = $plan; $invalidWriteIdentity['writes'][0]['reconciliation_identity'] = str_repeat('0', 64);
$throws(static fn() => WordPressSitePlan::assertValid($invalidWriteIdentity), 'Validation rejects write identities that do not derive from source and destination.');
$tamperedPage = $plan; $tamperedPage['pages'][0]['canonical_block_markup'] .= 'changed';
$throws(static fn() => WordPressSitePlan::assertValid($tamperedPage), 'Validation rejects stale page content hashes.');
$tamperedPart = $plan; $tamperedPart['template_parts'][0]['content_hash'] = str_repeat('0', 64);
$throws(static fn() => WordPressSitePlan::assertValid($tamperedPart), 'Validation rejects stale template-part content hashes.');
$tamperedTemplate = $plan; $tamperedTemplate['templates'][0]['content_hash'] = str_repeat('0', 64);
$throws(static fn() => WordPressSitePlan::assertValid($tamperedTemplate), 'Validation rejects stale template content hashes.');
$tamperedAsset = $plan; $tamperedAsset['assets'][0]['content_hash'] = str_repeat('0', 64);
$throws(static fn() => WordPressSitePlan::assertValid($tamperedAsset), 'Validation rejects stale asset content hashes.');
$tamperedPayload = $plan; $tamperedPayload['writes'][0]['payload_hash'] = str_repeat('0', 64);
$throws(static fn() => WordPressSitePlan::assertValid($tamperedPayload), 'Validation rejects stale write payload hashes.');
$fabricatedResolution = $plan; $fabricatedResolution['resolution'] = array('schema' => 'blocks-engine/wordpress-site-plan-resolution/v1', 'theme_uri' => 'https://example.test/theme');
$throws(static fn() => WordPressSitePlan::assertValid($fabricatedResolution), 'Validation rejects a resolution field without a complete canonical projection.');
$extraResolution = $resolved; $extraResolution['resolution']['extra'] = true;
$throws(static fn() => WordPressSitePlan::assertValid($extraResolution), 'Validation rejects resolution contexts with extra fields.');
$wrongResolutionBase = $resolved; $wrongResolutionBase['resolution']['theme_uri'] = 'https://example.test/other-theme';
$throws(static fn() => WordPressSitePlan::assertValid($wrongResolutionBase), 'Validation rejects resolved payloads that do not match their declared theme URI.');
$changedResolvedTemplate = $resolved; $changedResolvedTemplate['writes'][array_search('templates/index.html', array_column($changedResolvedTemplate['writes'], 'target_path'), true)]['payload']['data'] .= 'changed'; $changedResolvedTemplate['writes'][array_search('templates/index.html', array_column($changedResolvedTemplate['writes'], 'target_path'), true)]['payload_hash'] = hash('sha256', $changedResolvedTemplate['writes'][array_search('templates/index.html', array_column($changedResolvedTemplate['writes'], 'target_path'), true)]['payload']['data']);
$throws(static fn() => WordPressSitePlan::assertValid($changedResolvedTemplate), 'Validation rejects changed resolved template payloads even when their mutable hash is recomputed.');
$staleResolvedToken = $resolved; $staleWriteIndex = array_search('assets/assets/site.css', array_column($staleResolvedToken['writes'], 'target_path'), true); $staleResolvedToken['writes'][$staleWriteIndex]['canonical_payload'] .= '{{wordpress-site-plan:asset:asset-0000000000000000}}'; $staleResolvedToken['writes'][$staleWriteIndex]['canonical_payload_hash'] = hash('sha256', $staleResolvedToken['writes'][$staleWriteIndex]['canonical_payload']);
$throws(static fn() => WordPressSitePlan::assertValid($staleResolvedToken), 'Validation rejects stale or undeclared tokens in a resolved write projection.');
$missingResolvedMetadata = $resolved; unset($missingResolvedMetadata['pages'][0]['document_metadata']['links'][0]['resolved_url']);
$throws(static fn() => WordPressSitePlan::assertValid($missingResolvedMetadata), 'Validation rejects missing resolved URLs for local metadata references.');
$tamperedResolvedMetadata = $resolved; $tamperedResolvedMetadata['pages'][0]['document_metadata']['scripts'][0]['resolved_url'] = 'https://example.test/tampered.js';
$throws(static fn() => WordPressSitePlan::assertValid($tamperedResolvedMetadata), 'Validation rejects arbitrary or stale resolved metadata URLs.');
$externalResolvedAlias = $resolved; $externalResolvedAlias['pages'][1]['document_metadata']['scripts'][0]['resolved_url'] = 'https://example.test/rewritten.js';
$throws(static fn() => WordPressSitePlan::assertValid($externalResolvedAlias), 'Validation rejects resolved aliases on external metadata URLs.');
$throws(static fn() => $resolver->resolve($resolved, array('theme_uri' => 'https://example.test/theme')), 'Resolver rejects attempts to resolve an already-resolved projection.');
$tamperedDeclaration = $declaredPlan; $tamperedDeclaration['runtime_declarations'][0]['payload']['entities'][] = array('id' => 'tampered');
$throws(static fn() => WordPressSitePlan::assertValid($tamperedDeclaration), 'Public validation rejects tampered runtime declaration payload hashes.');
$invalidDeclarationAlias = $declaredPlan; $invalidDeclarationAlias['runtime_declarations'][0]['capability'] = 'extra';
$throws(static fn() => WordPressSitePlan::assertValid($invalidDeclarationAlias), 'Public validation rejects contradictory runtime declaration aliases.');
$invalidDeclarationProvenance = $declaredPlan; $invalidDeclarationProvenance['runtime_declarations'][0]['source_path'] = '../unsafe.json';
$throws(static fn() => WordPressSitePlan::assertValid($invalidDeclarationProvenance), 'Public validation rejects unsafe runtime declaration provenance.');
$publicOverLimitProvenance = $declaredPlan; $publicOverLimitProvenance['runtime_declarations'][0]['provenance'] = array('source_path' => 'data/records.json', 'note' => str_repeat('x', RuntimeDeclarations::MAX_PROVENANCE_SCALAR_BYTES + 1));
$throws(static fn() => WordPressSitePlan::assertValid($publicOverLimitProvenance), 'Public validation rejects over-limit runtime declaration provenance before canonical hashing.');
$publicOverByteProvenance = $declaredPlan; $publicOverByteProvenance['runtime_declarations'][0]['provenance'] = $overByteProvenance;
$throws(static fn() => WordPressSitePlan::assertValid($publicOverByteProvenance), 'Public validation rejects runtime declaration provenance over the canonical JSON byte limit.');
$noncanonicalProvenance = $declaredPlan; $noncanonicalProvenance['runtime_declarations'][0]['provenance'] = array('source_path' => 'data/records.json', 'z' => 'last', 'a' => 'first'); $mutableDeclaration = $noncanonicalProvenance['runtime_declarations'][0]; unset($mutableDeclaration['reconciliation_identity'], $mutableDeclaration['payload_hash'], $mutableDeclaration['content_hash']); $noncanonicalProvenance['runtime_declarations'][0]['content_hash'] = RuntimeDeclarations::hash($mutableDeclaration);
$throws(static fn() => WordPressSitePlan::assertValid($noncanonicalProvenance), 'Public validation rejects noncanonical runtime declaration provenance ordering even with a recomputed hash.');
$aggregateBoundary = array(); for ($index = 0; $index < 2; ++$index) $aggregateBoundary[] = array('kind' => 'dependency', 'capability' => 'aggregate-' . $index, 'source_path' => 'runtime/aggregate-' . $index . '.json', 'provenance' => array('note' => ''));
$aggregateBase = RuntimeDeclarations::normalizeList($aggregateBoundary); $aggregateBaseBytes = 0; foreach ($aggregateBase as $declaration) { unset($declaration['payload_hash'], $declaration['content_hash']); $aggregateBaseBytes += strlen(RuntimeDeclarations::canonicalJson($declaration)); }
$aggregateRemaining = RuntimeDeclarations::MAX_TOTAL_DECLARATION_BYTES - $aggregateBaseBytes; foreach ($aggregateBoundary as $index => &$declaration) $declaration['provenance']['note'] = str_repeat('x', intdiv($aggregateRemaining, count($aggregateBoundary)) + ($index < $aggregateRemaining % count($aggregateBoundary) ? 1 : 0)); unset($declaration);
$aggregateAccepted = RuntimeDeclarations::normalizeList($aggregateBoundary); $aggregateAcceptedBytes = 0; foreach ($aggregateAccepted as $declaration) { unset($declaration['payload_hash'], $declaration['content_hash']); $aggregateAcceptedBytes += strlen(RuntimeDeclarations::canonicalJson($declaration)); }
$assert(RuntimeDeclarations::MAX_TOTAL_DECLARATION_BYTES === $aggregateAcceptedBytes, 'Runtime declarations accept the exact aggregate canonical byte boundary.');
$aggregateOverflow = array(); for ($index = 0; $index < 21; ++$index) $aggregateOverflow[] = array('kind' => 'dependency', 'capability' => 'payload-' . $index, 'source_path' => 'runtime/payload-' . $index . '.json', 'payload' => array('schema' => 'generic/dependency/v1', 'value' => str_repeat('x', 250000)));
$throws(static fn() => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'runtime_declarations' => $aggregateOverflow, 'files' => array('index.html' => '<main>Aggregate</main>'))), 'Compiler intake rejects many individually valid declarations that exceed the aggregate canonical budget before source hashing.');
$aggregatePublicBypass = $declaredPlan; $aggregatePublicBypass['runtime_declarations'] = $aggregateOverflow;
$throws(static fn() => WordPressSitePlan::assertValid($aggregatePublicBypass), 'Public plan validation applies the same aggregate canonical declaration budget.');
$invalidDeclarationSchema = $declaredPlan; $invalidDeclarationSchema['runtime_declarations'][0]['payload']['schema'] = ' ';
$throws(static fn() => WordPressSitePlan::assertValid($invalidDeclarationSchema), 'Public validation rejects blank runtime declaration schemas.');

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($destination, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
rmdir($destination);
// An image nothing references is not written once script references are proven.
$unreferencedPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', true);
$unreferencedFiles = static fn(string $head, string $body): array => array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><link rel="icon" href="icon.png"><link rel="stylesheet" href="site.css">' . $head . '</head><body><main><h1 class="lede">Assets</h1></main>' . $body . '</body></html>', 'site.css' => '.lede{background:url(painted.png)}', 'icon.png' => $unreferencedPng, 'painted.png' => $unreferencedPng . 'p', 'orphan.png' => $unreferencedPng . 'o'));
foreach (array(
    'proven script references' => array('', '', array('icon.png' => 'theme', 'painted.png' => 'theme', 'orphan.png' => 'none')),
    'unproven script references' => array('<script src="https://cdn.example.test/conflict.js" type="module" nomodule></script>', '<script>window.inline = true;</script>', array('icon.png' => 'theme', 'painted.png' => 'theme', 'orphan.png' => 'theme')),
) as $case => [$head, $body, $expected]) {
    $unreferencedPlan = (new ArtifactCompiler())->compile($unreferencedFiles($head, $body))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
    $unreferencedWrites = $writeMap($unreferencedPlan['writes'] ?? array());
    foreach ($expected as $source => $destination) {
        $asset = current(array_filter($unreferencedPlan['assets'] ?? array(), static fn(array $asset): bool => $asset['source_path'] === $source));
        $assert(is_array($asset) && $destination === ($asset['destination'] ?? null) && ('none' !== $destination) === isset($unreferencedWrites[$asset['target_path']]), "With $case, $source is planned to $destination and written only when referenced.");
    }
    WordPressSitePlan::assertValid($unreferencedPlan);
}

fwrite(STDOUT, "wordpress-site-plan contract passed\n");
