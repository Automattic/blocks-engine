<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A captured frame that pins its header in a fixed layer repeats that layer
// around the header reference in every generated template. The layer is
// stored once, as a part that holds the header reference, and the frontend
// renders it where each template had it.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$style = '<style>.app{min-height:100vh}.pinned{position:fixed;top:0;left:0;width:100%;z-index:50}.site-header{display:flex;padding:16px;background:#fff}main{padding-top:80px}</style>';
$page = static fn(string $title): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><div id="root">'
    . '<div class="app"><div id="pinned-layer" class="pinned"><header class="site-header"><strong>Atelier</strong><nav><a href="/">Home</a><a href="/about/">About</a></nav></header></div>'
    . '<main><section><h1>' . $title . '</h1><p>Read about ' . $title . ' and the work we do.</p></section></main>'
    . '<footer><p>Atelier contact details</p></footer></div>'
    . '</div></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home'),
    'about/index.html' => $page('About'),
    'contact/index.html' => $page('Contact'),
)))->toWordPressSitePlanView()['wordpress_site_plan'];

$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$parts = array_column($plan['template_parts'], null, 'slug');
$writes = array_column($plan['writes'], 'payload', 'target_path');
$framed = array_filter($templates, static fn(string $markup): bool => str_contains($markup, 'id="root"'));
if (count($framed) < 3) $fail('the fixture should render several framed templates');
if ('header' !== ($parts['header']['area'] ?? null)) $fail('the fixture should extract a shared header part');

// The pinned layer is stored in exactly one part, and no template inlines it.
$holders = array_keys(array_filter($parts, static fn(array $part): bool => str_contains($part['canonical_block_markup'], 'id="pinned-layer"')));
if (1 !== count($holders)) $fail('the pinned layer should be stored in exactly one part, found ' . count($holders));
$slug = $holders[0];
$layer = $parts[$slug];
if ('header' === $slug || 'uncategorized' !== $layer['area']) $fail('the pinned layer is shared frame chrome, not the header part');
if (empty($layer['placement']['unwrap_frontend'])) $fail('the shared layer renders without its transport wrapper');
if (($writes['parts/' . $slug . '.html']['data'] ?? null) !== $layer['canonical_block_markup']) $fail("the {$slug} part must be written to the theme");

// The layer keeps the header reference as its only content, and carries
// neither the content slot nor the footer.
$headerReference = '<!-- wp:template-part {"slug":"header","area":"header","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
if (1 !== preg_match('~^<!-- wp:group \{[^>]*--><div id="pinned-layer" class="[^"]*\bpinned\b[^"]*">' . preg_quote($headerReference, '~') . '</div><!-- /wp:group -->$~D', $layer['canonical_block_markup'])) $fail('the shared layer should wrap only the header reference: ' . $layer['canonical_block_markup']);
foreach ($parts as $part) if ($part['slug'] !== $slug && str_contains($part['canonical_block_markup'], '"slug":"header"')) $fail("{$part['slug']} must not also reference the header");

// Every framed template references the layer once where the frame had it,
// keeps its footer reference, and renders the header exactly once.
$reference = '<!-- wp:template-part {"slug":"' . $slug . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
foreach ($framed as $template => $content) {
    if (str_contains($content, 'id="pinned-layer"')) $fail("{$template} must not inline the pinned layer");
    if (str_contains($content, '"slug":"header"')) $fail("{$template} renders the header through the shared layer");
    if (1 !== substr_count($content, $reference)) $fail("{$template} must reference {$slug} once");
    if (1 !== substr_count($content, '"slug":"footer"')) $fail("{$template} keeps its own footer reference");
    if (strpos($content, $reference) >= strpos($content, '"slug":"footer"')) $fail("{$template} keeps the pinned layer before the content, where the frame had it");
    $rendered = str_replace($reference, $layer['canonical_block_markup'], $content);
    if (1 !== substr_count($rendered, $headerReference)) $fail("{$template} renders the header exactly once");
    if (!str_contains($rendered, '<div class="wp-block-group app"><!-- wp:group {"anchor":"pinned-layer"')) $fail("{$template} renders the pinned layer as the app's first child");
}

// The frontend drops the shared layer's transport wrapper, so the pinned
// layer stays a direct child of `.app`.
$filters = array();
function add_filter($hook, $callback, ...$args): void { $GLOBALS['filters'][$hook][] = $callback; }
function add_action(...$args): void {}
function remove_action(...$args): void {}
function remove_filter(...$args): void {}
eval(preg_replace('/^<\?php\s*/', '', $writes['functions.php']['data']));
$inner = '<div id="pinned-layer" class="wp-block-group pinned"><div class="wp-block-template-part blocks-engine-shell-transport"><header class="wp-block-group site-header"></header></div></div>';
$rendered = '<div class="wp-block-template-part blocks-engine-shell-transport">' . $inner . '</div>';
foreach ($filters['render_block_core/template-part'] ?? array() as $callback) $rendered = $callback($rendered, array('attrs' => array('slug' => $slug, 'className' => 'blocks-engine-shell-transport', 'tagName' => 'div')));
if ($inner !== $rendered) $fail('the shared layer renders without its transport wrapper');
echo "shared-frame-shell-layer: passed\n";
