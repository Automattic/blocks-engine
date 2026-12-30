<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/fixtures/captured-components.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ShellCandidateDiscovery;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// The footer is inside the content root, NOT a body-level sibling. These
// engine-owned wrappers reproduce both device documents in the real capture.
$header = '<header><p>Shared header</p></header>';
$footer = '<footer><p>Shared footer</p></footer>';
$wrap = static function (string $main, string $source): string {
    // Each document's own CSS reaches the sidebar, as a post's pasted CSS does.
    $html = '<html><head><style>summary{letter-spacing:' . strlen($source) . 'px}</style></head><body>';
    foreach (array('desktop', 'mobile') as $device) {
        $html .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope=""><a href="#content">Skip to content</a>'
            . '<div class="wp-site-blocks"><header><p>Shared header</p></header>' . $main . '<footer><p>Shared footer</p></footer></div>'
            . '<div class="subscription-modal"><p>Subscribe</p></div><div><div class="profile-map">Profile</div></div>'
            . '<aside><details><summary>Archive</summary><p>2024</p></details></aside>'
            . '<div id="loading-overlay-' . $device . '" style="display:none"><p>Loading</p></div>'
            . '<div id="other-readers-' . $device . '"><p>Readers for ' . $source . '</p></div>'
            . '<img id="stats-' . $device . '" src="https://example.com/stats.gif" alt=""><p id="speak-' . $device . '">Notifications</p></div>';
    }
    return $html . '<script>void 0;</script></body></html>';
};
$fixture = require dirname(__DIR__) . '/fixtures/taxonomy/corroborated-category.php';
$fixture['files'][] = array('path' => 'stories/third.html', 'content' => '<article><h1>Third story</h1><p>Third full story.</p></article>', 'metadata' => array('post_type' => 'post'));
foreach ($fixture['files'] as $key => &$file) {
    $html = is_array($file) ? $file['content'] : $file;
    $main = str_replace(array($header, $footer), '', $html);
    if (is_array($file) && 'post' === ($file['metadata']['post_type'] ?? null)) {
        $main = '<main id="content">' . $main . '<div style="display:none"><p>Hidden article content ' . $file['path'] . '</p></div></main>';
    }
    if (is_array($file)) {
        $file['content'] = $wrap($main, $file['path']);
    } else $file = $wrap($main, (string) $key);
}
unset($file);
$fixture['files']['parts/header.html'] = $header;
$fixture['files']['parts/footer.html'] = $footer;
$result = (new ArtifactCompiler())->compile($fixture)->toArray();
$plan = $result['source_reports']['wordpress_site_plan'] ?? array();
$assert(array() !== $plan, 'The complete capture compiles to a site plan.');
$assert(1 === count($plan['taxonomy_entities']), 'The category materializes despite repeated document scaffolds.');
$entity = $plan['taxonomy_entities'][0];
$assert(str_contains($entity['archive']['presentation_markup'], '<!-- wp:query '), 'The category has a native query loop.');
$templates = array_column($plan['templates'], null, 'slug');
foreach (array('header', 'footer') as $area) {
    $parts = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => $area === $part['area']));
    $assert(1 === count($parts), 'Explicit and captured ' . $area . ' resolve to one part.');
    $assert('parts/' . $area . '.html' === $parts[0]['source_path'], 'The producer part keeps its source identity.');
    $assert('inline_shared_shell' === $parts[0]['placement']['kind'], 'The producer part binds at captured landmark positions.');
    foreach ($plan['pages'] as $page) {
        $assert(2 === substr_count($page['canonical_block_markup'], '"slug":"' . $area . '"'), 'Each captured device document references the same producer part.');
        $assert(!str_contains($page['canonical_block_markup'], 'Shared ' . $area), 'Captured chrome is not duplicated inline.');
    }
}
foreach ($plan['pages'] as $page) {
    if ('post' !== $page['post_type']) continue;
    $content = $page['canonical_block_markup'];
    $assert(!str_contains($content, 'loading-overlay-') && !str_contains($content, 'subscription-modal') && !str_contains($content, 'other-readers-'), 'Document siblings are not post content.');
    $assert(str_contains($content, 'Hidden article content'), 'Hidden article content stays in the article.');
    $assert(!isset($page['route_template']), 'Document chrome does not require a per-post route template.');
    $template = $templates['single']['canonical_block_markup'];
    $assert(!str_contains($template, 'other-readers-'), 'Per-post runtime output is absent from the shared template.');
    $diagnostics = array_filter($plan['diagnostics'], static fn(array $diagnostic): bool => 'wordpress_site_plan_document_chrome_varying_omitted' === $diagnostic['code'] && $page['source_path'] === ($diagnostic['source_path'] ?? '') && str_contains($diagnostic['anchor_or_class'] ?? '', 'other-readers-'));
    $assert(array() !== $diagnostics, 'Varying siblings have a diagnostic naming the source and anchor.');
    foreach (array('desktop', 'mobile') as $device) {
        $assert(1 === substr_count($template, 'id="loading-overlay-' . $device . '"'), 'Each device scaffold renders once from the post template.');
        $assert(str_contains($template, 'data-blocks-engine-capture-' . $device . '-document'), 'The scaffold retains its responsive scope.');
    }
}
$assert(1 === count(array_filter($plan['templates'], static fn(array $template): bool => 'single' === $template['slug'])), 'One shared single template is emitted.');
$assert(array() === array_filter(array_keys($templates), static fn(string $slug): bool => str_starts_with($slug, 'single-post-')), 'No document chrome per-post templates are emitted.');
$assert(2 === preg_match_all('/<details class="[^"]*(blocks-engine-disclosure-summary-[a-f0-9]{12})/', $templates['single']['canonical_block_markup'], $summaries), 'Each device document has one sidebar in the post template.');
$everywhere = implode('', array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null) && 'global' === ($asset['scopes'][0]['kind'] ?? null)), 'content'));
foreach (array_unique($summaries[1]) as $class) $assert(str_contains($everywhere, '.' . $class . '>summary{'), 'The shared summary keeps its rule on every post, whichever post it came from.');
$archive = $templates['category-field-notes']['canonical_block_markup'];
foreach (array('desktop', 'mobile') as $device) {
    $assert(1 === substr_count($archive, 'id="loading-overlay-' . $device . '"'), 'The archive retains one scaffold per device, outside the query cards.');
    $assert(strpos($archive, 'id="loading-overlay-' . $device . '"') > strpos($archive, '<!-- /wp:post-template -->'), 'The scaffold follows the query cards rather than belonging to a repeated card.');
}

// Boundary policy: position within an engine capture document, not hidden
// styling, is the evidence. Ordinary authored containers are not evidence.
$group = static fn(string $class, string $inner): string => '<!-- wp:group {"className":"' . $class . '"} --><div class="' . $class . '">' . $inner . '</div><!-- /wp:group -->';
$hidden = $group('hidden-inside-main', '<!-- wp:paragraph --><p>Keep me</p><!-- /wp:paragraph -->');
$main = '<!-- wp:group {"tagName":"main"} --><main>' . $hidden . '</main><!-- /wp:group -->';
$root = $group('content-root', $main);
$tail = $group('visible-scaffold', '<!-- wp:paragraph --><p>Once per page</p><!-- /wp:paragraph -->');
$separate = static function (string $markup, array $declarations = array()): array {
    $page = array('post_type' => 'post', 'source_path' => 'post.html', 'slug' => 'post', 'canonical_block_markup' => $markup);
    return (new ShellCandidateDiscovery(new RouteLinks('', '', array(), array(), null, array(), array())))->separateCaptureDocumentChrome(array($page), $declarations);
};
$flat = $group('data-blocks-engine-capture-desktop-document', $main . $tail);
$assert($flat === $separate($flat)['pages'][0]['canonical_block_markup'], 'A flat main/footer shape stays with ordinary shell extraction.');
$ordinary = $group('authored-document', $root . $tail);
$assert($ordinary === $separate($ordinary)['pages'][0]['canonical_block_markup'], 'Ordinary authored containers are untouched.');
$captured = $group('data-blocks-engine-capture-desktop-document', $root . $tail);
$split = $separate($captured);
$assert(str_contains($split['pages'][0]['canonical_block_markup'], 'Keep me') && !str_contains($split['pages'][0]['canonical_block_markup'], 'Once per page'), 'Main owns its hidden content; trailing visible scaffolds move.');
$assert(str_contains($split['chrome']['single'], 'Once per page'), 'Visible scaffolds survive in page chrome.');
$bound = array(array('payload' => array('entities' => array(array('bindings' => array(array('source_path' => 'post.html', 'search_block_markup' => $tail)))))));
$assert($captured === $separate($captured, $bound)['pages'][0]['canonical_block_markup'], 'Runtime-bound siblings stay with their source rather than losing their anchor.');
$sidePages = array();
foreach (array('home', 'about') as $slug) {
    $content = $group('content-root', '<!-- wp:group {"tagName":"main"} --><main><!-- wp:paragraph --><p>Unique ' . $slug . '</p><!-- /wp:paragraph --></main><!-- /wp:group -->');
    $sidePages[] = array('post_type' => 'post', 'source_path' => $slug . '.html', 'canonical_block_markup' => $group('data-blocks-engine-capture-desktop-document', $group('side-nav', '<!-- wp:paragraph --><p>Shared nav</p><!-- /wp:paragraph -->') . $content . $group('side-bar', '<!-- wp:paragraph --><p>Shared sidebar</p><!-- /wp:paragraph -->')));
}
$sides = (new ShellCandidateDiscovery(new RouteLinks('', '', array(), array(), null, array(), array())))->separateCaptureDocumentChrome($sidePages, array());
$assert(!str_contains($sides['pages'][0]['canonical_block_markup'], 'Shared nav') && !str_contains($sides['pages'][1]['canonical_block_markup'], 'Shared sidebar') && str_contains($sides['pages'][1]['canonical_block_markup'], 'Unique about'), 'Shared side regions on both sides of the content root leave route content.');
$navAt = strpos($sides['chrome']['single'], 'Shared nav'); $slotAt = strpos($sides['chrome']['single'], '<!-- wp:post-content /-->'); $barAt = strpos($sides['chrome']['single'], 'Shared sidebar');
$assert(false !== $navAt && false !== $slotAt && false !== $barAt && $navAt < $slotAt && $slotAt < $barAt, 'The shared document frame keeps nav, post content, and sidebar in source order inside one wrapper.');
$unbound = $group('unbound-scaffold', '<!-- wp:paragraph --><p>Shared scaffold</p><!-- /wp:paragraph -->');
$mixed = $separate($group('data-blocks-engine-capture-desktop-document', $root . $tail . $unbound), $bound);
$assert(str_contains($mixed['pages'][0]['canonical_block_markup'], 'Once per page') && !str_contains($mixed['pages'][0]['canonical_block_markup'], 'Shared scaffold'), 'One bound sibling does not prevent extracting its unbound neighbor.');
$assert(str_contains($mixed['chrome']['single'], 'Shared scaffold'), 'Unbound chrome survives beside a runtime-bound sibling.');

// A sidebar is one element while its content agrees, whatever its look. The
// copy placed is the one most posts have, and the first on a tie.
$sidebar = static fn(string $look, string $text = 'Archive', string $marker = '0'): string => $group('sidebar blocks-engine-semantic-' . str_repeat($marker, 12) . '-0', '<!-- wp:details {"className":"blocks-engine-disclosure-summary-' . str_repeat($marker, 12) . '"} --><details class="wp-block-details blocks-engine-disclosure-summary-' . str_repeat($marker, 12) . '" style="' . $look . '"><summary>' . $text . '</summary><!-- wp:paragraph --><p><a href="/2024">2024</a> <mark style="' . $look . '">new</mark></p><!-- /wp:paragraph --></details><!-- /wp:details -->');
$red = $sidebar('color:red', 'Archive', 'a'); $blue = $sidebar('color:blue', 'Archive', 'b'); $plain = $sidebar('', 'Archive', 'c');
foreach (array(
    'most posts agree on a look' => array(array($red, $blue, $blue), $blue, 0),
    'every look differs' => array(array($red, $blue, $plain), $red, 0),
    'each post holds two copies' => array(array($red . $plain, $plain . $blue, $plain . $blue), $blue . $plain, 0),
    'the text differs' => array(array($red, $sidebar('color:red', 'Reader 1', 'a'), $sidebar('color:red', 'Reader 2', 'a')), '', 3),
    'an image named by a style differs' => array(array($sidebar('background:url(1.png)'), $sidebar('background:url(2.png)'), $sidebar('background:url(3.png)')), '', 3),
) as $case => [$sidebars, $placed, $omitted]) {
    $posts = array();
    foreach ($sidebars as $index => $markup) $posts[] = array('post_type' => 'post', 'source_path' => 'post-' . $index . '.html', 'canonical_block_markup' => $group('data-blocks-engine-capture-desktop-document', $root . $markup));
    $result = (new ShellCandidateDiscovery(new RouteLinks('', '', array(), array(), null, array(), array())))->separateCaptureDocumentChrome($posts, array());
    $expected = '' === $placed ? array() : array('single' => $group('data-blocks-engine-capture-desktop-document', '<!-- wp:post-content /-->' . $placed));
    $assert($expected === $result['chrome'], 'Sidebar shared when ' . $case . '.');
    $assert(array_fill(0, $omitted, 'wordpress_site_plan_document_chrome_varying_omitted') === array_column($result['diagnostics'], 'code'), 'Sidebar diagnosed when ' . $case . '.');
    foreach ($result['pages'] as $page) $assert(!str_contains($page['canonical_block_markup'], '<details'), 'No post keeps its own sidebar when ' . $case . '.');
}

// Shared identity ignores responsive id suffixes.
$posts = array();
foreach (array(0, 1, 2) as $index) {
    $scaffold = $group('stable-scaffold', '<!-- wp:paragraph {"anchor":"scaffold' . (1 === $index ? '--data-blocks-engine-capture-mobile' : '') . '"} --><p id="scaffold' . (1 === $index ? '--data-blocks-engine-capture-mobile' : '') . '">Shared</p><!-- /wp:paragraph -->');
    $posts[] = array('post_type' => 'post', 'source_path' => 'post-' . $index . '.html', 'canonical_block_markup' => $group('data-blocks-engine-capture-desktop-document', $root . $scaffold));
}
$shared = (new ShellCandidateDiscovery(new RouteLinks('', '', array(), array(), null, array(), array())))->separateCaptureDocumentChrome($posts, array());
$assert(1 === substr_count($shared['chrome']['single'], '<p id="scaffold">Shared</p>'), 'A device id suffix does not split shared chrome.');
$posts[] = array('post_type' => 'post', 'source_path' => 'without-chrome.html', 'canonical_block_markup' => $root);
$intersection = (new ShellCandidateDiscovery(new RouteLinks('', '', array(), array(), null, array(), array())))->separateCaptureDocumentChrome($posts, array());
$assert(array() === $intersection['chrome'], 'The intersection includes posts with no capture chrome.');
$ambiguous = $group('data-blocks-engine-capture-desktop-document', $root . $root . $tail);
$assert($ambiguous === $separate($ambiguous)['pages'][0]['canonical_block_markup'], 'Ambiguous main-owning roots are untouched.');

// The home page holds its own footer once per device, so every other route
// gets a template of its own. The posts' own templates still render the dialog
// their button opens, inside the one captured document.
$route = static function (string $title, array $devices, string $main, string $footerClass, string $tail = ''): string {
    $body = '';
    foreach ($devices as $device) {
        $suffix = 'desktop' === $device ? '' : '--data-blocks-engine-capture-' . $device;
        $body .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope=""><div class="site-root">'
            . '<header id="site-header' . $suffix . '"><a href="/">Example Journal</a></header><main id="main' . $suffix . '">' . $main . '</main>'
            . '<footer id="site-footer' . $suffix . '" class="' . $footerClass . '"><a href="/about/">About</a><p>Example footer</p></footer></div>' . $tail . '</div>';
    }
    return '<!doctype html><html><head><title>' . $title . '</title><style>.wide{padding:40px}.plain{padding:10px}</style></head><body>' . $body . '</body></html>';
};
$dialog = '<div role="dialog" id="topics" hidden aria-label="Topics"><ul><li><a href="/news/">News</a></li><li><a href="/tips/">Tips</a></li></ul></div>';
$files = array(array('path' => 'index.html', 'content' => $route('Home', array('desktop', 'mobile'), '<h1>Home</h1><p>Welcome.</p>', 'wide')));
foreach (array('about', 'contact') as $slug) $files[] = array('path' => $slug . '/index.html', 'content' => $route($slug, array('desktop'), '<h1>' . $slug . '</h1><p>All of ' . $slug . '.</p>', 'plain'), 'metadata' => array('post_type' => 'page', 'title' => $slug));
foreach (array('one', 'two', 'three') as $slug) $files[] = array('path' => 'post/' . $slug . '/index.html', 'content' => $route('Story ' . $slug, array('desktop'), '<button type="button" aria-controls="topics" aria-expanded="false" aria-haspopup="dialog">Choose topic</button><article><h1>Story ' . $slug . '</h1><p>Text of ' . $slug . '.</p></article>', 'plain', $dialog), 'metadata' => array('post_type' => 'post', 'title' => 'Story ' . $slug));
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$excluded = array_merge(...array_map(static fn(array $part): array => $part['placement']['excluded_template_slugs'] ?? array(), $plan['template_parts']));
$assert(in_array('single', $excluded, true), 'The home footer part keeps the posts off the generic frame.');
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
foreach ($plan['pages'] as $page) {
    if ('post' !== $page['post_type']) continue;
    $rendered = $templates[$page['route_template'] ?? 'single'] . $page['canonical_block_markup'];
    $assert(1 === substr_count($rendered, '>Choose topic<') && 1 === substr_count($rendered, '>Tips<'), 'A post renders its button and the dialog it opens: ' . $page['source_path']);
    $assert(1 === preg_match_all('/<div class="[^"]*data-blocks-engine-capture-desktop-document/', $rendered), 'The captured document box is not nested in itself.');
    $assert(strpos($rendered, '>Tips<') > strpos($rendered, '"slug":"footer"'), 'The dialog follows the footer, as in the source.');
}

// The capture report opens the dialog on two of the three posts. Those two
// render it, although the third has none.
$panel = '<div role="dialog" aria-modal="true" style="display:block"><ul><li><a href="/news/">News</a></li><li><a href="/tips/">Tips</a></li></ul></div>';
$state = array('status' => 'captured', 'trigger' => array('selector' => '#choose', 'tag' => 'button', 'label' => 'Choose topic', 'dataBindings' => array()), 'dialog' => array('selector' => 'body > div:nth-of-type(2)', 'tag' => 'div', 'html' => $panel, 'htmlBytes' => strlen($panel), 'htmlTruncated' => false));
$routes = array(); $captured = array();
foreach ($files as $index => $file) {
    $slug = basename(dirname($file['path']));
    $url = 'https://example.test/' . ('index.html' === $file['path'] ? '' : dirname($file['path']) . '/');
    $routes[] = array('url' => $url, 'path' => $file['path']);
    if ('post' !== ($file['metadata']['post_type'] ?? null)) continue;
    $files[$index]['content'] = $route('Story ' . $slug, array('desktop'), '<button id="choose" type="button">Choose topic</button><article><h1>Story ' . $slug . '</h1><p>Text of ' . $slug . '.</p></article>', 'plain');
    if ('three' !== $slug) $captured[] = array('sourceUrl' => $url, 'components' => captured_components(array($state)));
}
$files[] = array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => $routes), JSON_UNESCAPED_SLASHES));
$files[] = array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => $captured), JSON_UNESCAPED_SLASHES));
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
foreach ($plan['pages'] as $page) {
    if ('post' !== $page['post_type'] || str_contains($page['source_path'], 'three')) continue;
    $rendered = $templates[$page['route_template'] ?? 'single'] . $page['canonical_block_markup'];
    $assert(str_contains($rendered, '<div id="choose"') && str_contains($rendered, '"data-blocks-engine-triggers":"choose"'), 'A post keeps the dialog its button opens when another post has none: ' . $page['source_path']);
}

echo "capture-document-trailing-chrome: passed\n";
