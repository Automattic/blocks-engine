<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Captured pages share page.html and own their layout (title included) in
// content. A page authored after the import renders the entry's prose column,
// the border-box container's content box, with its native title.
$proseStyle = '<style>*{box-sizing:border-box}.container{max-width:1280px;margin-left:auto;margin-right:auto;padding-left:20px;padding-right:20px}</style>';
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<html><head><title>Atelier</title>' . $proseStyle . '</head><body><main><section><div class="container"><h1>Engineered to your standard</h1><p>Home story in the site column.</p></div></section></main></body></html>',
    'about.html' => '<html><head><title>About</title>' . $proseStyle . '</head><body><main><section><div class="container"><h1>About the atelier</h1><p>Our story.</p></div></section></main></body></html>',
)))->toArray();
$plan = $compiled['source_reports']['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
if (str_contains($templates['page'] ?? '', 'wp:post-title') || str_contains($templates['page'] ?? '', 'contentSize')) $fail('captured pages keep their content-owned page.html');
$authored = $templates['authored-page'] ?? $fail('new pages need their own template');
// The column's 20px gutter follows the theme's 20px spacing preset.
$spacing = array_column(json_decode(array_column($plan['writes'], null, 'target_path')['theme.json']['payload']['data'], true)['settings']['spacing']['spacingSizes'] ?? array(), 'slug', 'size')['20px'] ?? $fail('the theme lacks a 20px spacing preset');
foreach (array('<!-- wp:post-title {"level":1} /-->', '"contentSize":"1240px"', '"padding":{"left":"var:preset|spacing|' . $spacing . '","right":"var:preset|spacing|' . $spacing . '"}', 'style="padding-right:var(--wp--preset--spacing--' . $spacing . ');padding-left:var(--wp--preset--spacing--' . $spacing . ')"') as $needle) {
    if (!str_contains($authored, $needle)) $fail("new-page template lacks {$needle}");
}

// Without captured posts, single.html would only repeat that template's title
// block for posts authored later, so the new-page template serves them too.
if (isset($templates['single'])) $fail('a site without captured posts repeats the new-page title in single.html');
$custom = array_column(json_decode(array_column($plan['writes'], null, 'target_path')['theme.json']['payload']['data'], true)['customTemplates'] ?? array(), 'postTypes', 'name');
if (array('page', 'post') !== ($custom['authored-page'] ?? null)) $fail('the new-page template is assignable to posts');

// The bootstrap selects that template only for pages without a captured
// identity, captured route or assigned template, below page-<slug> and page-<id>.
$filters = array();
function add_filter($hook, $callback, ...$args): void { $GLOBALS['filters'][$hook][] = $callback; }
function add_action(...$args): void {}
function remove_action(...$args): void {}
function remove_filter(...$args): void {}
function get_queried_object_id(): int { return $GLOBALS['queried']; }
function get_page_template_slug($id): string { return 21 === $id ? 'page-landing' : ''; }
function get_post_meta($id, $key, $single): string { return 20 === $id ? 'captured-identity' : ''; }
function get_page_uri($id): string { return 23 === $id ? 'about' : 'new'; }
$source = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
eval(preg_replace('/^<\?php\s*/', '', $source));
$hierarchy = array('page-new.php', 'page-22.php', 'page.php');
foreach (array(20 => $hierarchy, 21 => $hierarchy, 23 => $hierarchy, 22 => array('page-new.php', 'page-22.php', 'authored-page.php', 'page.php')) as $id => $expected) {
    $GLOBALS['queried'] = $id;
    $actual = $hierarchy;
    foreach ($filters['page_template_hierarchy'] ?? array() as $callback) $actual = $callback($actual);
    if ($actual !== $expected) $fail("page {$id} resolves " . implode(',', $actual));
}
foreach (array(22 => array('single-post-new.php', 'single-post.php', 'authored-page.php', 'single.php'), 21 => array('single-post-new.php', 'single-post.php', 'single.php')) as $id => $expected) {
    $GLOBALS['queried'] = $id;
    $actual = array('single-post-new.php', 'single-post.php', 'single.php');
    foreach ($filters['single_template_hierarchy'] ?? array() as $callback) $actual = $callback($actual);
    if ($actual !== $expected) $fail("post {$id} resolves " . implode(',', $actual));
}
// New posts and pages retain their own framed layouts but share one native
// title block when both generated templates use it.
$framedPage = static fn(string $title): string => '<html><head><title>' . $title . '</title>' . $proseStyle
    . '<style>.app{min-height:100vh}#root>.frame-stripe{height:12px;background:#567}</style>'
    . '</head><body><div id="root"><div class="frame-stripe"></div><div class="app"><header><strong>Atelier</strong><nav><a href="/">Home</a><a href="/about/">About</a></nav></header>'
    . '<main><section><div class="container"><h1>' . $title . '</h1><p>Read about ' . $title . ' and the work we do at the atelier.</p></div></section></main>'
    . '<footer><p>Atelier contact details</p></footer></div></div></body></html>';
$framedPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $framedPage('Home'),
    'about/index.html' => $framedPage('About'),
    'contact/index.html' => $framedPage('Contact'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$framed = array_column($framedPlan['templates'], null, 'slug');
if (empty($framed['authored-page']['shell_frame'])) $fail('the new-page template should carry the app frame and its shared chrome');
$titlePart = array_column($framedPlan['template_parts'], null, 'slug')['authored-title'] ?? null;
if ('<!-- wp:post-title {"level":1} /-->' !== ($titlePart['canonical_block_markup'] ?? null)) $fail('the title part should contain the native title block');
foreach (array('single', 'authored-page') as $slug) {
    $markup = $framed[$slug]['canonical_block_markup'] ?? '';
    if (empty($framed[$slug]['shell_frame']) || !str_contains($markup, 'wp:post-content')) $fail("{$slug} must retain its shell and content slot");
    if (1 !== substr_count($markup, 'wp:template-part {"slug":"authored-title"') || str_contains($markup, 'wp:post-title')) $fail("{$slug} must reference the shared title instead of duplicating it");
}
if (!str_contains($framed['single']['canonical_block_markup'], '<main class="wp-block-group"')) $fail('single must retain its main landmark');
if (!str_contains($framed['authored-page']['canonical_block_markup'], '"contentSize":"1240px"')) $fail('authored pages must retain their prose column');
$decoration = array_column($framedPlan['template_parts'], null, 'slug')['frame-decoration'] ?? null;
if (!str_contains($decoration['canonical_block_markup'] ?? '', 'frame-stripe')) $fail('the repeated painted frame box should be stored in a shared part');
$partWrite = array_column($framedPlan['writes'], 'payload', 'target_path')['parts/frame-decoration.html']['data'] ?? null;
if ($decoration['canonical_block_markup'] !== $partWrite) $fail('the shared frame box must be written to the theme');
foreach (array('single', 'authored-page') as $slug) {
    $markup = $framed[$slug]['canonical_block_markup'];
    if (1 !== substr_count($markup, 'wp:template-part {"slug":"frame-decoration"') || str_contains($markup, 'frame-stripe')) $fail("{$slug} must reference the frame box instead of repeating it");
    if (strpos($markup, '"slug":"frame-decoration"') >= strpos($markup, '"slug":"header"')) $fail("{$slug} must keep the frame box before the header");
}
$bootstrap = array_column($framedPlan['writes'], 'payload', 'target_path')['functions.php']['data'];
$filters = array();
eval(preg_replace('/^<\?php\s*/', '', $bootstrap));
$box = '<div class="frame-stripe"></div>';
$wrapped = '<div class="wp-block-template-part blocks-engine-shell-transport">' . $box . '</div>';
$render = static function (string $slug, array $overrides = array()) use ($wrapped): string {
    $markup = $wrapped;
    $attributes = $overrides + array('slug' => $slug, 'className' => 'blocks-engine-shell-transport', 'tagName' => 'div');
    foreach ($GLOBALS['filters']['render_block_core/template-part'] ?? array() as $callback) $markup = $callback($markup, array('attrs' => $attributes));
    return $markup;
};
if ($box !== $render('frame-decoration') || $wrapped !== $render('authored-title') || $wrapped !== $render('frame-decoration', array('tagName' => 'section'))) $fail('only the generated decorative part loses its frontend wrapper, preserving the frame child selector');
echo "authored-page-template: passed\n";
