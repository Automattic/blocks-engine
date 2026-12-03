<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

$entities = static function (array $plan): array {
    $out = array();
    foreach ($plan['runtime_declarations'] as $declaration) foreach ($declaration['payload']['entities'] ?? array() as $entity) $out[] = $entity;
    return $out;
};
$page = static fn (string $title, string $footer): string => '<!doctype html><html><head><style>[data-slot=signup]{display:grid;gap:8px}</style></head><body>'
    . '<header><nav><a href="index.html">Home</a><a href="about.html">About</a><a href="team.html">Team</a></nav></header>'
    . '<main><h1>' . $title . '</h1><p>Body for ' . $title . '</p></main>' . $footer . '</body></html>';
$signup = '<footer id="site-foot"><img src="logo.png" alt="Studio mark" width="40" height="40"><p>Keep in touch</p><form method="post" class="newsletter" data-slot="signup"><label for="email">Email</label><input id="email" type="email" name="email" required><button type="submit">Join</button></form><p>© Studio</p></footer>';
$logo = array('path' => 'logo.png', 'kind' => 'image', 'mime_type' => 'image/png', 'content_base64' => base64_encode("\x89PNG\r\n\x1a\n"));
$compile = static fn (array $files): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files + array('logo.png' => $logo)))->toWordPressSitePlanView()['wordpress_site_plan'];

// The same footer, newsletter form included, on every page: one shared part
// that owns one form entity, bound to the part rather than to any page.
$plan = $compile(array('index.html' => $page('Home', $signup), 'about.html' => $page('About', $signup), 'team.html' => $page('Team', $signup)));
$footer = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'footer' === ($part['area'] ?? null)))[0] ?? null;
$assert(is_array($footer) && 'shared_shell' === ($footer['placement']['kind'] ?? null), 'A footer containing the same form on every page extracts as one shared part: ' . json_encode(array_column($plan['diagnostics'], 'code')));
$forms = array_values(array_filter($entities($plan), static fn (array $entity): bool => 'form' === ($entity['bindings'][0]['role'] ?? null)));
$assert(1 === count($forms), 'The shared footer carries one form entity, not a copy per page: ' . count($forms));
$binding = $forms[0]['bindings'][0];
$assert($footer['source_path'] === $binding['source_path'] && $footer['source_path'] === $forms[0]['source_path'], 'The form entity and its binding belong to the shared footer part.');
$assert(3 === count($forms[0]['replaced_fallback_identities'] ?? array()) && ($forms[0]['replaced_fallback_identities'] ?? null) === array_values(array_unique($forms[0]['replaced_fallback_identities'])) && in_array($forms[0]['fallback_identity'], $forms[0]['replaced_fallback_identities'], true), 'The shared form lists the source fallback of every page it replaces: ' . json_encode($forms[0]['replaced_fallback_identities'] ?? null));
$assert(1 === $binding['occurrence'] && $binding['search_block_markup'] === substr($footer['canonical_block_markup'], $binding['position']['offset'], $binding['position']['length']), 'The binding anchors one exact block of the part markup.');
foreach ($plan['pages'] as $row) $assert(!str_contains($row['canonical_block_markup'], 'Keep in touch'), $row['source_path'] . ' no longer renders its own footer.');

// Resolution projects the part like any page: the bound block is found in the
// part's resolved markup, at the position the consumer will replace.
$resolved = (new WordPressSitePlanResolver())->resolve($plan, array('theme_uri' => 'https://example.test/wp-content/themes/captured'));
$resolvedFooter = array_values(array_filter($resolved['template_parts'], static fn (array $part): bool => 'footer' === ($part['area'] ?? null)))[0];
$resolvedBinding = array_values(array_filter($entities($resolved), static fn (array $entity): bool => 'form' === ($entity['bindings'][0]['role'] ?? null)))[0]['bindings'][0];
$assert(str_contains($footer['canonical_block_markup'], '{{wordpress-site-plan:asset:') && !str_contains($resolvedFooter['resolved_block_markup'], '{{wordpress-site-plan:asset:'), 'The part carries an asset token ahead of the form, so resolution moves the form.');
$assert($resolvedBinding['search_block_markup'] === substr($resolvedFooter['resolved_block_markup'], $resolvedBinding['position']['offset'], $resolvedBinding['position']['length']), 'The resolved binding anchors one exact block of the resolved part markup.');

// A page whose footer form differs is not part of the shared chrome: the two
// matching pages share the part and its one form, while that page keeps its
// own footer and its own form entity.
$other = str_replace('Join', 'Subscribe', $signup);
$divergent = $compile(array('index.html' => $page('Home', $signup), 'about.html' => $page('About', $other), 'team.html' => $page('Team', $signup)));
$divergentForms = array_values(array_filter($entities($divergent), static fn (array $entity): bool => 'form' === ($entity['bindings'][0]['role'] ?? null)));
$sources = array_map(static fn (array $entity): string => (string) $entity['bindings'][0]['source_path'], $divergentForms);
sort($sources);
$assert(array('about.html', 'wordpress-site-plan/shared/footer#footer') === $sources, 'The matching pages share one form in the part; the differing page keeps its own: ' . json_encode($sources));
$aboutPage = array_values(array_filter($divergent['pages'], static fn (array $row): bool => 'about.html' === $row['source_path']))[0];
$assert(str_contains($aboutPage['canonical_block_markup'], 'Subscribe'), 'The differing page still renders its own footer form.');

// A structural selector is a document location: a page-specific block ahead of
// the chrome shifts the trailing chat form to div:nth-of-type(2) on one page,
// yet the chrome and its forms are the same and still move into one part.
$chat = $signup . '<div class="chat"><form method="post" class="chat-box"><label for="msg">Message</label><textarea id="msg" name="msg"></textarea><button type="submit">Send</button></form></div>';
$shifted = $compile(array('index.html' => $page('Home', $chat), 'about.html' => $page('About', '<div class="promo"><p>Promo</p></div>' . $chat), 'team.html' => $page('Team', $chat)));
$shiftedSources = array_unique(array_map(static fn (array $entity): string => (string) $entity['bindings'][0]['source_path'], array_values(array_filter($entities($shifted), static fn (array $entity): bool => 'form' === ($entity['bindings'][0]['role'] ?? null)))));
$assert(array('wordpress-site-plan/shared/footer#footer') === array_values($shiftedSources) && 2 === count(array_filter($entities($shifted), static fn (array $entity): bool => 'form' === ($entity['bindings'][0]['role'] ?? null))), 'Chrome whose forms sit at shifted structural selectors still shares one part with one entity per form: ' . json_encode(array_values($shiftedSources)));

// Forms over the declaration budget are stored as runtime entity manifest
// records. The same footer form on every page still moves into one shared part
// with one form entity, which stays stored as a manifest record.
$twoPage = static fn (string $title): string => str_replace('<a href="team.html">Team</a>', '', $page($title, $signup));
$manifestInput = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $twoPage('Home'), 'about.html' => $twoPage('About'), 'logo.png' => $logo)))->toArray();
unset($manifestInput['source_reports']['conversion_report'], $manifestInput['source_reports']['wordpress_site_plan']);
$manifestDeclarations = $manifestInput['source_reports']['compiled_site']['runtime_declarations'];
foreach ($manifestDeclarations as &$declaration) {
    if ('forms' !== ($declaration['type'] ?? null)) continue;
    $manifest = RuntimeEntityManifest::fromEntities('generic/forms/v1', $declaration['payload']['entities']);
    $declaration = array('kind' => $declaration['kind'], 'type' => $declaration['type'], 'source_path' => $declaration['source_path'], 'payload' => $manifest['payload']);
}
unset($declaration);
$assert(isset($manifest) && 2 === count($manifest['payload']['entities']), 'Both pages declare a form entity to store as a manifest record.');
$manifestInput['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($manifestDeclarations);
$manifestInput['source_reports']['compiled_site']['runtime_entity_records'] = $manifest['records'];
$manifestPlan = (new WordPressSitePlan())->fromCompilerResult($manifestInput);
$manifestFooter = array_values(array_filter($manifestPlan['template_parts'], static fn (array $part): bool => 'footer' === ($part['area'] ?? null)))[0] ?? null;
$assert(is_array($manifestFooter) && 'shared_shell' === ($manifestFooter['placement']['kind'] ?? null), 'A footer whose form lives in a manifest record extracts as one shared part: ' . json_encode(array_column($manifestPlan['diagnostics'], 'code')));
foreach ($manifestPlan['pages'] as $row) $assert(!str_contains($row['canonical_block_markup'], 'Keep in touch'), $row['source_path'] . ' no longer renders its own footer.');
$formDeclarations = array_values(array_filter($manifestPlan['runtime_declarations'], static fn (array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(1 === count($formDeclarations) && RuntimeEntityManifest::SCHEMA === ($formDeclarations[0]['payload']['schema'] ?? null), 'The form declaration stays stored as a manifest.');
$manifestForms = RuntimeEntityManifest::resolve($formDeclarations[0]['payload'], $manifestPlan['runtime_entity_records']);
$assert(1 === count($manifestForms) && $manifestFooter['source_path'] === $manifestForms[0]['bindings'][0]['source_path'], 'The shared footer owns the one manifest form: ' . json_encode(array_map(static fn (array $entity): mixed => $entity['bindings'][0]['source_path'] ?? null, $manifestForms)));
$manifestResolved = (new WordPressSitePlanResolver())->resolve($manifestPlan, array('theme_uri' => 'https://example.test/wp-content/themes/captured'));
$resolvedPart = array_values(array_filter($manifestResolved['template_parts'], static fn (array $part): bool => 'footer' === ($part['area'] ?? null)))[0];
$manifestBindings = array();
foreach ($manifestResolved['runtime_entity_resolution'] as $declaration) foreach ($declaration['entities'] as $entity) foreach ($entity['bindings'] as $binding) $manifestBindings[] = $binding;
$assert(1 === count($manifestBindings) && $manifestBindings[0]['search_block_markup'] === substr($resolvedPart['resolved_block_markup'], $manifestBindings[0]['position']['offset'], $manifestBindings[0]['position']['length']), 'The manifest binding resolves to one exact block of the shared footer.');

// A form fallback diagnostic carries its fallback row's producer identity, so a
// consumer can match every page's source finding to the entity that replaced it.
$findings = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $page('Home', $signup), 'about.html' => $page('About', $signup)) + array('logo.png' => $logo)))->toArray();
$fallbackIdentities = array_values(array_filter(array_column(array_filter($findings['fallbacks'] ?? array(), static fn (array $row): bool => 'html_form_fallback' === ($row['diagnostic_code'] ?? null)), 'fallback_identity')));
$diagnosticIdentities = array_values(array_filter(array_column(array_filter($findings['diagnostics'] ?? array(), static fn (array $row): bool => 'html_form_fallback' === ($row['code'] ?? null)), 'fallback_identity')));
sort($fallbackIdentities);
sort($diagnosticIdentities);
$assert(2 === count($fallbackIdentities) && $fallbackIdentities === array_values(array_unique($diagnosticIdentities)), 'Form fallback diagnostics carry their fallback identity: ' . json_encode(array($fallbackIdentities, $diagnosticIdentities)));

// A generated SVG inside the complete form anchor must project identically
// whether entities are inline or stored as content-addressed manifest records.
$svgArtifact = array('entrypoint' => 'website/index.html', 'files' => array(
    'website/index.html' => '<main><h1>Contact</h1><div role="form"><input type="email" name="email"><button type="button">Send</button><svg width="24" height="24" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></div></main>',
));
$svgCompiler = new ArtifactCompiler();
$svgInput = $svgCompiler->compile($svgArtifact)->toArray();
unset($svgInput['source_reports']['conversion_report'], $svgInput['source_reports']['wordpress_site_plan']);
$svgDeclarations = $svgInput['source_reports']['compiled_site']['runtime_declarations'];
$svgManifestInput = $svgInput;
foreach ($svgDeclarations as &$declaration) {
    if ('forms' !== ($declaration['type'] ?? null)) continue;
    $svgManifest = RuntimeEntityManifest::fromEntities('generic/forms/v1', $declaration['payload']['entities']);
    $declaration['payload'] = $svgManifest['payload'];
    unset($declaration['payload_hash'], $declaration['content_hash']);
}
unset($declaration);
$svgManifestInput['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($svgDeclarations);
$svgManifestInput['source_reports']['compiled_site']['runtime_entity_records'] = $svgManifest['records'];
$inlineSvgPlan = (new WordPressSitePlan())->fromCompilerResult($svgInput);
$manifestSvgPlan = (new WordPressSitePlan())->fromCompilerResult($svgManifestInput);
$inlineSvgEntity = array_values(array_filter($entities($inlineSvgPlan), static fn (array $entity): bool => 'form' === ($entity['bindings'][0]['role'] ?? null)))[0];
$manifestSvgDeclaration = current(array_filter($manifestSvgPlan['runtime_declarations'], static fn (array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$manifestSvgEntity = RuntimeEntityManifest::resolve($manifestSvgDeclaration['payload'], $manifestSvgPlan['runtime_entity_records'])[0];
$assert(str_contains(RuntimeEntityManifest::resolve(RuntimeDeclarations::canonical($svgManifest['payload']), $svgManifest['records'])[0]['bindings'][0]['search_block_markup'], 'materialized-svg/inline-svg-'), 'The compiler materializes the inline SVG into a generated local asset inside the form anchor.');
$resolvedSvg = (new WordPressSitePlanResolver())->resolve($manifestSvgPlan, array('theme_uri' => 'https://example.test/wp-content/themes/captured'));
$assert($inlineSvgEntity === $manifestSvgEntity && str_contains($manifestSvgEntity['bindings'][0]['search_block_markup'], WordPressSitePlan::TOKEN_PREFIX), 'Inline and manifest forms receive identical canonical asset, position, and anchor projection.');
$assert($svgManifest['payload']['entities'] !== $manifestSvgDeclaration['payload']['entities'], 'Projection recomputes the entity record hash and its declaration reference.');
$resolvedSvgBinding = $resolvedSvg['runtime_entity_resolution'][0]['entities'][0]['bindings'][0];
$assert($resolvedSvgBinding['search_block_markup'] === substr($resolvedSvg['pages'][0]['resolved_block_markup'], $resolvedSvgBinding['position']['offset'], $resolvedSvgBinding['position']['length']) && str_contains($resolvedSvgBinding['search_block_markup'], 'https://example.test/wp-content/themes/captured/'), 'The manifest binding resolves to the exact complete form block with the generated asset destination and correct offsets.');
$svgShared = $svgCompiler->prepareShared($svgArtifact);
$stagedSvgPlan = $svgCompiler->compose($svgShared, $svgCompiler->compilePreparedPages($svgShared, $svgCompiler->preparePages($svgArtifact, $svgShared)))->toWordPressSitePlanView()['wordpress_site_plan'];
$stagedSvgResolved = (new WordPressSitePlanResolver())->resolve($stagedSvgPlan, array('theme_uri' => 'https://example.test/wp-content/themes/captured'));
$stagedSvgEntity = array_values(array_filter($entities($stagedSvgResolved), static fn (array $entity): bool => 'form' === ($entity['bindings'][0]['role'] ?? null)))[0];
$assert($stagedSvgPlan['pages'][0]['canonical_block_markup'] === $inlineSvgPlan['pages'][0]['canonical_block_markup'] && RuntimeDeclarations::hash($stagedSvgEntity['bindings'][0]) === RuntimeDeclarations::hash($resolvedSvgBinding), 'Staged and whole compilation retain the same page and exact resolved generated-SVG binding.');
$staleSvgInput = $svgManifestInput;
$staleEntities = RuntimeEntityManifest::resolve(RuntimeDeclarations::canonical($svgManifest['payload']), $svgManifest['records']);
foreach ($staleEntities as &$staleEntity) $staleEntity['bindings'][0]['search_block_markup'] = str_replace('Send', 'Stale', $staleEntity['bindings'][0]['search_block_markup']);
unset($staleEntity);
$staleManifest = RuntimeEntityManifest::fromEntities('generic/forms/v1', $staleEntities);
$staleSvgInput['source_reports']['compiled_site']['runtime_entity_records'] = $staleManifest['records'];
foreach ($staleSvgInput['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) {
    $declaration['payload'] = $staleManifest['payload'];
    unset($declaration['payload_hash'], $declaration['content_hash']);
}
unset($declaration);
$staleSvgInput['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($staleSvgInput['source_reports']['compiled_site']['runtime_declarations']);
// A stale manifest binding names a block the plan does not emit. The binding is
// dropped and reported; the block stays static and the plan stays valid.
$stalePlan = (new WordPressSitePlan())->fromCompilerResult($staleSvgInput);
(new WordPressSitePlanResolver())->resolve($stalePlan, array('theme_uri' => 'https://example.test/theme'));
$staleBindings = array();
foreach (RuntimeDeclarations::materialize($stalePlan['runtime_declarations'], $stalePlan['runtime_records'] ?? array()) as $declaration) if ('forms' === ($declaration['type'] ?? null)) foreach ($declaration['payload']['entities'] as $entity) foreach ($entity['bindings'] ?? array() as $binding) $staleBindings[] = $binding;
$staleFindings = array_values(array_filter($stalePlan['diagnostics'], static fn(array $row): bool => 'runtime_entity_binding_unanchored' === ($row['code'] ?? null)));
$assert(array() === array_filter($staleBindings, static fn(array $binding): bool => str_contains((string) $binding['search_block_markup'], 'Stale')) && array() !== $staleFindings && 'binding' === $staleFindings[0]['unit'] && 'anchor_not_emitted' === $staleFindings[0]['reason_code'], 'Stale manifest bindings are dropped and reported instead of failing the plan.');

// A shared cart opener's generated SVG must use the part's asset token in
// its source anchor, not any route's relative materialized asset path. A
// route-specific header label keeps that route's copy inline; cart navigation
// still rehomes its identical opener onto the shared header.
$cartPage = static fn(string $title): string => '<!doctype html><html><body><main><header><p>Shop</p><div id="floatingCart" class="floating-cart hidden"><a href="/cart/index.html" class="icon icon--stroke icon--fill icon--cart sqs-custom-cart" aria-label="View cart"><svg width="24" height="24" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg>Cart</a></div></header><h1>' . $title . '</h1></main></body></html>';
$cartArtifact = array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $cartPage('Home'),
    'about/index.html' => $cartPage('About'),
    'work/item/index.html' => str_replace('>Shop</p>', '>Different shop</p>', $cartPage('Item')),
));
$cartCompiler = new ArtifactCompiler();
$cartShared = $cartCompiler->prepareShared($cartArtifact);
$cartPlan = $cartCompiler->compose($cartShared, $cartCompiler->compilePreparedPages($cartShared, $cartCompiler->preparePages($cartArtifact, $cartShared)))->toWordPressSitePlanView()['wordpress_site_plan'];
$assert(isset($cartPlan['template_parts']), 'The multi-depth SVG cart fixture produces a site plan rather than failing canonical binding projection.');
$cartHeaders = array_values(array_filter($cartPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$cartEntities = array_values(array_filter($entities($cartPlan), static fn(array $entity): bool => 'commerce_cart_link' === ($entity['bindings'][0]['role'] ?? null)));
$assert(1 === count($cartHeaders) && 1 === count($cartEntities), 'All route depths share one header and one cart opener binding.');
$cartBinding = $cartEntities[0]['bindings'][0];
$assert($cartHeaders[0]['source_path'] === $cartBinding['source_path'] && $cartBinding['source_path'] === $cartEntities[0]['source_path'], 'The cart entity and binding belong to the shared header.');
$assert(str_contains($cartBinding['search_block_markup'], '{{wordpress-site-plan:asset:') && 1 === substr_count($cartHeaders[0]['canonical_block_markup'], $cartBinding['search_block_markup']), 'The shared opener contains a materialized SVG asset token and matches exactly once.');
$cartResolved = (new WordPressSitePlanResolver())->resolve($cartPlan, array('theme_uri' => 'https://example.test/wp-content/themes/captured'));
$cartResolvedHeader = array_values(array_filter($cartResolved['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0];
$cartResolvedBinding = array_values(array_filter($entities($cartResolved), static fn(array $entity): bool => 'commerce_cart_link' === ($entity['bindings'][0]['role'] ?? null)))[0]['bindings'][0];
$assert(str_contains($cartResolvedBinding['search_block_markup'], 'https://example.test/wp-content/themes/captured/') && $cartResolvedBinding['search_block_markup'] === substr($cartResolvedHeader['resolved_block_markup'], $cartResolvedBinding['position']['offset'], $cartResolvedBinding['position']['length']), 'Materialization resolves the SVG and binding to the exact emitted shared-header block.');

echo "Shared shell entity bindings contract passed.\n";
