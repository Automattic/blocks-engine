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
function wp_enqueue_script(string $handle): void { $GLOBALS['loaded_scripts'][$handle] = $GLOBALS['scripts'][$handle] ?? null; }
function wp_script_is(string $handle, string $list): bool { return isset($GLOBALS['loaded_scripts'][$handle]); }
function wp_styles(): object
{
    return (object) array('queue' => array_keys($GLOBALS['styles']), 'registered' => array_map(static fn(array $style): object => (object) array('src' => 'https://example.test/theme/' . $style[0]), $GLOBALS['styles']));
}

$head = '<link rel="stylesheet" href="/base.css">';
foreach (array('desktop', 'mobile') as $device) {
    $head .= '<link rel="stylesheet" href="/' . $device . '.css" media="not all" data-blocks-engine-capture-device-style="' . $device . '" data-blocks-engine-capture-source-media="screen">';
}
$document = static function (string $title) use ($head): string {
    return '<!doctype html><html><head><title>' . $title . '</title>'
        . '<style data-blocks-engine-capture-device-visibility>[data-blocks-engine-capture-device-document]{display:none!important}html[data-blocks-engine-capture-selected-document="desktop"] [data-blocks-engine-capture-device-document="desktop"]{display:contents!important}</style>' . $head
        . '<style media="not all" data-blocks-engine-capture-device-style="mobile" data-blocks-engine-capture-source-media="all">.brand{letter-spacing:2px}</style>'
        . '<script data-blocks-engine-capture-device-selection>document.documentElement.setAttribute("data-blocks-engine-capture-selected-document", "desktop");document.documentElement.dataset.capture = "' . $title . '";</script>'
        . '<script>document.documentElement.dataset.authorScript = "' . $title . '";</script>'
        . '</head><body><header><p class="brand">Example site</p><img src="/logo.png" width="16" height="16" alt="Site logo">'
        . '<div class="picker"><button type="button" aria-expanded="false" aria-controls="details" data-blocks-engine-capture-dialog-trigger="details">Details</button>'
        . '<dialog class="data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown" id="details" data-blocks-engine-capture-dialog-panel="details"><p>Site details</p></dialog></div>'
        . '</header><main><h1>' . $title . '</h1></main>'
        . '<script data-blocks-engine-capture-device-body>document.documentElement.getAttribute("data-blocks-engine-capture-selected-document");document.body.dataset.capture = "' . $title . '";</script></body></html>';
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

$failures = array();

$register = static function (string $bootstrap): array {
    $GLOBALS['actions'] = array();
    eval(substr($bootstrap, 5));
    ksort($GLOBALS['actions']);
    return isset($blocks_engine_stylesheet_attribute_tables) ? $blocks_engine_stylesheet_attribute_tables() : array(array(), array());
};
$enqueueRoute = static function (bool $frontPage, string $template = '', ?array $post = null): void {
    $GLOBALS['front_page'] = $frontPage;
    $GLOBALS['queried_post'] = $post;
    $GLOBALS['_wp_current_template_id'] = $template;
    $GLOBALS['styles'] = $GLOBALS['scripts'] = $GLOBALS['loaded_scripts'] = array();
    foreach ($GLOBALS['actions'] as $callbacks) foreach ($callbacks as $callback) $callback();
};
$scriptBodies = static fn(array $contents): array => array_values(array_map(static fn(string $path): string => $contents[$path], array_filter($GLOBALS['loaded_scripts'], 'is_string')));
$postDocument = static fn(string $title, string $day): string => str_replace(
    array('<main>', '</main>'),
    array('<main><article><time datetime="2026-01-' . $day . '">January ' . $day . '</time>', '<p>Article details.</p></article></main>'),
    $document($title)
);
$postFiles = array_diff_key($files, array('about.html' => true, 'catalog.html' => true, 'notice.css' => true, 'entry-content.css' => true));
$postFiles['index.html'] = '<!doctype html><html><head><title>Home</title></head><body><main><h1>Home</h1></main></body></html>';
$postFiles['articles/first.html'] = $postDocument('First article', '01');
$postFiles['articles/second.html'] = $postDocument('Second article', '02');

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
    // It loads the design's own sheets, so no fallback sheet brings a script.
    'A new post that borrows a captured design' => array('First article', $sharedTemplate, array('template' => $sharedTemplate, 'identity' => '')),
) as $label => [$title, $template, $post]) {
    $enqueueRoute(false, 'example//' . $template, $post);
    $loaded = array_values(array_filter($scriptBodies($singleContents), static fn(string $body): bool => str_contains($body, 'dataset.capture')));
    if ($loaded !== array('document.documentElement.setAttribute("data-blocks-engine-capture-selected-document", "desktop");document.documentElement.dataset.capture = "' . $title . '";', 'document.documentElement.getAttribute("data-blocks-engine-capture-selected-document");document.body.dataset.capture = "' . $title . '";')) $failures[] = $label . ' must load one device script pair: ' . json_encode($loaded);
    $sheets = array_map(static fn(array $style): string => $singleContents[$style[0]] ?? '', $GLOBALS['styles']);
    if (array() === array_filter($sheets, static fn(string $css): bool => str_contains($css, CaptureEvidence::SELECTED_DOCUMENT))) $failures[] = $label . ' must load the sheet that hides the unselected device document.';
}

// A view that loads no sheet waiting for the selection gets no script.
$GLOBALS['styles'] = $GLOBALS['loaded_scripts'] = array();
$last = array_key_last($GLOBALS['actions']);
if (PHP_INT_MAX !== $last) throw new RuntimeException('The borrowed selection must run after every other enqueue.');
foreach ($GLOBALS['actions'][$last] as $callback) $callback();
if (array() !== $GLOBALS['loaded_scripts']) $failures[] = 'A view without a waiting sheet must not select a device.';

if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));

echo "native-route-device-styles contract passed\n";
