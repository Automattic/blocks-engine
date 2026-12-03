<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

$throws = static function (callable $callback, string $message) use ($assert): void { try { $callback(); } catch (InvalidArgumentException) { return; } $assert(false, $message); };

$artistRoot = dirname(__DIR__, 3) . '/fixtures/websites/3-artist-music';
$artistFiles = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($artistRoot, FilesystemIterator::SKIP_DOTS)) as $artistFile) if ($artistFile->isFile()) $artistFiles[substr($artistFile->getPathname(), strlen($artistRoot) + 1)] = file_get_contents($artistFile->getPathname());
// These routes contribute navigation targets, not merchandise or forms.
$artistFiles['music.html'] = '<main><h1>Music</h1></main>';
$artistFiles['tour.html'] = '<main><h1>Tour</h1></main>';
$artistPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $artistFiles))->toArray()['source_reports']['wordpress_site_plan'];
$artistDeclarations = array(); foreach ($artistPlan['runtime_declarations'] as $declaration) $artistDeclarations[$declaration['kind'] . ':' . ($declaration['type'] ?? $declaration['capability'])] = $declaration;
$assert(5 === count($artistPlan['pages']) && 5 === count($artistDeclarations['entity_collection:products']['payload']['entities'] ?? array()), 'Five-route artist fixture promotes all detected merchandise into the canonical product collection.');
$assert(3 === count($artistDeclarations['entity_collection:forms']['payload']['entities'] ?? array()), 'Artist fixture promotes its contact form and two newsletters into the canonical form collection.');
$assert(array('entity_collection:products') === ($artistDeclarations['dependency:shop']['required_for'] ?? null) && array('entity_collection:forms') === ($artistDeclarations['dependency:form']['required_for'] ?? null), 'Detected provider entities carry required destination-independent runtime dependencies.');
$assert('30' === ($artistDeclarations['entity_collection:products']['payload']['entities'][1]['regular_price'] ?? null), 'Detected product prices are normalized into provider-neutral decimal strings.');
$artistSupersededScripts = array_merge(...array_map(static fn(array $entity): array => $entity['superseded_scripts'] ?? array(), $artistDeclarations['entity_collection:forms']['payload']['entities']));
$assert('proven' === ($artistPlan['reference_semantics']['dynamic_client_assets']['status'] ?? null) && 1 === count($artistSupersededScripts) && 'contact.html' === ($artistSupersededScripts[0]['source_path'] ?? null), 'Provider-bound contact form supersedes only its statically proven inline behavior script.');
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

$switchbackRoot = dirname(__DIR__, 3) . '/fixtures/websites/20-switchback-woocommerce-extra-hard';
$switchbackFiles = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($switchbackRoot, FilesystemIterator::SKIP_DOTS)) as $switchbackFile) if ($switchbackFile->isFile()) $switchbackFiles[substr($switchbackFile->getPathname(), strlen($switchbackRoot) + 1)] = file_get_contents($switchbackFile->getPathname());
// Keep the captured shop listing with repeated cards and icon controls,
// plus a minimal front page. Other routes do not contribute to these bindings.
$switchbackFiles = array_filter($switchbackFiles, static fn(string $path): bool => !str_ends_with($path, '.html') || in_array($path, array('index.html', 'shop-all.html'), true), ARRAY_FILTER_USE_KEY);
$switchbackFiles['index.html'] = '<main><h1>Switchback</h1></main>';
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

fwrite(STDOUT, "wordpress-site-plan-provider-bindings contract passed\n");
