<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\StaticSite\FontMaterialization\FontMaterializationPlanBuilder;
use Automattic\BlocksEngine\PhpTransformer\StaticSite\MaterializationPlanBuilder;

$fontMaterializationPlan = ( new FontMaterializationPlanBuilder() )->googleFonts(array(
    array('family' => 'Open Sans', 'weights' => array(400, 700)),
    array('family' => 'Poppins', 'weights' => array(500)),
    array('family' => 'Arial', 'weights' => array(400)),
    array('family' => 'inherit', 'weights' => array(400)),
    array('family' => 'INITIAL', 'weights' => array(400)),
    array('family' => 'unset', 'weights' => array(400)),
    array('family' => 'revert', 'weights' => array(400)),
    array('family' => 'revert-layer', 'weights' => array(400)),
));
$assert('blocks-engine/php-transformer/font-materialization-plan/v1' === ($fontMaterializationPlan['schema'] ?? null), 'font materialization exposes schema');
$assert('@import url("https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;700&family=Poppins:wght@500&display=swap");' === ($fontMaterializationPlan['css'] ?? null), 'font materialization builds deterministic google fonts css');
$assert(array('Open Sans', 'Poppins') === array_column($fontMaterializationPlan['fonts'] ?? array(), 'family'), 'font materialization excludes web-safe and CSS-wide family keywords');
$assert('assets/css/fonts.css' === ($fontMaterializationPlan['stylesheets'][0]['path'] ?? null), 'font materialization emits stylesheet asset plan');
$largeFontRoles = ( new FontMaterializationPlanBuilder() )->fontRolesFromCss(str_repeat('.utility{color:red}', 65536) . 'body{font-family:"Open Sans",sans-serif}h1{font-family:Poppins,sans-serif}');
$assert(array('heading' => 'Poppins', 'body' => 'Open Sans') === $largeFontRoles, 'font role discovery scans large stylesheets without materializing every rule');

$fontAwarePlan = ( new MaterializationPlanBuilder() )->fromCompiledSite(array(
    'theme' => array(
        'font_usage' => array(
            array('family' => 'Open Sans', 'weights' => array(400, 700)),
            array('family' => 'Poppins', 'weights' => array(500)),
        ),
    ),
));
$assert(array(array('family' => 'Open Sans', 'weights' => array(400, 700)), array('family' => 'Poppins', 'weights' => array(500))) === ($fontAwarePlan['theme']['font_usage'] ?? null), 'materialization plan preserves theme font usage');
$assert('blocks-engine/php-transformer/font-materialization-plan/v1' === ($fontAwarePlan['theme']['font_materialization']['schema'] ?? null), 'materialization plan builds font materialization plan');
$assert('@import url("https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;700&family=Poppins:wght@500&display=swap");' === ($fontAwarePlan['theme']['font_materialization']['css'] ?? null), 'materialization plan builds google font css from usage');

// Web-font detection from linked Google Fonts stylesheets + font-family declarations.
$webFontHtml = '<head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Oswald:wght@400;500;600;700&amp;family=Inter:wght@400;500;600&amp;display=swap"></head>';
$webFontCss = 'h1,h2,h3 { font-family: "Oswald", "Inter", system-ui, sans-serif; } body { font-family: "Inter", system-ui, sans-serif; }';
$webFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources($webFontHtml, $webFontCss);
$webFontFamilies = array_map(static fn (array $font): string => (string) $font['family'], $webFontPlan['fonts'] ?? array());
$assert(array('Inter', 'Oswald') === $webFontFamilies, 'web-font detection captures both linked css2 families');
$assert(array(400, 500, 600, 700) === ($webFontPlan['fonts'][1]['weights'] ?? null), 'web-font detection parses :wght@ axis weights');
$assert('Oswald' === ($webFontPlan['roles']['heading'] ?? null), 'web-font detection maps heading typeface from font-family declaration');
$assert('Inter' === ($webFontPlan['roles']['body'] ?? null), 'web-font detection maps body typeface from font-family declaration');
$assert('@import url("https://fonts.googleapis.com/css2?family=Oswald:wght@400;500;600;700&family=Inter:wght@400;500;600&display=swap");' === ($webFontPlan['css'] ?? null), 'web-font detection preserves the linked provider request');
$importantWebFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins&family=Quicksand&family=Muli">', 'body{font-family:"Poppins",sans-serif}h2{font-family:"Quicksand" !important}.menu{font-family:"Muli" !IMPORTANT}');
$assert(array('Muli', 'Poppins', 'Quicksand') === array_column($importantWebFontPlan['fonts'] ?? array(), 'family'), 'web-font detection strips CSS important priority from family names');
$assert(array('heading' => 'Quicksand', 'body' => 'Poppins') === ($importantWebFontPlan['roles'] ?? null), 'web-font role discovery strips CSS important priority from family names');

$mixedFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap">',
    'body{font-family:system-ui,sans-serif}h1{font-family:Inter,sans-serif}.custom{font-family:"Acme Custom",serif}.invalid{font-family:var(--missing),inherit}'
);
$assert(array(array('family' => 'Inter', 'weights' => array(400, 700))) === ($mixedFontPlan['fonts'] ?? null), 'Google font materialization remains provider-backed across mixed Google, system, custom, and invalid CSS families');
$assert('@import url("https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap");' === ($mixedFontPlan['css'] ?? null), 'mixed CSS family usage cannot add unbacked families to the Google Fonts request');
$assert(array('heading' => 'Inter') === ($mixedFontPlan['roles'] ?? null), 'mixed CSS family roles retain the provider-backed Google family and omit system, custom, and invalid families');

$importedWebFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '',
    '@import url(\'https://fonts.googleapis.com/css2?family=EB+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400;1,600&family=Noto+Sans+JP:wght@400;500;700&display=swap\'); body{font-family:"Noto Sans JP",sans-serif}h1{font-family:"EB Garamond",serif}'
);
$assert(array('EB Garamond', 'Noto Sans JP') === array_column($importedWebFontPlan['fonts'] ?? array(), 'family'), 'web-font detection captures families declared only by a CSS import');
$assert(array(400, 500, 600, 700) === ($importedWebFontPlan['fonts'][0]['weights'] ?? null), 'CSS-imported web-font detection preserves italic axis tuple weights');
$assert(array(400, 500, 700) === ($importedWebFontPlan['fonts'][1]['weights'] ?? null), 'CSS-imported web-font detection preserves repeated family weights');
$assert(str_contains((string) ($importedWebFontPlan['css'] ?? ''), 'family=EB+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400;1,600'), 'CSS-imported web-font materialization retains declared italic face tuples');

$webFontProofPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '',
    '@import url("https://fonts.googleapis.com/css2?family=Inter:ital,wght@0,100..900;1,100..900&display=swap");@import url("https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap");',
    array(array('path' => 'styles/fonts.css', 'content' => '@import url("https://fonts.googleapis.com/css2?family=Inter:ital,wght@0,100..900;1,100..900&display=swap");@import url("https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap");', 'source_hash' => str_repeat('a', 64)))
);
$assert(2 === count($webFontProofPlan['imports'] ?? array()), 'web-font imports retain one deterministic provenance record per source import');
$assert('styles/fonts.css' === ($webFontProofPlan['imports'][0]['provenance']['source_path'] ?? null), 'web-font import proof retains the source stylesheet path');
$assert(str_repeat('a', 64) === ($webFontProofPlan['imports'][0]['provenance']['source_hash'] ?? null), 'web-font import proof retains the source stylesheet hash');
$assert(4 === count($webFontProofPlan['face_records'] ?? array()), 'web-font imports resolve static and variable declared faces without Cartesian style expansion');
$assert(2 === count(array_filter($webFontProofPlan['face_records'] ?? array(), static fn (array $face): bool => array('kind' => 'range', 'min' => 100, 'max' => 900) === ($face['weight'] ?? null))), 'variable web-font faces retain typed weight ranges');
$assert(4 === count($webFontProofPlan['receipts'] ?? array()) && 4 === count($webFontProofPlan['browser_readiness']['receipt_refs'] ?? array()), 'web-font proof retains durable face receipt references for browser readiness');
$assert(hash('sha256', (string) ($webFontProofPlan['stylesheets'][0]['content'] ?? '')) === ($webFontProofPlan['stylesheets'][0]['expected_content_hash'] ?? null), 'web-font stylesheet carries an expected content hash');
$assert('blocks-engine/webfont-materialization/v1' === ($webFontProofPlan['webfont_contract']['schema'] ?? null), 'web-font materialization emits the shared versioned consumer contract');
$firstWebFontSource = $webFontProofPlan['webfont_contract']['imports'][0]['source'] ?? array();
$assert('css' === ($firstWebFontSource['format'] ?? null) && array_key_exists('expected_digest', $firstWebFontSource) && null === $firstWebFontSource['expected_digest'] && array_key_exists('observed_digest', $firstWebFontSource) && null === $firstWebFontSource['observed_digest'], 'web-font import contract declares downloadable CSS sources with consumer-owned observed digests');
$assert(4 === count($webFontProofPlan['webfont_contract']['faces'] ?? array()) && 4 === count($webFontProofPlan['webfont_contract']['browser_readiness']['required_receipt_ids'] ?? array()), 'web-font contract binds typed faces and browser readiness to durable receipt IDs');
$contractImportsById = array_column($webFontProofPlan['webfont_contract']['imports'] ?? array(), null, 'id');
$assert(($webFontProofPlan['webfont_contract']['faces'][0]['import_id'] ?? null) === ($webFontProofPlan['face_records'][0]['import_ref'] ?? null) && ($webFontProofPlan['webfont_contract']['faces'][0]['sources'][0]['url'] ?? null) === ($contractImportsById[$webFontProofPlan['webfont_contract']['faces'][0]['import_id'] ?? '']['source']['url'] ?? null), 'legacy face records are an explicit contract projection with downloadable face sources');
$assert(($webFontProofPlan['webfont_contract']['receipts'][0]['id'] ?? null) === ($webFontProofPlan['receipts'][0]['id'] ?? null) && ($webFontProofPlan['webfont_contract']['browser_readiness']['required_receipt_ids'] ?? null) === ($webFontProofPlan['browser_readiness']['receipt_refs'] ?? null), 'legacy receipts and readiness are equivalent compatibility projections of the shared contract');
$svgConsumerPlan = (new FontMaterializationPlanBuilder())->withSvgConsumers($webFontProofPlan, array(array('source' => 'inline-svg', 'path' => 'assets/materialized-svg/fixture-37.svg', 'target_path' => 'assets/website/materialized-svg/fixture-37.svg', 'mime_type' => 'image/svg+xml', 'content' => '<svg><text font-family="Inter, sans-serif">Fixture 37</text></svg>'), array('source' => 'inline-svg', 'path' => 'assets/materialized-svg/icon.svg', 'target_path' => 'assets/website/materialized-svg/icon.svg', 'mime_type' => 'image/svg+xml', 'content' => '<svg><path d="M0 0"/></svg>')));
$svgConsumers = $svgConsumerPlan['webfont_contract']['svg_consumers'] ?? array();
$receiptFaces = array_column($svgConsumerPlan['webfont_contract']['receipts'] ?? array(), 'face_id', 'id');
$assert(1 === count($svgConsumers) && 'assets/materialized-svg/fixture-37.svg' === ($svgConsumers[0]['source_path'] ?? null) && 'assets/website/materialized-svg/fixture-37.svg' === ($svgConsumers[0]['write_path'] ?? null) && true === ($svgConsumers[0]['required'] ?? null) && array() !== ($svgConsumers[0]['face_ids'] ?? array()) && ($svgConsumers[0]['face_ids'] ?? array()) === array_values(array_unique($svgConsumers[0]['face_ids'] ?? array())), 'fixture 37 Inter SVG emits one canonical typed webfont consumer while non-text SVGs emit none');
$assert(($svgConsumers[0]['face_ids'] ?? array()) === array_values(array_map(static fn(string $receiptId): string => (string) ($receiptFaces[$receiptId] ?? ''), $svgConsumers[0]['receipt_ids'] ?? array())), 'fixture 37 multi-face SVG consumer preserves every face-to-receipt pair index-for-index.');
$projectedSvgConsumerPlan = (new FontMaterializationPlanBuilder())->withSvgConsumers($webFontProofPlan, array(array('source' => 'inline-svg', 'path' => 'assets/materialized-svg/fixture-37.svg', 'target_path' => 'wp-content/themes/example/assets/fixture-37.svg', 'mime_type' => 'image/svg+xml', 'content' => '<svg><text font-family="Inter, sans-serif">Fixture 37</text></svg>')));
$projectedSvgConsumer = $projectedSvgConsumerPlan['webfont_contract']['svg_consumers'][0] ?? array();
$assert(($svgConsumers[0]['source_path'] ?? null) === ($projectedSvgConsumer['source_path'] ?? null) && ($svgConsumers[0]['pre_transform_payload_hash'] ?? null) === ($projectedSvgConsumer['pre_transform_payload_hash'] ?? null) && ($svgConsumers[0]['write_path'] ?? null) !== ($projectedSvgConsumer['write_path'] ?? null), 'SVG consumer write intent may be projected downstream without changing source identity or payload hash.');
$assertRejectsSvgConsumer = static function (array $contract, string $message) use ($assert): void { try { FontMaterializationPlanBuilder::assertWebFontContract($contract, array(array('path' => 'assets/materialized-svg/fixture-37.svg', 'target_path' => 'assets/website/materialized-svg/fixture-37.svg', 'content' => '<svg><text font-family="Inter, sans-serif">Fixture 37</text></svg>'))); } catch (\InvalidArgumentException) { return; } $assert(false, $message); };
$invalidSvgConsumer = $svgConsumerPlan['webfont_contract']; $invalidSvgConsumer['svg_consumers'][0]['face_ids'][] = 'unknown-face'; $assertRejectsSvgConsumer($invalidSvgConsumer, 'webfont contract rejects unknown SVG consumer faces');
$staleSvgConsumer = $svgConsumerPlan['webfont_contract']; $staleSvgConsumer['svg_consumers'][0]['pre_transform_payload_hash'] = str_repeat('0', 64); $assertRejectsSvgConsumer($staleSvgConsumer, 'webfont contract rejects stale SVG consumer payload hashes');
$duplicateSvgConsumer = $svgConsumerPlan['webfont_contract']; $duplicateSvgConsumer['svg_consumers'][] = $duplicateSvgConsumer['svg_consumers'][0]; $assertRejectsSvgConsumer($duplicateSvgConsumer, 'webfont contract rejects duplicate or noncanonical SVG consumer arrays');
$noncanonicalSvgConsumer = $svgConsumerPlan['webfont_contract']; $noncanonicalSvgConsumer['svg_consumers'][0]['face_ids'] = array_reverse($noncanonicalSvgConsumer['svg_consumers'][0]['face_ids']); $assertRejectsSvgConsumer($noncanonicalSvgConsumer, 'webfont contract rejects noncanonical SVG consumer reference arrays');
$deduplicatedWebFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('', '', array(
    array('path' => 'styles/a.css', 'content' => '@import url("https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap");', 'source_hash' => str_repeat('b', 64)),
    array('path' => 'styles/b.css', 'content' => '@import url("https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap");', 'source_hash' => str_repeat('b', 64)),
));
$assert(1 === count($deduplicatedWebFontPlan['webfont_contract']['imports'] ?? array()) && 2 === count($deduplicatedWebFontPlan['webfont_contract']['faces'] ?? array()), 'repeated stylesheet references with the same source hash and href produce one deduplicated Inter import and face set');
$unsupportedWebFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('', '@import url("https://fonts.example.test/brand.css");');
$assert('webfont_import_unsupported_provider' === ($unsupportedWebFontPlan['diagnostics'][0]['code'] ?? null), 'unsupported web-font imports retain a reason-coded diagnostic');
$assert('unsupported' === ($unsupportedWebFontPlan['webfont_contract']['imports'][0]['state'] ?? null) && 'webfont_import_unsupported_provider' === ($unsupportedWebFontPlan['webfont_contract']['imports'][0]['diagnostics'][0]['code'] ?? null) && array() === ($unsupportedWebFontPlan['webfont_contract']['faces'] ?? null), 'zero-face web-font contracts retain required import diagnostics');

$directFaceCss = '@font-face{font-family:"Festival Display";font-style:italic;font-weight:700;src:url("https://cdn.example.test/fonts/festival-display.woff2") format("woff2")}h1{font-family:"Festival Display",serif}body{font-family:"Unproven Sans",sans-serif}';
$directFacePlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('', $directFaceCss, array(array('path' => 'styles/typography.css', 'content' => $directFaceCss, 'source_hash' => str_repeat('d', 64))));
$assert(array(array('family' => 'Festival Display', 'weights' => array(700))) === ($directFacePlan['fonts'] ?? null) && 'Festival Display' === ($directFacePlan['roles']['heading'] ?? null) && ! isset($directFacePlan['roles']['body']), 'source-proven direct font faces materialize their family and matching role without CSS-only families');
$assert('@font-face{font-family:"Festival Display";font-style:italic;font-weight:700;src:url("https://cdn.example.test/fonts/festival-display.woff2");}' === ($directFacePlan['css'] ?? null), 'direct font materialization emits only the typed font-face declaration');
$directContract = $directFacePlan['webfont_contract'] ?? array();
$assert('direct' === ($directContract['imports'][0]['provider'] ?? null) && 'font' === ($directContract['imports'][0]['source']['format'] ?? null) && 'https://cdn.example.test/fonts/festival-display.woff2' === ($directContract['faces'][0]['sources'][0]['url'] ?? null) && 'styles/typography.css' === ($directContract['imports'][0]['provenance']['source_path'] ?? null) && 'css:@font-face(1)' === ($directContract['imports'][0]['provenance']['selector'] ?? null), 'direct font faces retain typed source URL and source provenance in the materialization contract');
$directMaterializationPlan = ( new MaterializationPlanBuilder() )->fromCompiledSite(array('theme' => array('static_css' => $directFaceCss, 'font_css_sources' => array(array('path' => 'styles/typography.css', 'content' => $directFaceCss, 'source_hash' => str_repeat('d', 64))))));
$assert('@font-face{font-family:"Festival Display";font-style:italic;font-weight:700;src:url("https://cdn.example.test/fonts/festival-display.woff2");}' . "\n" === ($directMaterializationPlan['theme']['font_materialization']['stylesheets'][0]['content'] ?? null), 'materialization plan carries the direct font declaration as its standalone stylesheet asset');
$eligibleDirectFaceCss = '@font-face{font-family:Eligible Woff;src:url("https://cdn.example.test/fonts/eligible.woff?download=1")}@font-face{font-family:Eligible Woff2;src:url("https://cdn.example.test:443/fonts/eligible.WOFF2#face")}';
$eligibleDirectFacePlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('', $eligibleDirectFaceCss);
$eligibleDirectFaceUrls = array_column(array_map(static fn (array $import): array => $import['source'] ?? array(), $eligibleDirectFacePlan['webfont_contract']['imports'] ?? array()), 'url');
$expectedEligibleDirectFaceUrls = array('https://cdn.example.test/fonts/eligible.woff?download=1', 'https://cdn.example.test:443/fonts/eligible.WOFF2#face');
sort($eligibleDirectFaceUrls, SORT_STRING); sort($expectedEligibleDirectFaceUrls, SORT_STRING);
$assert($expectedEligibleDirectFaceUrls === $eligibleDirectFaceUrls && 2 === count($eligibleDirectFacePlan['webfont_contract']['faces'] ?? array()), 'HTTPS WOFF and WOFF2 direct faces with implicit or explicit port 443 retain the typed materialization contract');
foreach (array(
    'http://cdn.example.test/fonts/insecure.woff2',
    'https://user:password@cdn.example.test/fonts/credentials.woff2',
    'https://cdn.example.test:8443/fonts/nonstandard-port.woff2',
    'https://cdn.example.test/fonts/not-a-font.ttf',
    'https://',
) as $ineligibleDirectFaceUrl) {
    $ineligibleDirectFaceCss = '@font-face{font-family:Ineligible;src:url("' . $ineligibleDirectFaceUrl . '")}';
    $ineligibleDirectFacePlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('', $ineligibleDirectFaceCss);
    $assert(array() === ($ineligibleDirectFacePlan['webfont_contract']['imports'] ?? null) && array() === ($ineligibleDirectFacePlan['webfont_contract']['faces'] ?? null), 'direct face eligibility rejects ' . $ineligibleDirectFaceUrl);
}

$rangeFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Crimson+Pro:ital,wght@0,300..900;1,300..900&amp;family=JetBrains+Mono:wght@400&amp;display=swap"></head>',
    'body { font-family: "Crimson Pro", Georgia, serif; } .mono { font-family: "JetBrains Mono", monospace; }'
);
$assert(array(300, 400, 500, 600, 700, 800, 900) === ($rangeFontPlan['fonts'][0]['weights'] ?? null), 'web-font detection expands css2 font-weight ranges');
$assert(str_contains((string) ($rangeFontPlan['css'] ?? ''), 'family=Crimson+Pro:ital,wght@0,300..900;1,300..900'), 'web-font detection preserves linked italic and ranged axes');
$assert(1 === count(array_filter($rangeFontPlan['face_records'] ?? array(), static fn (array $face): bool => 'italic' === ($face['style'] ?? null))), 'linked web-font contracts retain declared italic faces');

// Legacy css (v1) link syntax with `|`-separated families and comma weight lists.
$legacyFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Roboto:400,700|Lora">',
    ''
);
$assert(array('Lora', 'Roboto') === array_map(static fn (array $font): string => (string) $font['family'], $legacyFontPlan['fonts'] ?? array()), 'web-font detection handles legacy css family pipes');
$assert(array(400, 700) === ($legacyFontPlan['fonts'][1]['weights'] ?? null), 'web-font detection parses legacy comma weight lists');
$malformedLegacyFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Raleway:300|400">',
    ''
);
$assert(array(array('family' => 'Raleway', 'weights' => array(300))) === ($malformedLegacyFontPlan['fonts'] ?? null), 'web-font detection rejects numeric legacy pipe tokens as font families');

// Web-font sources flow through the full materialization plan theme contract.
$webFontMaterializationPlan = ( new MaterializationPlanBuilder() )->fromCompiledSite(array(
    'theme' => array(
        'font_link_html' => $webFontHtml,
        'static_css'     => $webFontCss,
    ),
));
$assert('Oswald' === ($webFontMaterializationPlan['theme']['font_materialization']['roles']['heading'] ?? null), 'materialization plan materializes heading font from web-font sources');

// CSS custom-property (var()) font-families resolve to their concrete typeface.
// Sources frequently apply fonts through `var(--font-body)` defined in :root.
// An unresolved `var(--font-body)` token must never reach the Google Fonts
// request: it is not a real family and corrupts the css2 endpoint (HTTP 400),
// which drops every linked font and renders the system fallback. The resolver
// must expand the variable to its real family and assign roles accordingly.
$varFontHtml = '<head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;700&amp;family=Lora:wght@400;500&amp;display=swap"></head>';
$varFontCss  = ":root{--font-disp:'Playfair Display',Georgia,serif;--font-body:'Lora',Georgia,serif;}body{font-family:var(--font-body);}h1,h2,h3{font-family:var(--font-disp);}";
$varFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources($varFontHtml, $varFontCss);
$varFontFamilies = array_map(static fn (array $font): string => (string) $font['family'], $varFontPlan['fonts'] ?? array());
$assert(array('Lora', 'Playfair Display') === $varFontFamilies, 'var() font-family resolves to concrete families and emits no var token family');
$assert('Lora' === ($varFontPlan['roles']['body'] ?? null), 'var() body font-family resolves to its defined typeface');
$assert('Playfair Display' === ($varFontPlan['roles']['heading'] ?? null), 'var() heading font-family resolves to its defined typeface');
$assert(! str_contains((string) ($varFontPlan['css'] ?? ''), 'var('), 'materialized google fonts css carries no unresolved var() token');
$assert(! str_contains((string) ($varFontPlan['css'] ?? ''), '%28'), 'materialized google fonts css carries no encoded parenthesis family');

// An unresolvable var() (no :root definition, no fallback) must be dropped, not
// emitted as a bogus family that would break the linked Google Fonts request.
$unresolvedVarPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:wght@400&display=swap"></head>',
    'body{font-family:var(--font-undefined);}'
);
$assert(array('Lora') === array_map(static fn (array $font): string => (string) $font['family'], $unresolvedVarPlan['fonts'] ?? array()), 'unresolvable var() font-family is dropped from materialized fonts');
$assert(! str_contains((string) ($unresolvedVarPlan['css'] ?? ''), 'var('), 'unresolvable var() never reaches the materialized google fonts css');

// Typography/web-font parity diagnostic (semantic-parity finding family).
$semanticFindings = static function (array $result): array {
    return $result['source_reports']['semantic_parity']['findings'] ?? array();
};
$findingsByCode = static function (array $findings, string $code): array {
    return array_values(array_filter($findings, static fn (array $finding): bool => ($finding['code'] ?? '') === $code));
};

// Negative: a heading family declared in CSS registers as theme.json typography,
// so it is represented and must not surface typography_font_family_dropped.
$droppedHeadingFontResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><style>h1,h2{font-family:"Display Custom",sans-serif}</style></head><body><main><h1>Heading</h1><p>Copy</p></main></body></html>',
    array()
)->toArray();
$droppedHeadingFindings = $findingsByCode($semanticFindings($droppedHeadingFontResult), 'typography_font_family_dropped');
$assert(array() === $droppedHeadingFindings, 'CSS-declared heading family that registers as theme.json typography emits no typography_font_family_dropped finding');

// Positive: a web-font family linked from a non-materializing provider surfaces web_font_not_materialized.
$nonMaterializedLinkResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><link rel="stylesheet" href="https://use.typekit.net/css?family=Brand+Face:wght@400;700"></head><body><main><h1>Heading</h1></main></body></html>',
    array()
)->toArray();
$nonMaterializedFindings = $findingsByCode($semanticFindings($nonMaterializedLinkResult), 'web_font_not_materialized');
$assert(array() !== $nonMaterializedFindings, 'non-materializing linked web-font emits web_font_not_materialized finding');
$assert('Brand Face' === ($nonMaterializedFindings[0]['font_family'] ?? null), 'web_font_not_materialized finding records the linked family generically');
$assert(str_contains((string) ($nonMaterializedFindings[0]['source_snippet'] ?? ''), '<link'), 'web_font_not_materialized finding carries the source link snippet');

// Negative: a font that materializes (Google Fonts link + matching css) must NOT produce any typography finding.
$materializedFontResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Display+Custom:wght@400;700&display=swap"></head><body><main><h1>Heading</h1></main></body></html>',
    array('static_css' => 'h1,h2,h3{font-family:"Display Custom",sans-serif}')
)->toArray();
$materializedTypographyFindings = array_filter(
    $semanticFindings($materializedFontResult),
    static fn (array $finding): bool => in_array($finding['code'] ?? '', array('typography_font_family_dropped', 'web_font_not_materialized'), true)
);
$assert(array() === $materializedTypographyFindings, 'materialized web-font produces no typography parity finding');

// Negative: a base/body family without a provider source still registers as a
// theme.json family from the CSS declaration, so it is not a typography drop.
// Materialization remains provider-backed and must not invent a Google font.
$inlineBodyFontResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><style>body{font-family:"Brand Sans",sans-serif}</style></head><body><main><h1>Heading</h1><p>Copy</p></main></body></html>',
    array()
)->toArray();
$inlineBodyDropped = $findingsByCode($semanticFindings($inlineBodyFontResult), 'typography_font_family_dropped');
$assert(array() === $inlineBodyDropped, 'inline <style> base/body font-family that registers as theme.json typography is not reported dropped');
$inlineBodyPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<head><style>body{font-family:"Brand Sans",sans-serif}</style></head>',
    ''
);
$assert(! array_key_exists('fonts', $inlineBodyPlan), 'inline <style> base/body font-family is not materialized without a provider source');
$assert(! array_key_exists('roles', $inlineBodyPlan), 'unbacked inline body family is omitted from materialized roles');

// Negative: a heading-only font in an inline <style> block registers as a
// theme.json family from that declaration, so it is represented.
$inlineHeadingOnlyResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><style>h1,h2{font-family:"Display Custom",sans-serif}</style></head><body><main><h1>Heading</h1></main></body></html>',
    array()
)->toArray();
$inlineHeadingOnlyDropped = $findingsByCode($semanticFindings($inlineHeadingOnlyResult), 'typography_font_family_dropped');
$assert(array() === $inlineHeadingOnlyDropped, 'inline <style> heading-only font that registers as theme.json typography is not reported dropped');

// Positive: an inline heading style attribute is not a CSS rule, so it does not
// register as a theme.json family and remains a reported drop when unmaterialized.
$inlineHeadingStyleResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head></head><body><main><h1 style="font-family:&quot;Display Custom&quot;,sans-serif">Heading</h1></main></body></html>',
    array()
)->toArray();
$inlineHeadingStyleDropped = $findingsByCode($semanticFindings($inlineHeadingStyleResult), 'typography_font_family_dropped');
$assert(array() !== $inlineHeadingStyleDropped, 'inline heading style font-family without a CSS rule or provider is reported dropped');
$assert('Display Custom' === ($inlineHeadingStyleDropped[0]['font_family'] ?? null), 'inline heading style drop records the font family generically');
$assert('heading' === ($inlineHeadingStyleDropped[0]['font_role'] ?? null), 'inline heading style drop carries the heading role');
$assert('typography_font_family_dropped' === ($inlineHeadingStyleDropped[0]['reason_code'] ?? null), 'typography finding carries stable reason_code');
$assert('none' === ($inlineHeadingStyleDropped[0]['observed_block'] ?? null), 'dropped typography finding records explicit none observed_block');

// Enrichment: every semantic-parity finding (landmark/navigation) carries source_snippet, observed_block, and reason_code.
$underSpecifiedResult = ( new HtmlTransformer() )->transform(
    '<body><header><nav><span>Menu</span></nav></header><main><p>Copy</p></main></body>',
    array()
)->toArray();
$semanticParityFindings = $semanticFindings($underSpecifiedResult);
$assert(array() !== $semanticParityFindings, 'navigation/landmark drop produces semantic-parity findings');
foreach ( $semanticParityFindings as $finding ) {
    $assert(isset($finding['reason_code']) && '' !== (string) $finding['reason_code'], 'semantic-parity finding carries reason_code');
    $assert(isset($finding['source_snippet']) && '' !== (string) $finding['source_snippet'], 'semantic-parity finding carries source_snippet');
    $assert(isset($finding['observed_block']), 'semantic-parity finding carries observed_block');
}
$navMissingFindings = $findingsByCode($semanticParityFindings, 'navigation_menu_missing');
$assert(array() !== $navMissingFindings, 'navigation_menu_missing finding is emitted for unrepresented nav');
$assert(str_contains((string) ($navMissingFindings[0]['source_snippet'] ?? ''), '<nav'), 'navigation_menu_missing finding source_snippet contains the source nav markup');

fwrite(STDOUT, "typography contract passed.\n");
