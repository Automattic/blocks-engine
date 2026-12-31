<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AuthoredPostColumn;

// Captured post bodies bring their own centred column beside a full-width
// section, so the shared single template leaves its slot unconstrained. A post
// written in WordPress is bare blocks: it takes the column the posts share.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$style = static fn(int $width): string => '<style>*{box-sizing:border-box}.skinny{max-width:' . $width . 'px;margin-left:auto;margin-right:auto;padding-left:20px;padding-right:20px}.band{background:#123;padding:40px}</style>';
$post = static fn(string $title, string $copy, int $width = 920): string => '<!doctype html><html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="2024-01-02T00:00:00Z">' . $style($width) . '</head><body class="single-post">'
    . '<header><a href="/">Atelier</a><nav><a href="/">Home</a><a href="/about/">About</a></nav></header>'
    . '<section class="band"><h1>' . $title . '</h1></section><section><div class="skinny"><p>' . $copy . '</p></div></section><section class="band"><p>More about: ' . $copy . '</p></section>'
    . '<footer><p>Atelier contact details</p></footer></body></html>';
$page = static fn(string $title): string => '<!doctype html><html><head><title>' . $title . '</title>' . $style(920) . '</head><body><header><a href="/">Atelier</a><nav><a href="/">Home</a><a href="/about/">About</a></nav></header><main><h1>' . $title . '</h1><p>Welcome to the atelier.</p></main><footer><p>Atelier contact details</p></footer></body></html>';
$compile = static fn(array $posts): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $page('Home'), 'about/index.html' => $page('About')) + $posts))->toWordPressSitePlanView()['wordpress_site_plan'];
$single = static fn(array $plan): string => array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'] ?? '';

$plan = $compile(array(
    'blog/first/index.html' => $post('First note', 'Oak needs a slow drying season before it is cut.'),
    'blog/second/index.html' => $post('Second note', 'Hand planes leave a surface no sander reaches.'),
    'blog/third/index.html' => $post('Third note', 'A finish of oil and wax can be renewed at home.', 640),
));
if (array('post', 'post', 'post') !== array_column(array_filter($plan['pages'], static fn(array $page): bool => 'post' === $page['post_type']), 'post_type')) $fail('the fixture captures three posts');
if (1 !== preg_match('/<!-- wp:post-content (\{.*?\}) \/-->/', $single($plan), $slot)) $fail("the single slot records the posts' column: " . $single($plan));
$attrs = json_decode($slot[1], true);
if (isset($attrs['layout']) || isset($attrs['style'])) $fail('captured posts keep an unconstrained slot');
$layout = $attrs['metadata']['blocksEngineAuthoredLayout'] ?? null;
if (array('type' => 'constrained', 'contentSize' => '880px') !== ($layout['layout'] ?? null)) $fail('the slot records the shared 880px column: ' . $slot[1]);
if (array('left' => '20px', 'right' => '20px') !== ($layout['style']['spacing']['padding'] ?? null)) $fail('the slot records the gutters: ' . $slot[1]);

// The theme applies it to posts the import did not create, and to no others.
$filters = array();
function add_filter($hook, $callback, ...$args): void { $GLOBALS['filters'][$hook][] = $callback; }
function add_action(...$args): void {}
function remove_action(...$args): void {}
function remove_filter(...$args): void {}
function is_singular($type = ''): bool { return 'post' === $type && 12 !== $GLOBALS['queried']; }
function get_queried_object_id(): int { return $GLOBALS['queried']; }
function get_post_meta($id, $key, $single): string { return 10 === $id ? 'captured-identity' : ''; }
function get_permalink($id): string { return 'https://example.test/' . (13 === $id ? 'blog/first/' : 'blog/new/'); }
function wp_parse_url($url, $component) { return parse_url($url, $component); }
eval(preg_replace('/^<\?php\s*/', '', array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data']));
$render = static function (int $id, array $attrs): array {
    $GLOBALS['queried'] = $id;
    $block = array('blockName' => 'core/post-content', 'attrs' => $attrs);
    foreach ($GLOBALS['filters']['render_block_data'] ?? array() as $callback) $block = $callback($block);
    return $block['attrs'];
};
$framed = array('className' => 'blocks-engine-frame-content') + $attrs;
$new = $render(11, $framed);
if ('880px' !== ($new['layout']['contentSize'] ?? null) || '20px' !== ($new['style']['spacing']['padding']['left'] ?? null)) $fail('a new post renders in the column');
if (isset($new['className'])) $fail('a new post keeps the element its column needs');
foreach (array(10 => 'a captured post', 12 => 'another view', 13 => 'a captured route') as $id => $label) if ($framed !== $render($id, $framed)) $fail("{$label} renders the slot unchanged");

// No column is recorded when the posts do not agree on one.
$mixed = $compile(array(
    'blog/first/index.html' => $post('First note', 'Oak needs a slow drying season before it is cut.', 920),
    'blog/second/index.html' => $post('Second note', 'Hand planes leave a surface no sander reaches.', 640),
));
if (str_contains($single($mixed), 'blocksEngineAuthoredLayout')) $fail('posts without a common column record none');
// One post measured in the browser, whose box the others also carry, does not
// outweigh the width they state. Their desktop inset is not the phone gutter.
$stated = array('prose_width_px' => 880, 'prose_padding_px' => array(60, 60), 'prose_column_candidates' => array(array('viewport' => 390, 'left' => 20, 'width' => 350), array('viewport' => 1440, 'left' => 280, 'width' => 880)));
$measured = array('prose_width_px' => null, 'prose_padding_px' => null, 'prose_columns' => array(array('viewport' => 1440, 'left' => 280, 'width' => 880)), 'prose_column_candidates' => array(array('viewport' => 1440, 'left' => 280, 'width' => 880)));
$documents = $pages = array();
foreach (array($stated, $stated, $measured) as $i => $usage) {
    $documents[] = array('source_path' => "blog/$i/index.html", 'design_usage' => $usage);
    $pages[] = array('source_path' => "blog/$i/index.html", 'post_type' => 'post');
}
$shared = AuthoredPostColumn::shared($pages, $documents);
if (array('width' => 880.0, 'gutters' => array(20, 20)) != $shared) $fail('two of three posts set the column: ' . json_encode($shared));
// A slot inside a wider captured box records the column the bodies set there.
$boxed = '<!-- wp:group --><div class="wp-block-group"><!-- wp:post-content {"className":"atelier-post-content"} /--></div><!-- /wp:group -->';
$width = AuthoredPostColumn::centeredWidth(array(array('viewport' => 402, 'left' => 18, 'width' => 366), array('viewport' => 1440, 'left' => 350, 'width' => 740)));
if (740.0 !== $width) $fail('a column centred on desktop has a width');
if (null !== AuthoredPostColumn::centeredWidth(array(array('viewport' => 1440, 'left' => 18, 'width' => 284)))) $fail('a column at one side is not a post column');
$nested = AuthoredPostColumn::project(array(array('slug' => 'single', 'canonical_block_markup' => $boxed)), null, array('width' => $width, 'columns' => array()))[0]['canonical_block_markup'];
preg_match('/<!-- wp:post-content (\{.*?\}) \/-->/', $nested, $slot);
$attrs = json_decode($slot[1] ?? '', true);
if ('740px' !== ($attrs['metadata']['blocksEngineAuthoredLayout']['layout']['contentSize'] ?? null)) $fail('a nested slot records the measured column: ' . $nested);
if ('atelier-post-content' !== ($render(11, $attrs)['className'] ?? null)) $fail('a new post keeps the slot class that carries its text style');
if (isset($attrs['metadata']['blocksEngineAuthoredLayout']['style'])) $fail('no gutter is invented without a measured box');

// Bodies keep their own space to the box around the slot, less of it on a
// phone. A new post has none, so the slot records what every viewport has.
$article = '<!-- wp:group {"className":"sheet atelier-sheet"} --><div class="wp-block-group sheet atelier-sheet"><!-- wp:post-content /--></div><!-- /wp:group -->';
$box = static fn(int $viewport, int $left, int $width, int $sheetLeft, int $sheetWidth): array => array('viewport' => $viewport, 'left' => $left, 'width' => $width, 'wrappers' => array(
    array('classes' => array('page'), 'left' => 0, 'width' => $viewport), array('classes' => array('sheet'), 'left' => $sheetLeft, 'width' => $sheetWidth), array('classes' => array('body-inset'), 'left' => $left, 'width' => $width),
));
$gutters = static function (array ...$columns) use ($article): ?array {
    $markup = AuthoredPostColumn::project(array(array('slug' => 'single', 'canonical_block_markup' => $article)), null, array('width' => 740.0, 'columns' => $columns))[0]['canonical_block_markup'];
    preg_match('/<!-- wp:post-content (\{.*?\}) \/-->/', $markup, $slot);
    return json_decode($slot[1], true)['metadata']['blocksEngineAuthoredLayout']['style']['spacing']['padding'] ?? null;
};
$desktop = $box(1440, 350, 740, 251, 938);
if (array('left' => '18px', 'right' => '18px') !== $gutters(array($box(402, 18, 284, 0, 320), $desktop))) $fail('the slot records the phone gutter');
if (array('left' => '12px', 'right' => '16px') !== $gutters(array($box(402, 18, 284, 0, 320), $desktop), array($box(402, 12, 292, 0, 320), $desktop))) $fail('the least gutter of all posts is recorded');
if (null !== $gutters(array($box(402, 18, 284, 0, 320), $box(1440, 350, 740, 350, 740)))) $fail('a box as wide as the column takes no gutter');
echo "authored-post-content-column: passed\n";
