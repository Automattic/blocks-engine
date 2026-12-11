<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentScripts;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PageStylesheets;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

function add_action(string $hook, mixed $callback, int $priority = 10): void
{
    if ('wp_enqueue_scripts' === $hook) $GLOBALS['actions'][$priority][] = $callback;
}

function add_filter(...$args): void {}
function remove_action(...$args): void {}
function is_singular(string $type = ''): bool { return isset($GLOBALS['queried_post']) && in_array($type, array('', 'post'), true); }
function is_page(): bool { return false; }
function is_home(): bool { return false; }
function get_queried_object_id(): int { return isset($GLOBALS['queried_post']) ? 42 : 0; }
function get_page_template_slug(int $id): string { return $GLOBALS['queried_post']['template']; }
function get_post_meta(int $id, string $key, bool $single = false): string { return $GLOBALS['queried_post']['identity']; }
function get_post_type(int $id): string { return 'post'; }
function is_front_page(): bool { return $GLOBALS['front_page']; }
function apply_filters(string $hook, mixed $value): mixed { return $value; }
function get_theme_file_uri(string $path): string { return $path; }
function wp_register_style(...$args): void {}
function wp_add_inline_style(...$args): void {}
function wp_add_inline_script(...$args): void {}
function wp_enqueue_style(string $handle, string|false $path = false, array $deps = array(), mixed $version = false, string $media = 'all'): void
{
    $GLOBALS['styles'][$handle] = array($path, $media);
}
function wp_register_script(string $handle, string|false $path): void { $GLOBALS['scripts'][$handle] = $path; }
function wp_enqueue_script(string $handle): void { $GLOBALS['loaded_scripts'][$handle] = $GLOBALS['scripts'][$handle]; }

$head = '<link rel="stylesheet" href="/base.css">';
foreach (array('desktop', 'mobile') as $device) {
    $head .= '<link rel="stylesheet" href="/' . $device . '.css" media="not all" data-blocks-engine-capture-device-style="' . $device . '" data-blocks-engine-capture-source-media="screen">';
}
$document = static function (string $title) use ($head): string {
    return '<!doctype html><html><head><title>' . $title . '</title>'
        . '<style data-blocks-engine-capture-device-visibility>[data-blocks-engine-capture-device-document]{display:none!important}html[data-blocks-engine-capture-selected-document="desktop"] [data-blocks-engine-capture-device-document="desktop"]{display:contents!important}</style>' . $head
        . '<style media="not all" data-blocks-engine-capture-device-style="mobile" data-blocks-engine-capture-source-media="all">.brand{letter-spacing:2px}</style>'
        . '<script data-blocks-engine-capture-device-selection>document.documentElement.dataset.capture = "' . $title . '";</script>'
        . '<script>document.documentElement.dataset.authorScript = "' . $title . '";</script>'
        . '</head><body><header><p class="brand">Example site</p><img src="/logo.png" width="16" height="16" alt="Site logo">'
        . '<div class="picker"><button type="button" aria-expanded="false" aria-controls="details" data-blocks-engine-capture-dialog-trigger="details">Details</button>'
        . '<dialog class="data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown" id="details" data-blocks-engine-capture-dialog-panel="details"><p>Site details</p></dialog></div>'
        . '</header><main><h1>' . $title . '</h1></main>'
        . '<script data-blocks-engine-capture-device-body>document.body.dataset.capture = "' . $title . '";</script></body></html>';
};
$files = array(
    'index.html' => str_replace(array('</head>', '<main>'), array('<link rel="stylesheet" href="/entry-content.css"><link rel="stylesheet" href="/notice.css"></head>', '<main class="entry-content notice-body">'), $document('Home')),
    // The same file can be unconditional on one capture and gated on another.
    'about.html' => str_replace(array(' media="not all" data-blocks-engine-capture-device-style="desktop" data-blocks-engine-capture-source-media="screen"', '</head>', '<main>'), array('', '<link rel="stylesheet" href="/notice.css" media="not all" data-blocks-engine-capture-device-style="desktop" data-blocks-engine-capture-source-media="screen"></head>', '<main class="notice-body">'), $document('About')),
    'catalog.html' => preg_replace('~<link[^>]+/desktop\.css[^>]*>~', '', $document('Catalog')),
    'desktop.css' => '.brand{border-top:7px solid}',
    'mobile.css' => '.brand{border-top:2px solid}',
    'base.css' => '.brand{--brand-spacing:3px}',
    'entry-content.css' => '.entry-content{--entry-spacing:4px}',
    'notice.css' => '.notice-body{--notice-spacing:5px}',
    'logo.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true),
);
$compile = static function (array $files): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    return $plan;
};
$plan = $compile($files);

$bootstrapSource = static fn(array $plan): string => array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
$bootstrap = $bootstrapSource($plan);
$header = array_column($plan['template_parts'], 'canonical_block_markup', 'slug')['header'] ?? '';
if (!preg_match('/src="\{\{wordpress-site-plan:asset:(asset-[a-f0-9]+)\}\}"/', $header, $logo) || !str_contains($header, '"blocksEngineDialog"')) {
    throw new RuntimeException('The fixture must put the image token and native dialog in the shared header.');
}
$pageMarkup = implode("\n", array_column($plan['pages'], 'canonical_block_markup'));
if (str_contains($pageMarkup, $logo[1]) || str_contains($pageMarkup, '"blocksEngineDialog"')) throw new RuntimeException('The fixture must keep the image and dialog out of page content.');
$missing = array();
if (!preg_match('/\$blocks_engine_template_asset_tokens = array \((.*?)\);/s', $bootstrap, $map) || !str_contains($map[1], "'" . WordPressSitePlan::TOKEN_PREFIX . $logo[1] . "}}' => ")) $missing[] = 'header image token';
if (!str_contains($bootstrap, "wp_add_inline_script( 'blocks-engine-dialog',") || !str_contains($bootstrap, "wp_add_inline_style( 'blocks-engine-dialog',")) $missing[] = 'header dialog script and style';

$failures = array();
if (array() !== $missing) $failures[] = 'Missing shared header output: ' . implode(', ', $missing);
foreach (array('device_style_fallbacks', 'device_scripts') as $table) {
    if (!preg_match('/\$blocks_engine_' . $table . ' = (\[[^\n]*\]);/', $bootstrap, $match) || array('index.html') !== array_keys(eval('return ' . $match[1] . ';'))) {
        $failures[] = $table . ' must contain only the reachable entry capture.';
    }
}
if (!preg_match('/\$blocks_engine_style_sequences = (\[[^\n]*\]);/', $bootstrap, $match) || 3 !== count(eval('return ' . $match[1] . ';'))) {
    $failures[] = 'Fallback delivery must reuse the three captured stylesheet sequences.';
}

$register = static function (string $bootstrap): array {
    $GLOBALS['actions'] = array();
    eval(substr($bootstrap, 5));
    ksort($GLOBALS['actions']);
    return array($blocks_engine_stylesheet_attributes ?? array(), $blocks_engine_stylesheet_attribute_bodies ?? array());
};
$enqueueRoute = static function (bool $frontPage, string $template = '', ?array $post = null): void {
    $GLOBALS['front_page'] = $frontPage;
    $GLOBALS['queried_post'] = $post;
    $GLOBALS['_wp_current_template_id'] = $template;
    $GLOBALS['styles'] = $GLOBALS['scripts'] = $GLOBALS['loaded_scripts'] = array();
    foreach ($GLOBALS['actions'] as $callbacks) foreach ($callbacks as $callback) $callback();
};
$scriptBodies = static fn(array $contents): array => array_values(array_map(static fn(string $path): string => $contents[$path], array_filter($GLOBALS['loaded_scripts'], 'is_string')));
[$attributesByHandle, $attributeBodies] = $register($bootstrap);
$contents = array_column($plan['assets'], 'content', 'target_path');
foreach (array(true, false) as $frontPage) {
    $enqueueRoute($frontPage);
    $scripts = $scriptBodies($contents);
    $expected = array('document.documentElement.dataset.capture = "Home";', 'document.body.dataset.capture = "Home";');
    if ($frontPage) array_splice($expected, 1, 0, 'document.documentElement.dataset.authorScript = "Home";');
    $route = $frontPage ? 'Captured front page' : 'Uncaptured route';
    if ($scripts !== $expected) throw new RuntimeException($route . ' must load its capture device scripts once: ' . json_encode($scripts));

    $devices = array();
    $visibilitySheets = 0;
    $order = array();
    foreach ($GLOBALS['styles'] as $handle => [$path, $media]) {
        $css = $contents[$path] ?? '';
        if (str_contains($css, '--brand-spacing:3px')) $order[] = 'base';
        if (str_contains($css, CaptureEvidence::SELECTED_DOCUMENT)) {
            ++$visibilitySheets;
            $order[] = 'visibility';
        }
        if (!str_contains($css, 'border-top:7px') && !str_contains($css, 'border-top:2px') && !str_contains($css, 'letter-spacing:2px')) continue;
        $attributes = $attributeBodies[$attributesByHandle[$handle] ?? -1] ?? array();
        $devices[] = array($media, $attributes[CaptureEvidence::DEVICE_STYLE] ?? null, $attributes[CaptureEvidence::SOURCE_MEDIA] ?? null);
        $order[] = $attributes[CaptureEvidence::DEVICE_STYLE] ?? 'ungated';
    }
    $expectedDevices = array(array('not all', 'desktop', 'screen'), array('not all', 'mobile', 'screen'), array('not all', 'mobile', 'all'));
    sort($expectedDevices);
    sort($devices);
    if ($devices !== $expectedDevices) throw new RuntimeException($route . ' must keep linked and inline device media: ' . json_encode($devices));
    if (1 !== $visibilitySheets) throw new RuntimeException($route . ' must load the stylesheet that hides the unselected device document.');
    if ($frontPage) $capturedOrder = $order;
    elseif ($capturedOrder !== $order) $failures[] = 'Fallback styles must keep the captured cascade order: ' . json_encode($order);
    if ($frontPage !== in_array('assets/entry-content.css', array_column($GLOBALS['styles'], 0), true)) $failures[] = $route . ' must keep entry-only CSS scoped to the entry.';
    if ($frontPage !== in_array('assets/notice.css', array_column($GLOBALS['styles'], 0), true)) $failures[] = $route . ' must keep the ungated page-only occurrence scoped to its page.';
}

// A visibility-only capture still needs the device scripts. The marker must
// also survive when the sheet uses device-hide selectors without device roots.
foreach (array(true, false) as $withLinkedDeviceSheets) {
    $variant = $files;
    foreach (array('index.html', 'about.html', 'catalog.html') as $path) {
        $html = preg_replace('~(<style data-blocks-engine-capture-device-visibility>).*?(</style>)~', '$1html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-hide~="mobile"]{display:none!important}$2', $document(ucfirst(pathinfo($path, PATHINFO_FILENAME))));
        $variant[$path] = $withLinkedDeviceSheets ? $html : preg_replace('~<(?:style|link)[^>]+data-blocks-engine-capture-device-style[^>]*>(?:[^<]*</style>)?~', '', $html);
    }
    $foldedPlan = $compile($variant);
    $register($bootstrapSource($foldedPlan));
    $enqueueRoute(false);
    $foldedContents = array_column($foldedPlan['assets'], 'content', 'target_path');
    $label = $withLinkedDeviceSheets ? 'Folded capture' : 'Visibility-only capture';
    if (2 !== count($scriptBodies($foldedContents))) $failures[] = $label . ' must load its device script pair.';
    $visibility = array_filter($GLOBALS['styles'], static fn(array $style): bool => str_contains($foldedContents[$style[0]] ?? '', CaptureEvidence::DEVICE_HIDE));
    if (1 !== count($visibility)) $failures[] = $label . ' must load the marked device-hide stylesheet.';
}

// Supply a pre-specialized delivery and a template whose frame comes from a
// capture that never linked the mixed-use desktop resource.
$assets = $plan['assets'];
$desktopIndex = array_search('assets/desktop.css', array_column($assets, 'target_path'), true);
if (false === $desktopIndex) throw new RuntimeException('The fixture must have a shared desktop stylesheet.');
$desktopCopy = 'assets/desktop.route-example.css';
$copy = $assets[$desktopIndex];
unset($copy['stylesheet_instances'], $copy['frame_fallback']);
$assets[] = array_replace($copy, array('source_path' => 'desktop.route-example.css', 'target_path' => $desktopCopy));
$assets[$desktopIndex][RouteStylesheetDeliveries::FIELD]['index.html'] = $desktopCopy;
$assets[$desktopIndex]['frame_fallback'] = true;
$entry = array_column($plan['pages'], null, 'source_path')['index.html'];
$projection = 'assets/base.page-example.css';
$assets[] = array(
    'kind' => 'css',
    'source_path' => 'base.page-example.css',
    'target_path' => $projection,
    'content' => '.brand{--frame-spacing:1px}',
    'content_hash' => hash('sha256', '.brand{--frame-spacing:1px}'),
    'scopes' => array(PageStylesheets::documentScope($entry)),
    'stylesheet_parent' => 'base.css',
    'frame_fallback' => true,
);
$parts = $plan['template_parts'];
foreach ($parts as &$part) if ('header' === $part['slug']) $part['placement']['source_path'] = 'catalog.html';
unset($part);
$templates = array(array('slug' => 'archive', 'canonical_block_markup' => '<!-- wp:template-part {"slug":"header"} /-->'));
$scripts = DocumentScripts::loading($plan['pages'], $parts, $assets, $plan['reference_tokens'], $plan['operations'], $plan['runtime_declarations'])['scripts'];
$register(ThemeBootstrap::functionsPhp($assets, $scripts, $parts, $plan['reference_tokens'], $templates, $plan['pages']));
$enqueueRoute(true);
if (!in_array($desktopCopy, array_column($GLOBALS['styles'], 0), true)) throw new RuntimeException('The captured page must load its specialized stylesheet.');
$enqueueRoute(false);
$paths = array_column($GLOBALS['styles'], 0);
if (!in_array('assets/desktop.css', $paths, true) || in_array($desktopCopy, $paths, true)) $failures[] = 'Fallback delivery must load the original shared stylesheet.';
if (1 !== count(array_keys($paths, $projection, true))) $failures[] = 'The entry frame must replay its projection once.';
$enqueueRoute(false, 'example//archive');
if (!in_array('document.documentElement.dataset.capture = "Catalog";', $scriptBodies($contents), true)) throw new RuntimeException('The archive must select the catalog frame.');
if (in_array('assets/desktop.css', array_column($GLOBALS['styles'], 0), true)) $failures[] = 'The catalog frame must not load a mixed-use device sheet it never linked.';
if (1 !== count(array_keys(array_column($GLOBALS['styles'], 0), $projection, true))) $failures[] = 'The catalog frame must retain the projection it cannot replay.';

// The archive borrows the second post's header. WordPress shares the first
// post's stylesheet rows across that design, while the header keeps its own scripts.
$postDocument = static fn(string $title, string $day): string => str_replace(
    array('<main>', '</main>'),
    array('<main><article><time datetime="2026-01-' . $day . '">January ' . $day . '</time>', '<p>Article details.</p></article></main>'),
    $document($title)
);
$postFiles = array_diff_key($files, array('about.html' => true, 'catalog.html' => true, 'notice.css' => true, 'entry-content.css' => true));
$postFiles['index.html'] = '<!doctype html><html><head><title>Home</title></head><body><main><h1>Home</h1></main></body></html>';
$postFiles['articles/first.html'] = $postDocument('First article', '01');
$postFiles['articles/second.html'] = $postDocument('Second article', '02');
$postPlan = $compile($postFiles);
$postPages = array_column($postPlan['pages'], null, 'source_path');
foreach (array('articles/first.html', 'articles/second.html') as $path) {
    if ('post' !== ($postPages[$path]['post_type'] ?? null)) throw new RuntimeException('The fixture must import both articles as posts.');
}
$postParts = $postPlan['template_parts'];
foreach ($postParts as &$part) if ('header' === $part['slug']) $part['placement']['source_path'] = 'articles/second.html';
unset($part);
$postScripts = DocumentScripts::loading($postPlan['pages'], $postParts, $postPlan['assets'], $postPlan['reference_tokens'], $postPlan['operations'], $postPlan['runtime_declarations'])['scripts'];
$postBootstrap = ThemeBootstrap::functionsPhp($postPlan['assets'], $postScripts, $postParts, $postPlan['reference_tokens'], $templates, $postPlan['pages']);
if (!preg_match('/\$blocks_engine_device_style_fallbacks = (\[[^\n]*\]);/', $postBootstrap, $match) || array('articles/first.html') !== array_keys(eval('return ' . $match[1] . ';'))) {
    throw new RuntimeException('The fixture must share the first post’s stylesheet sequence.');
}
[$postAttributes, $postBodies] = $register($postBootstrap);
$enqueueRoute(false);
$representativeStyles = $GLOBALS['styles'];
$postDevices = array();
foreach ($representativeStyles as $handle => [$path, $media]) {
    $attributes = $postBodies[$postAttributes[$handle] ?? -1] ?? array();
    if ('not all' === $media && isset($attributes[CaptureEvidence::DEVICE_STYLE])) $postDevices[$attributes[CaptureEvidence::DEVICE_STYLE]] = true;
}
if (!isset($postDevices['desktop'], $postDevices['mobile'])) throw new RuntimeException('The shared post stylesheet sequence must cover both devices.');
$enqueueRoute(false, 'example//archive');
$postContents = array_column($postPlan['assets'], 'content', 'target_path');
if (!in_array('document.documentElement.dataset.capture = "Second article";', $scriptBodies($postContents), true)) throw new RuntimeException('The archive must run the selected header’s device scripts.');
if ($representativeStyles !== $GLOBALS['styles']) $failures[] = 'The archive must replay the shared stylesheet sequence for the second post.';

// Imported posts can all use a shared override. A post added later has no
// template or import identity, so WordPress renders it with `single`.
$sharedTemplate = 'single-post-shared-example';
$singleFiles = $postFiles;
$singleFiles['index.html'] = $document('Home');
foreach (array('first', 'second') as $name) {
    $singleFiles['articles/' . $name . '.html'] = str_replace('</head>', '<link rel="stylesheet" href="/article.css" media="not all" data-blocks-engine-capture-device-style="desktop" data-blocks-engine-capture-source-media="screen"></head>', $singleFiles['articles/' . $name . '.html']);
}
$singleFiles['article.css'] = 'article{--article-spacing:6px}';
$singlePlan = $compile($singleFiles);
$singlePages = $singlePlan['pages'];
foreach ($singlePages as &$page) if ('post' === $page['post_type']) {
    $page['route_template'] = $sharedTemplate;
    $page['metadata']['post_meta']['_wp_page_template'] = $sharedTemplate;
}
unset($page);
$singleParts = $singlePlan['template_parts'];
foreach ($singleParts as &$part) if ('header' === $part['slug']) $part['placement']['source_path'] = 'index.html';
unset($part);
$singleTemplates = $singlePlan['templates'];
$singleMarkup = array_column($singleTemplates, 'canonical_block_markup', 'slug')['single'] ?? '';
if (!str_contains($singleMarkup, '"slug":"header"')) throw new RuntimeException('The single template must render the shared header.');
$singleTemplates[] = array('slug' => $sharedTemplate, 'canonical_block_markup' => $singleMarkup);
$singleScripts = DocumentScripts::loading($singlePages, $singleParts, $singlePlan['assets'], $singlePlan['reference_tokens'], $singlePlan['operations'], $singlePlan['runtime_declarations'])['scripts'];
[$singleAttributes, $singleBodies] = $register(ThemeBootstrap::functionsPhp($singlePlan['assets'], $singleScripts, $singleParts, $singlePlan['reference_tokens'], $singleTemplates, $singlePages));
$singleContents = array_column($singlePlan['assets'], 'content', 'target_path');
$firstPost = array_column($singlePages, null, 'source_path')['articles/first.html'];
foreach (array(
    'An imported post' => array('First article', $sharedTemplate, array('template' => $sharedTemplate, 'identity' => $firstPost['reconciliation_identity'])),
    'A new post on single' => array('Home', 'single', array('template' => '', 'identity' => '')),
) as $label => [$title, $template, $post]) {
    $enqueueRoute(false, 'example//' . $template, $post);
    $loaded = array_values(array_filter($scriptBodies($singleContents), static fn(string $body): bool => str_contains($body, 'dataset.capture')));
    if ($loaded !== array('document.documentElement.dataset.capture = "' . $title . '";', 'document.body.dataset.capture = "' . $title . '";')) $failures[] = $label . ' must load one device script pair: ' . json_encode($loaded);
    $devices = array();
    $visibilitySheets = $articleSheets = 0;
    foreach ($GLOBALS['styles'] as $handle => [$path, $media]) {
        $css = $singleContents[$path] ?? '';
        if (str_contains($css, CaptureEvidence::SELECTED_DOCUMENT)) ++$visibilitySheets;
        if (str_contains($css, '--article-spacing:6px')) ++$articleSheets;
        if (!str_contains($css, 'border-top:7px') && !str_contains($css, 'border-top:2px') && !str_contains($css, 'letter-spacing:2px')) continue;
        $attributes = $singleBodies[$singleAttributes[$handle] ?? -1] ?? array();
        $devices[] = array($media, $attributes[CaptureEvidence::DEVICE_STYLE] ?? null, $attributes[CaptureEvidence::SOURCE_MEDIA] ?? null);
    }
    sort($devices);
    if ($devices !== $expectedDevices) $failures[] = $label . ' must mark its linked and inline device styles: ' . json_encode($devices);
    if (1 !== $visibilitySheets) $failures[] = $label . ' must hide the unselected device document.';
    if ('single' !== $template && 1 !== $articleSheets) $failures[] = $label . ' must load its shared design.';
}

if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));

echo "native-route-device-styles contract passed\n";
