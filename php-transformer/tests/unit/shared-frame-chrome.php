<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// Chrome a captured frame repeats around every page (a scroll marker, a
// back-to-top control and a chat link with an image after the app shell) is stored once and referenced from
// each generated template, instead of being inlined into every template. The
// template two pages with a frame of their own share references it too.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$style = '<style>.chat{position:fixed;right:0;bottom:60px}.app{min-height:100vh}.rule{height:4px;background:#116dff}.marker{height:0;overflow:hidden}.to-top{display:inline-block;padding:8px 16px;border-radius:24px;background:#fff;color:#116dff}#root>.to-top{margin:12px}</style>';
$noticeText = trim(str_repeat('The community garden opens on Saturday. ', 8));
$notice = '<p>' . $noticeText . '</p>';
$page = static fn(string $title, string $frame = '', string $variant = ''): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><div id="root">' . $frame
    . '<div class="app"><header><strong>Atelier</strong><nav><a href="/">Home</a><a href="/about/">About</a></nav></header>'
    . '<main><section><h1>' . $title . '</h1><p>Read about ' . $title . ' and the work we do.</p></section></main>'
    . '<footer><p>Atelier contact details</p></footer></div>'
    . '<div id="BOTTOM" class="marker"><span>bottom of page</span></div><a class="to-top" href="#root">Back to top</a>'
    . '<div class="chat"><p><a href="https://chat.example/1" title="Chat"><img src="/chat.png" alt="Chat with us" width="60" height="60"></a> Write to us</p></div>'
    . ($variant === '' ? '' : '<div id="common-notice">' . $notice . '</div><div id="' . $variant . '-wide">' . $notice . '</div>')
    . ($variant === 'long' ? '<div id="long-compact">' . $notice . '</div>' : '')
    . '</div></body></html';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home'),
    'about/index.html' => $page('About'),
    'contact/index.html' => $page('Contact'),
    'privacy/index.html' => $page('Privacy', '<div class="rule"></div>', 'long'),
    'terms/index.html' => $page('Terms', '<div class="rule"></div>', 'short'),
    'policies/index.html' => $page('Policies', '<div class="rule"></div>', 'short'),
    'bulletin/index.html' => '<html><head><title>Bulletin</title></head><body><main><h1>Bulletin</h1>' . $notice . '</main></body></html>',
    'chat.png' => (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
)))->toWordPressSitePlanView()['wordpress_site_plan'];

$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$writes = array_column($plan['writes'], 'payload', 'target_path');
$framed = array_filter($templates, static fn(string $markup): bool => str_contains($markup, 'id="root"'));
if (count($framed) < 3) $fail('the fixture should render several framed templates');
if (array() === array_filter(array_keys($framed), static fn(string $slug): bool => str_starts_with($slug, 'page-shared-'))) $fail('the two pages with their own frame should share a template');

// No template inlines the repeated chrome; each piece is stored in one part
// that every framed template references where the frame had it.
$declared = array_column(json_decode($writes['theme.json']['data'], true)['templateParts'] ?? array(), 'area', 'name');
$shared = array();
foreach (array('bottom of page', 'Back to top', 'Chat with us') as $text) {
    $holders = array_keys(array_filter($parts, static fn(string $markup): bool => str_contains($markup, $text)));
    if (1 !== count($holders)) $fail("'{$text}' should be stored in exactly one part, found " . count($holders));
    $shared[$text] = $holders[0];
}
if ($shared['bottom of page'] === $shared['Back to top']) $fail('sibling chrome subtrees are stored as their own parts');
foreach ($shared as $text => $slug) {
    $markup = $parts[$slug];
    if (($writes['parts/' . $slug . '.html']['data'] ?? null) !== $markup) $fail("the {$slug} part must be written to the theme");
    if ('uncategorized' !== ($declared[$slug] ?? null)) $fail("the {$slug} part must be declared in theme.json");
    // The header and footer stay template references, not nested in chrome.
    if (str_contains($markup, 'wp:template-part') || str_contains($markup, 'wp:post-content')) $fail('shared chrome must not carry the shell or the content slot');
    $reference = '<!-- wp:template-part {"slug":"' . $slug . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->';
    foreach ($framed as $template => $content) {
        if (str_contains($content, $text)) $fail("{$template} must not inline the repeated frame chrome '{$text}'");
        if (1 !== substr_count($content, $reference)) $fail("{$template} must reference {$slug} once");
        if (strpos($content, $reference) <= strpos($content, '"slug":"footer"')) $fail("{$template} must keep {$slug} after the app shell, where the frame had it");
    }
}
// An owner tells the parts apart by what they show.
$titles = array_column(json_decode($writes['theme.json']['data'], true)['templateParts'], 'title', 'name');
if (count($titles) !== count(array_unique($titles))) $fail('every part needs its own title: ' . json_encode($titles));
foreach (array('bottom of page' => 'bottom of page', 'Back to top' => 'Back to top', 'Chat with us' => 'Write to us') as $text => $title) {
    if ($title !== $titles[$shared[$text]]) $fail("the part showing '{$text}' should be titled '{$title}', got '{$titles[$shared[$text]]}'");
}
// The two notice frames share a whole panel and repeat the same paragraph
// outside it. The paragraph must be shared without changing its positions.
$rendered = ThemeTemplates::rendered($plan);
$noticeBlock = '<!-- wp:paragraph -->' . $notice . '<!-- /wp:paragraph -->';
$contents = array_column($plan['pages'], 'canonical_block_markup', 'source_path');
if (1 !== substr_count($contents['bulletin/index.html'] ?? '', $noticeBlock)) $fail('the unframed bulletin must retain its own copy of the notice');
$noticeParts = array_keys($parts, $noticeBlock, true);
if (1 !== count($noticeParts)) $fail('store the notices outside the shared panel in one part');
if (1 !== preg_match('~^The community garden opens on Saturday\.(?:…)?(?: \d)?$~u', $titles[$noticeParts[0]])) $fail('a long text gives a short title: ' . $titles[$noticeParts[0]]);
foreach (array('long' => 3, 'short' => 2) as $variant => $copies) {
    $owners = array_keys(array_filter($rendered, static fn(string $markup): bool => str_contains($markup, 'id="' . $variant . '-wide"')));
    if (1 !== count($owners)) $fail("expected one {$variant} notice frame");
    $template = $owners[0];
    if (str_contains($templates[$template], $noticeText) || $copies - 1 !== substr_count($templates[$template], '"slug":"' . $noticeParts[0] . '"')) $fail('reference the shared notice at each position outside the panel');
    if ($copies !== substr_count($rendered[$template], $noticeText)) $fail("{$template} must keep all {$copies} notices after expanding parts");
    $positions = array('common-notice', $variant . '-wide');
    if ('long' === $variant) $positions[] = 'long-compact';
    foreach ($positions as $id) {
        if (1 !== preg_match('~<div id="' . $id . '"[^>]*><!-- wp:paragraph --><p>' . preg_quote($noticeText, '~') . '</p>~', $rendered[$template])) $fail("{$template} must keep the notice inside {$id}");
    }
}
if (!str_contains($parts[$shared['bottom of page']], 'id="BOTTOM"')) $fail('the shared marker keeps its anchor');
$slug = $shared['Back to top'];

// The frontend keeps the frame's DOM: the transport wrapper is removed, so
// `#root > .to-top` still matches.
$filters = array();
function add_filter($hook, $callback, ...$args): void { $GLOBALS['filters'][$hook][] = $callback; }
function add_action(...$args): void {}
function remove_action(...$args): void {}
function remove_filter(...$args): void {}
function get_theme_file_uri(string $path): string { return 'https://site.example/theme/' . $path; }
eval(preg_replace('/^<\?php\s*/', '', $writes['functions.php']['data']));
$inner = '<div class="wp-block-buttons"><div class="wp-block-button to-top"><a class="wp-block-button__link" href="#root">Back to top</a></div></div>';
$wrapped = '<div class="wp-block-template-part blocks-engine-shell-transport">' . $inner . '</div>';
$rendered = $wrapped;
foreach ($filters['render_block_core/template-part'] ?? array() as $callback) $rendered = $callback($rendered, array('attrs' => array('slug' => $slug, 'className' => 'blocks-engine-shell-transport', 'tagName' => 'div')));
if ($inner !== $rendered) $fail('the shared chrome renders without its transport wrapper');
// An image in a shared part gets its theme URL, as it did in the template.
$slug = $shared['Chat with us'];
$rendered = '<div class="wp-block-template-part blocks-engine-shell-transport">' . $parts[$slug] . '</div>';
foreach ($filters['render_block_core/template-part'] ?? array() as $callback) $rendered = $callback($rendered, array('attrs' => array('slug' => $slug, 'className' => 'blocks-engine-shell-transport', 'tagName' => 'div')));
if (str_contains($rendered, '{{') || 1 !== preg_match('~<img[^>]*src="https://site\.example/theme/[^"]*chat\.png"~', $rendered)) $fail('the shared image resolves to its theme file: ' . $rendered);
echo "shared-frame-chrome: passed\n";
