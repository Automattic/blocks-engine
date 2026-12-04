<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$runCases = require dirname(__DIR__) . '/Support/shared-shell-cases.php';
$cases = array();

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

$cases += array(
    'shared newsletter binding resolves exactly once' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $page('Home', $signup), 'about.html' => $page('About', $signup), 'team.html' => $page('Team', $signup)) + array('logo.png' => $logo)),
        static function (TransformerResult $result, Closure $assert) use ($entities): void {
            $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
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
        },
    ),
);

// A page whose footer form differs is not part of the shared chrome: the two
// matching pages share the part and its one form, while that page keeps its
// own footer and its own form entity.
$other = str_replace('Join', 'Subscribe', $signup);

$cases += array(
    'divergent newsletter keeps route-owned binding' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $page('Home', $signup), 'about.html' => $page('About', $other), 'team.html' => $page('Team', $signup)) + array('logo.png' => $logo)),
        static function (TransformerResult $result, Closure $assert) use ($entities): void {
            $divergent = $result->toWordPressSitePlanView()['wordpress_site_plan'];
            $divergentForms = array_values(array_filter($entities($divergent), static fn (array $entity): bool => 'form' === ($entity['bindings'][0]['role'] ?? null)));
            $sources = array_map(static fn (array $entity): string => (string) $entity['bindings'][0]['source_path'], $divergentForms);
            sort($sources);
            $assert(array('about.html', 'wordpress-site-plan/shared/footer#footer') === $sources, 'The matching pages share one form in the part; the differing page keeps its own: ' . json_encode($sources));
            $aboutPage = array_values(array_filter($divergent['pages'], static fn (array $row): bool => 'about.html' === $row['source_path']))[0];
            $assert(str_contains($aboutPage['canonical_block_markup'], 'Subscribe'), 'The differing page still renders its own footer form.');
        },
    ),
);

// A structural selector is a document location: a page-specific block ahead of
// the chrome shifts the trailing chat form to div:nth-of-type(2) on one page,
// yet the chrome and its forms are the same and still move into one part.
$chat = $signup . '<div class="chat"><form method="post" class="chat-box"><label for="msg">Message</label><textarea id="msg" name="msg"></textarea><button type="submit">Send</button></form></div>';

$cases += array(
    'forms at shifted structural selectors share bindings' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $page('Home', $chat), 'about.html' => $page('About', '<div class="promo"><p>Promo</p></div>' . $chat), 'team.html' => $page('Team', $chat)) + array('logo.png' => $logo)),
        static function (TransformerResult $result, Closure $assert) use ($entities): void {
            $shifted = $result->toWordPressSitePlanView()['wordpress_site_plan'];
            $shiftedSources = array_unique(array_map(static fn (array $entity): string => (string) $entity['bindings'][0]['source_path'], array_values(array_filter($entities($shifted), static fn (array $entity): bool => 'form' === ($entity['bindings'][0]['role'] ?? null)))));
            $assert(array('wordpress-site-plan/shared/footer#footer') === array_values($shiftedSources) && 2 === count(array_filter($entities($shifted), static fn (array $entity): bool => 'form' === ($entity['bindings'][0]['role'] ?? null))), 'Chrome whose forms sit at shifted structural selectors still shares one part with one entity per form: ' . json_encode(array_values($shiftedSources)));
        },
    ),
);

// Forms over the declaration budget are stored as runtime entity manifest
// records. The same footer form on every page still moves into one shared part
// with one form entity, which stays stored as a manifest record.
$twoPage = static fn (string $title): string => str_replace('<a href="team.html">Team</a>', '', $page($title, $signup));

$cases += array(
    'shared newsletter stays stored as a manifest' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $twoPage('Home'), 'about.html' => $twoPage('About'), 'logo.png' => $logo)),
        static function (TransformerResult $result, Closure $assert): void {
            $manifestInput = $result->toArray();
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
        },
    ),
);

// A form fallback diagnostic carries its fallback row's producer identity, so a
// consumer can match every page's source finding to the entity that replaced it.

$cases += array(
    'form fallback diagnostics retain source identities' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $page('Home', $signup), 'about.html' => $page('About', $signup)) + array('logo.png' => $logo)),
        static function (TransformerResult $result, Closure $assert): void {
            $findings = $result->toArray();
            $fallbackIdentities = array_values(array_filter(array_column(array_filter($findings['fallbacks'] ?? array(), static fn (array $row): bool => 'html_form_fallback' === ($row['diagnostic_code'] ?? null)), 'fallback_identity')));
            $diagnosticIdentities = array_values(array_filter(array_column(array_filter($findings['diagnostics'] ?? array(), static fn (array $row): bool => 'html_form_fallback' === ($row['code'] ?? null)), 'fallback_identity')));
            sort($fallbackIdentities);
            sort($diagnosticIdentities);
            $assert(2 === count($fallbackIdentities) && $fallbackIdentities === array_values(array_unique($diagnosticIdentities)), 'Form fallback diagnostics carry their fallback identity: ' . json_encode(array($fallbackIdentities, $diagnosticIdentities)));
        },
    ),
);

// A generated SVG inside the complete form anchor must project identically
// whether entities are inline or stored as content-addressed manifest records.
$svgArtifact = array('entrypoint' => 'website/index.html', 'files' => array(
    'website/index.html' => '<main><h1>Contact</h1><div role="form"><input type="email" name="email"><button type="button">Send</button><svg width="24" height="24" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></div></main>',
));

$cases += array(
    'generated SVG binds identically in inline, manifest and staged plans' => array(
        $svgArtifact,
        static function (TransformerResult $result, Closure $assert, array $input) use ($entities): void {
            $svgCompiler = new ArtifactCompiler();
            $svgInput = $result->toArray();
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
            $svgShared = $svgCompiler->prepareShared($input);
            $stagedSvgPlan = $svgCompiler->compose($svgShared, $svgCompiler->compilePreparedPages($svgShared, $svgCompiler->preparePages($input, $svgShared)))->toWordPressSitePlanView()['wordpress_site_plan'];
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
        },
    ),
);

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

$cases += array(
    'shared cart binding resolves its SVG at multiple route depths' => array(
        $cartArtifact,
        static function (array $input, Closure $assert) use ($entities): void {
            $cartCompiler = new ArtifactCompiler();
            $cartShared = $cartCompiler->prepareShared($input);
            $cartPlan = $cartCompiler->compose($cartShared, $cartCompiler->compilePreparedPages($cartShared, $cartCompiler->preparePages($input, $cartShared)))->toWordPressSitePlanView()['wordpress_site_plan'];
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
        },
        'compile' => false,
    ),
);

/*
 * A shared header whose menu becomes a generated component differs per route
 * (each marks its own current item), so the shared template part is compiled
 * from its own canonical variant. Every generated block that part references
 * ships in the same companion payload; otherwise the part renders nothing.
 */

$page = static function (string $route): string {
    $link = static fn (string $slug, string $href, string $label): string => '<a href="' . $href . '"' . ($slug === $route ? ' aria-current="page" class="cur"' : '') . '>' . $label . '</a>';
    return '<html><head><title>' . $route . '</title></head><body><div class="site"><header><p>Brand</p>'
        . '<x-menu class="menu-host" style="display:flex">' . $link('index', '/', 'Home') . $link('about', '/about/', 'About') . $link('contact', '/contact/', 'Contact') . '</x-menu>'
        . '</header><main><h1>' . $route . '</h1><p>' . str_repeat($route . ' text. ', 20) . '</p></main><footer><p>Foot</p></footer></div></body></html>';
};

$files = array();
foreach (array('index', 'about', 'contact') as $route) $files[$route . '.html'] = array('content' => $page($route));

$cases += array(
    'companion payload ships all shared generated blocks' => array(
        array('entrypoint' => 'index.html', 'files' => $files),
        static function (TransformerResult $result, Closure $assert): void {
            $view = $result->toWordPressSitePlanView();

            $shipped = array_map(static fn (array $block): string => (string) ($block['name'] ?? ''), $view['companion_plugin_payload']['blocks'] ?? array());
            $referenced = array();
            foreach ($view['wordpress_site_plan']['template_parts'] as $part) {
                preg_match_all('#<!-- wp:custom/([a-z0-9-]+)#', (string) $part['canonical_block_markup'], $matches);
                foreach ($matches[1] as $name) $referenced[$name] = $part['slug'];
            }

            if (array() === $referenced) throw new RuntimeException('The shared header part references its generated menu component.');
            foreach ($referenced as $name => $slug) {
                if (!in_array($name, $shipped, true)) throw new RuntimeException("Template part $slug references generated block $name that the companion payload does not ship.");
            }
        },
    ),
);

$fixture = (string) file_get_contents(__DIR__ . '/fixtures/shared-shell-generated-component.html');
$files = array('index.html' => str_replace('TITLE', 'Home', $fixture), 'about/index.html' => str_replace('TITLE', 'About', $fixture));

$cases += array(
    'nested custom element survives in shared header' => array(
        array('entrypoint' => 'index.html', 'files' => $files),
        static function (TransformerResult $result, Closure $assert): void {
            $compiled = $result->toArray()['source_reports']['compiled_site'];
            $headers = array_values(array_filter($compiled['inline_shell_artifacts'] ?? array(), static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
            $assert(1 === count($headers), 'Expected one shared header artifact.');
            $assert(1 === preg_match('/<!-- wp:[a-z0-9-]+\/block-[a-f0-9]+ [^>]*overflow-items/', (string) $headers[0]['block_markup']), 'Shared header dropped its generated custom-element block.');
        },
    ),
);

/**
 * A shared header is compiled once, in a synthetic document that keeps only
 * the stylesheets its member routes have in common, and its support CSS joins
 * every member route. When each route resets the body margin in a stylesheet
 * of its own, that synthetic body resolves no margin, but it is no member's
 * body: restoring the user-agent 8px from it would override every route's
 * authored `margin:0`. Each route's own compile still restores the margin for
 * a body its author left unset.
 */

// Desktop and phone documents each carry a header and footer, so the shared
// landmarks are inline shells; each route's stylesheet names a route class,
// so no stylesheet is common to the members.
$bodyMarginArtifact = static function (string $bodyCss): array {
    $files = array();
    foreach (array('index' => 'Home', 'about' => 'About', 'team' => 'Team') as $slug => $title) {
        $html = '<!doctype html><html><head><style>' . $bodyCss . '.desktop-document{display:block}.mobile-document{display:none}'
            . '@media(max-width:600px){.desktop-document{display:none}.mobile-document{display:block}}.' . $slug . '-grid{display:grid}</style></head><body>';
        foreach (array('desktop', 'mobile') as $variant) {
            $html .= '<div class="' . $variant . '-document"><header class="' . $variant . '-header"><p>' . $variant . ' publication</p></header>'
                . '<main class="' . $slug . '-grid"><h1>' . $title . '</h1></main><footer class="' . $variant . '-footer"><p>Legal copy</p></footer></div>';
        }
        $files[$slug . '.html'] = $html . '</body></html>';
    }
    return array('entrypoint' => 'index.html', 'files' => $files);
};
$restores = static fn (array $plan): array => array_values(array_map(
    static fn (array $asset): string => (string) $asset['target_path'],
    array_filter($plan['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? null) && str_contains((string) ($asset['content'] ?? ''), 'margin-top:8px'))
));

$cases += array(
    'body margin reset is not overridden' => array(
        $bodyMarginArtifact('html,body{margin:0;padding:0}'),
        static function (TransformerResult $result, Closure $assert) use ($restores): void {
            $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
            $parts = array_filter($plan['template_parts'] ?? array(), static fn (array $part): bool => 'inline_shared_shell' === ($part['placement']['kind'] ?? null));
            $assert(4 === count($parts), 'the header and footer variants compile as shared inline shells');
            $assert(array() === $restores($plan), 'no shared shell restores the body margin over its members\' authored reset', implode(', ', $restores($plan)));
        },
    ),

    'unset body margin is restored' => array(
        $bodyMarginArtifact(''),
        static function (TransformerResult $result, Closure $assert) use ($restores): void {
            $assert(array() !== $restores($result->toWordPressSitePlanView()['wordpress_site_plan']), 'Routes whose author leaves the body margin unset still restore it.');
        },
    ),
);

// Every page shares the captured footer, but one page loads its footer rule
// from its own stylesheet (as a route captured without a tablet document does).
// The stylesheet the other pages share must still lay out the shared footer,
// resolved from the site root rather than each page's directory.
$document = static fn(string $device, string $title): string => '<div data-blocks-engine-capture-device-document="' . $device . '"><main><h1>' . $title . '</h1></main><footer id="site-footer"><div id="footer-grid"><p>One</p><p>Two</p></div></footer></div>';
$page = static fn(string $css, string $title): string => '<!doctype html><html><head><link rel="stylesheet" href="/base.css"><link rel="stylesheet" href="/' . $css . '"></head><body><div id="site-root">' . $document('desktop', $title) . $document('mobile', $title) . '</div></body></html>';
$rule = ':where([data-blocks-engine-capture-device-document="desktop"]) #footer-grid{display:grid;grid-template-columns:1fr 1fr}';

$cases += array(
    'majority stylesheet preserves desktop footer grid' => array(
        array(
            'entrypoint' => 'site/index.html',
            'files'      => array(
                'site/index.html'         => $page('footer.css', 'Home'),
                'site/about/index.html'   => $page('footer.css', 'About'),
                'site/contact/index.html' => $page('footer.css', 'Contact'),
                'site/privacy/index.html' => $page('privacy.css', 'Privacy'),
                'site/base.css'           => 'body{margin:0}',
                'site/footer.css'         => $rule,
                'site/privacy.css'        => $rule . 'h1{color:red}',
            ),
        ),
        static function (TransformerResult $result, Closure $assert): void {
            $compiled = $result->toArray();

            $desktop = '';
            foreach ( $compiled['source_reports']['wordpress_site_plan']['template_parts'] as $part ) {
                if ( 'footer-1' === ($part['slug'] ?? null) ) {
                    $desktop = (string) $part['canonical_block_markup'];
                }
            }
            if ( ! str_contains($desktop, '"layout":{"type":"grid"') ) {
                throw new RuntimeException('shared desktop footer lost the grid its member pages load');
            }
        },
    ),
);

$files = array(
    'reset.css' => '*{box-sizing:border-box}body{margin:0}',
    'group.css' => 'body.route-group .brand{color:rgb(22,44,66)}',
);
foreach (array('index.html', 'about.html', 'team.html') as $path) {
    $member = 'index.html' !== $path;
    $files[$path] = '<!doctype html><html><head><link rel="stylesheet" href="reset.css"><link rel="stylesheet" href="group.css"></head><body' . ($member ? ' class="route-group"' : '') . '><header><p class="brand">' . ($member ? 'Shared brand' : 'Entry brand') . '</p></header><main><h1>' . $path . '</h1></main></body></html>';
}

$cases += array(
    'member-only stylesheet with one shared document transform' => array(
        array('entrypoint' => 'index.html', 'files' => $files),
        static function (array $input, Closure $assert): void {
            $compiles = 0;
            $compiler = new ArtifactCompiler(beforeDocumentTransform: static function (string $path, string $scope) use (&$compiles): void {
                if ('artifact-shared-shell' === $scope) ++$compiles;
            });
            $shared = $compiler->prepareShared($input);
            $inline = $shared['shared_reduction']['inline_shell_compilation'];
            $assert(1 === count($inline['artifacts']), 'Fixture must prepare one shared header group.');
            $projections = array_column($inline['author_stylesheet_projections'], null, 'path');
            $owners = $projections['group.css']['member_owners'] ?? array();
            sort($owners);
            $assert(array('about.html', 'team.html') === $owners, 'The ancestor-scoped stylesheet must belong only to group members.');
            $assert(isset($projections['reset.css']) && !isset($projections['reset.css']['member_owners']), 'The unrelated reset must remain site-wide.');
            $assert(str_contains($projections['group.css']['content'], '22,44,66'), 'The ancestor-scoped projection must retain its authored declaration.');
            $assert(1 === $compiles, 'Each shared shell group must transform its document exactly once.');
        },
        'compile' => false,
    ),
);

// Identical chrome with page-sampled stagger delays and entrance evidence on
// just one title. Navigation lowering carries the delays in anchor metadata.

$motionArtifact = static function (string $case): array {
    $files = array();
    foreach (array('index.html' => 'Home', 'about.html' => 'About', 'contact.html' => 'Contact') as $route => $title) {
        $routeIndex = count($files) + 1;
        $links = '';
        $linkIndex = 0;
        foreach (array('index.html' => 'Home', 'about.html' => 'About', 'contact.html' => 'Contact') as $href => $label) {
            $delay = (++$linkIndex) * $routeIndex / 100;
            $style = 'transition:opacity .3s';
            if ('entrance' !== $case) $style .= ';' . (in_array($case, array('transition-entrance', 'combined'), true) ? 'transition-delay' : $case) . ':' . $delay . 's';
            if ('combined' === $case) $style .= ';animation-delay:' . ($delay * 2) . 's';
            $links .= '<a href="' . $href . '" style="' . $style . '">' . $label . '</a>';
        }
        $evidence = 2 === $routeIndex && in_array($case, array('entrance', 'transition-entrance', 'combined'), true)
            ? ' data-blocks-engine-capture-viewport-entrance="{&quot;attributes&quot;:{}}"' : '';
        $files[$route] = '<!doctype html><html><body><header id="masthead"><h2' . $evidence . '>Studio</h2><nav>' . $links
            . '</nav></header><main><h1>' . $title . '</h1><p>Content for ' . $title . '</p></main></body></html>';
    }
    return array('entrypoint' => 'index.html', 'files' => $files);
};

$checkMotion = static function (TransformerResult $result, Closure $assert): void {
    $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
    $headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
    $inline = count(array_filter($plan['pages'], static fn (array $page): bool => str_contains($page['canonical_block_markup'], 'masthead')));
    $assert(1 === count($headers) && 0 === $inline, 'every route must use one shared header.');
    $assert('shared_shell' === ($headers[0]['placement']['kind'] ?? null), 'header is shared chrome.');
};

// Identity-only normalization must not erase authored presentation or targets.
$anchor = static fn (string $style): string => '<a href="about.html" style="' . $style . '">About</a>';
$navigation = static fn (string $style): string => '<!-- wp:navigation {"metadata":{"blocksEngineNavigationItems":[{"blocksEngineNavigationAnchor":{"style":"' . $style . '"}}]}} /-->';

$cases += array(
    'sampled transition delay' => array($motionArtifact('transition-delay'), $checkMotion),
    'sampled animation delay' => array($motionArtifact('animation-delay'), $checkMotion),
    'sampled entrance evidence' => array($motionArtifact('entrance'), $checkMotion),
    'sampled transition delay and entrance' => array($motionArtifact('transition-entrance'), $checkMotion),
    'sampled combined motion' => array($motionArtifact('combined'), $checkMotion),
);

$checkIdentity = static function (array $input, Closure $assert): void {
    [$left, $right, $equal] = $input;
    $assert($equal === (ChromeIdentity::markup($left) === ChromeIdentity::markup($right)), 'Unexpected chrome identity comparison.');
};
$cases += array(
    'stagger timing is incidental' => array(array($anchor('transition-delay:.1s;color:red'), $anchor('transition-delay:.2s;color:red'), true), $checkIdentity, 'compile' => false),
    'authored color is structural' => array(array($anchor('color:red'), $anchor('color:blue'), false), $checkIdentity, 'compile' => false),
    'transition behavior is structural' => array(array($anchor('transition:opacity .3s'), $anchor('transition:transform .3s'), false), $checkIdentity, 'compile' => false),
    'navigation anchor metadata ignores both delays' => array(array($navigation('transition:opacity .3s;transition-delay:.1s;animation-delay:.2s'), $navigation('transition:opacity .3s;transition-delay:.3s;animation-delay:.4s'), true), $checkIdentity, 'compile' => false),
    'navigation anchor metadata preserves paint' => array(array($navigation('color:red'), $navigation('color:blue'), false), $checkIdentity, 'compile' => false),
);

$runCases($cases);
echo "shared-shell-projection: ok\n";
