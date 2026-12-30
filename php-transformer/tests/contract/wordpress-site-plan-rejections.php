<?php
declare(strict_types=1);

/**
 * The strict site plan validator rejects a plan whose stylesheet scopes,
 * stylesheet instances, asset writes, write payloads, page routes, template part
 * references or reporting summary disagree with the code that produces them.
 * Placement mismatches are reported instead of rejecting the plan.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$shell = static fn (string $head, string $main): string => '<!doctype html><html><head><link rel="stylesheet" href="site.css">' . $head . '</head><body><header class="site-header"><nav><a href="index.html">Home</a> <a href="about.html">About</a></nav></header><main>' . $main . '</main><footer class="site-footer"><p>Footer text</p></footer></body></html>';
$artifact = array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $shell('', '<h1>Home</h1><p>Welcome home.</p><img src="photo.png" alt="A photo">'),
    'about.html' => $shell('<link rel="stylesheet" href="about.css">', '<h1 class="about-title">About</h1><p>About us.</p>'),
    'site.css' => 'body{margin:0}.site-header{color:#333}.site-footer{color:#666}',
    'about.css' => '.about-title{color:#c00}',
    'photo.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='),
));
$plan = ( new ArtifactCompiler() )->compile($artifact)->toArray()['source_reports']['wordpress_site_plan'] ?? null;
$assert(is_array($plan), 'The fixture compiles to a site plan.');
WordPressSitePlan::assertValid($plan);

$asset = static fn (array $plan, string $target): int => (int) array_search($target, array_column($plan['assets'], 'target_path'), true);
$about = $asset($plan, 'assets/about.css');
$site = $asset($plan, 'assets/site.css');
$photo = $asset($plan, 'assets/photo.png');
$assert('page' === ($plan['assets'][$about]['scopes'][0]['kind'] ?? null) && array() !== ($plan['assets'][$site]['stylesheet_instances'] ?? array()) && 'media_library' === $plan['assets'][$photo]['destination'], 'The fixture has a page-scoped stylesheet, stylesheet instances and a media library image.');
$write = static fn (array $plan, string $target): int => (int) array_search($target, array_column($plan['writes'], 'target_path'), true);
$partReference = '/<!-- wp:template-part \{"slug":"header"[^}]*\} \/-->\n?/';
$replaceHeader = static function (array $plan, string $replacement) use ($write, $partReference): array {
    $index = (int) array_search('index', array_column($plan['templates'], 'slug'), true);
    $plan['templates'][$index]['canonical_block_markup'] = (string) preg_replace($partReference, $replacement, $plan['templates'][$index]['canonical_block_markup'], 1);
    $plan['templates'][$index]['content_hash'] = WordPressSitePlan::contentHash($plan['templates'][$index]['canonical_block_markup']);
    $target = $write($plan, 'templates/index.html');
    $plan['writes'][$target]['payload']['data'] = $plan['templates'][$index]['canonical_block_markup'];
    $plan['writes'][$target]['payload_hash'] = WordPressSitePlan::contentHash($plan['templates'][$index]['canonical_block_markup']);
    return $plan;
};
$assert(1 === preg_match($partReference, $plan['templates'][(int) array_search('index', array_column($plan['templates'], 'slug'), true)]['canonical_block_markup']), 'The index template places the shared header.');

$cases = array(
    'stylesheet without scopes' => array(static function (array $plan) use ($about): array { $plan['assets'][$about]['scopes'] = array(); return $plan; }, 'WordPress site plan asset scopes must be a nonempty array.'),
    'unknown scope kind' => array(static function (array $plan) use ($about): array { $plan['assets'][$about]['scopes'][0]['kind'] = 'site'; return $plan; }, 'WordPress site plan asset scope is invalid.'),
    'global scope with page fields' => array(static function (array $plan) use ($site): array { $plan['assets'][$site]['scopes'] = array(array('kind' => 'global', 'source_path' => 'index.html')); return $plan; }, 'A global asset scope cannot declare page fields.'),
    'page scope missing a field' => array(static function (array $plan) use ($about): array { unset($plan['assets'][$about]['scopes'][0]['front_page']); return $plan; }, 'A page asset scope is structurally invalid.'),
    'page scope for another route' => array(static function (array $plan) use ($about): array { $plan['assets'][$about]['scopes'][0]['route_path'] = 'elsewhere'; return $plan; }, sprintf('An asset scope does not match its canonical document: scope %s; document scope %s.', json_encode(array_replace($plan['assets'][$about]['scopes'][0], array('route_path' => 'elsewhere')), JSON_UNESCAPED_SLASHES), json_encode($plan['assets'][$about]['scopes'][0], JSON_UNESCAPED_SLASHES))),
    'image with scopes' => array(static function (array $plan) use ($photo): array { $plan['assets'][$photo]['scopes'] = array(array('kind' => 'global')); return $plan; }, 'Only stylesheet assets may declare runtime scopes.'),
    'image with stylesheet instances' => array(static function (array $plan) use ($photo, $site): array { $plan['assets'][$photo]['stylesheet_instances'] = $plan['assets'][$site]['stylesheet_instances']; return $plan; }, 'Only stylesheet resources may declare ordered instances.'),
    'instance for an unknown document' => array(static function (array $plan) use ($site): array { $plan['assets'][$site]['stylesheet_instances'][0]['source_path'] = 'missing.html'; return $plan; }, 'Stylesheet instance must identify a canonical document, order and conditions.'),
    'two instances at one position' => array(static function (array $plan) use ($site): array { $plan['assets'][$site]['stylesheet_instances'][] = $plan['assets'][$site]['stylesheet_instances'][0]; return $plan; }, 'Two stylesheet instances claim one document position.'),
    'theme asset without its write' => array(static function (array $plan) use ($write): array { array_splice($plan['writes'], $write($plan, 'assets/about.css'), 1); return $plan; }, 'WordPress site plan asset lacks a write.'),
    'reference to an undeclared template part' => array(static fn (array $plan): array => $replaceHeader($plan, '<!-- wp:template-part {"slug": "missing-header"} /-->'), 'WordPress site plan contains an undeclared template part reference.'),
    'duplicate template part slug' => array(static function (array $plan): array {
        $plan['template_parts'][] = $plan['template_parts'][0];
        return $plan;
    }, 'WordPress site plan has colliding template part slugs: ' . $plan['template_parts'][0]['slug'] . '.'),
    'unsafe template part slug' => array(static function (array $plan): array {
        $part = &$plan['template_parts'][0];
        $part['slug'] = '../header';
        $part['reconciliation_identity'] = WordPressSitePlan::identity('template-part', $part['source_path'], 'parts/../header.html');
        return $plan;
    }, 'WordPress site plan template part slug is invalid.'),
    'unsafe template target path' => array(static function (array $plan): array {
        $plan['templates'][0]['target_path'] = 'templates/../index.html';
        return $plan;
    }, 'WordPress site plan template is structurally invalid.'),
    'write whose payload no longer matches its hash' => array(static function (array $plan) use ($write): array { $plan['writes'][$write($plan, 'assets/site.css')]['payload']['data'] .= '.x{}'; return $plan; }, 'WordPress site plan write has a stale payload hash or invalid structure.'),
    'base64 write that does not decode' => array(static function (array $plan) use ($write): array {
        $target = $write($plan, 'assets/photo.png');
        $plan['writes'][$target]['payload'] = array('encoding' => 'base64', 'data' => '*not base64*');
        $plan['writes'][$target]['payload_hash'] = WordPressSitePlan::contentHash('*not base64*');
        return $plan;
    }, 'WordPress site plan write has invalid base64 payload.'),
    'reference write without a reference' => array(static function (array $plan) use ($write): array { $plan['writes'][$write($plan, 'assets/photo.png')]['payload'] = array('encoding' => 'reference'); return $plan; }, 'WordPress site plan write has an invalid payload reference.'),
    'page route whose slug disagrees with its path' => array(static function (array $plan): array { $about = (int) array_search('about.html', array_column($plan['pages'], 'source_path'), true); $plan['pages'][$about]['route']['slug'] = 'elsewhere'; return $plan; }, 'WordPress site plan page route is invalid.'),
    'page route not derived from its source' => array(static function (array $plan): array { $about = (int) array_search('about.html', array_column($plan['pages'], 'source_path'), true); $plan['pages'][$about]['route'] = array('path' => '/elsewhere', 'parent_path' => '/', 'slug' => 'elsewhere'); return $plan; }, 'WordPress site plan page route is invalid.'),
    'reporting summary missing a page' => array(static function (array $plan): array { array_pop($plan['reporting']['source_documents']); return $plan; }, 'WordPress site plan source document summaries do not match materialized documents.'),
    'reporting metric that is not a count' => array(static function (array $plan): array { $plan['reporting']['metrics']['fallback_count'] = '0'; return $plan; }, 'WordPress site plan reporting metric is invalid.'),
    'empty diagnostic code' => array(static function (array $plan): array { $plan['reporting']['diagnostic_codes'][] = ''; return $plan; }, 'WordPress site plan diagnostic linkage is invalid.'),
);
foreach ($cases as $name => [$mutate, $expected]) {
    $error = null;
    try {
        WordPressSitePlan::assertValid($mutate($plan));
    } catch (InvalidArgumentException $caught) {
        $error = $caught->getMessage();
    }
    $assert($expected === $error, "A plan with a {$name} is rejected: expected '{$expected}', got " . var_export($error, true) . '.');
}

$bindingFindings = static fn (array $plan): array => array_values(array_filter($plan['diagnostics'], static fn (array $diagnostic): bool => WordPressSitePlan::TEMPLATE_PART_BINDING_MISMATCH === ($diagnostic['code'] ?? null)));
$unboundHeader = $plan;
$header = (int) array_search('header', array_column($plan['template_parts'], 'slug'), true);
$unboundHeader['template_parts'][$header]['placement']['template_slugs'] = array_values(array_diff($plan['template_parts'][$header]['placement']['template_slugs'], array('index')));
foreach (array(
    'bound template without its part' => array($replaceHeader($plan, ''), 0, 1, true),
    'part referenced by an unbound template' => array($unboundHeader, 1, 0, false),
) as $name => [$candidate, $references, $allowed, $expected]) {
    $reported = WordPressSitePlan::withTemplatePartBindingFindings($candidate);
    $assert(array(array(
        'code' => WordPressSitePlan::TEMPLATE_PART_BINDING_MISMATCH,
        'severity' => 'error',
        'unit' => 'template',
        'message' => 'Template index has a placement mismatch for template part header.',
        'template_slug' => 'index',
        'part_slug' => 'header',
        'area' => 'header',
        'reference_count' => $references,
        'allowed_reference_count' => $allowed,
        'expected' => $expected,
    )) === $bindingFindings($reported), "The report identifies the {$name} mismatch.");
    $assert('success_with_warnings' === $reported['quality']['status'] && $reported['quality']['pass'], 'A placement error counts against quality without making the plan unusable.');
    $assert($candidate['templates'] === $reported['templates'] && $candidate['writes'] === $reported['writes'], 'Reporting does not change the compiled templates or writes.');
    $saved = json_decode(json_encode($reported, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    $resolved = (new WordPressSitePlanResolver())->resolve($saved, array('theme_uri' => 'https://example.test/wp-content/themes/demo'));
    $assert($bindingFindings($reported) === $bindingFindings($resolved), 'Consumer resolution accepts the saved plan and keeps the finding.');
}

// A captured index surface replaces the generated template, but the shared
// shell placement still names index. Both compiler paths keep the capture.
unset($artifact['files']['photo.png']);
$artifact['files']['index.html'] = $shell('', '<h1>Home</h1><p>Welcome home.</p>');
$artifact['files'][] = array(
    'path' => 'listing.html',
    'content' => '<main><h1>Captured listing</h1><p>Listing content.</p></main>',
    'metadata' => array('template_surface' => array(
        'schema' => 'blocks-engine/template-surface/v1',
        'role' => 'archive',
        'slug' => 'index',
        'logical_surface_id' => 'archive:index',
        'responsive_variant_id' => 'default',
    )),
);
$compiler = new ArtifactCompiler();
$whole = $compiler->compile($artifact)->toArray();
$shared = $compiler->prepareShared($artifact);
$staged = $compiler->compose($shared, $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared)))->toArray();
$wholePlan = $whole['source_reports']['wordpress_site_plan'] ?? null;
$assert(is_array($wholePlan) && $wholePlan === ($staged['source_reports']['wordpress_site_plan'] ?? null), 'Whole and staged compilation produce the same plan with placement findings.');
$findings = $bindingFindings($wholePlan);
$assert(array() !== $findings && $findings === $bindingFindings($whole) && $findings === $bindingFindings($staged), 'Both results expose the same placement findings as the plan.');
$assert('success_with_warnings' === $whole['status'] && $whole['status'] === $staged['status'] && !isset($whole['source_reports']['wordpress_site_plan_diagnostics']), 'Placement errors degrade compile quality without being classified as plan failures.');
$templates = array_column($wholePlan['templates'], 'canonical_block_markup', 'slug');
$assert(str_contains($templates['index'], 'Captured listing') && !str_contains($templates['index'], 'wp:template-part'), 'The captured template keeps its compiled markup without the shared shell.');
$reprojected = (new WordPressSitePlan())->fromResult($whole);
$assert($findings === $bindingFindings($reprojected), 'Reprojecting a terminal result does not duplicate the findings.');

echo "wordpress-site-plan-rejections contract passed\n";
