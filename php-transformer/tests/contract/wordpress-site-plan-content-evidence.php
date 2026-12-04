<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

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

fwrite(STDOUT, "wordpress-site-plan-content-evidence contract passed\n");
