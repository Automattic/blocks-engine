<?php
declare(strict_types=1);

// A hosted blog (no <main>) lists each label's posts as dated full-post
// cards in a posts column, below a "Showing posts with label" bar and beside
// a sidebar of list widgets (an archive tree and a label list). A card is
// the post's own article: never a range that also holds the status bar or
// the sidebar, whether the label lists one post or several (#7675).

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); exit(1); } };

$long = static fn(string $topic): string => 'This entry about the ' . $topic . ' gathers what the season taught: how the light moves across the hills before noon, where the path bends past the old wall, and which of the fields still hold water late into the summer months.';
$posts = array(
    '2026/04/north-field.html' => array('North field', 'Friday, April 10, 2026', '2026-04-10T08:00:00Z', '8:00 AM', '<p>' . $long('north field') . '</p><p>The gate was open.</p><div class="separator"><img src="https://images.example.org/gate.jpg" alt="Gate"></div><p>We stayed on the path.</p>', array('walks', 'fields')),
    '2026/03/stone-bridge.html' => array('Stone bridge', 'Monday, March 16, 2026', '2026-03-16T09:30:00Z', '9:30 AM', '<p>' . $long('stone bridge') . '</p><p>The arches held.</p><br><p>Moss covered the rail.</p>', array('walks')),
    '2026/02/quiet-orchard.html' => array('Quiet orchard', 'Sunday, February 8, 2026', '2026-02-08T15:10:00Z', '3:10 PM', '<div>' . $long('orchard') . '</div><div>No fruit yet.</div>', array('walks', 'trees')),
    '2025/11/river-bend.html' => array('River bend', 'Tuesday, November 4, 2025', '2025-11-04T07:45:00Z', '7:45 AM', '<div>' . $long('river bend') . '</div><div>The water ran clear.</div>', array('fields')),
    '2025/10/old-mill.html' => array('Old mill', 'Saturday, October 18, 2025', '2025-10-18T11:20:00Z', '11:20 AM', '<div>' . $long('old mill') . '</div><div>The wheel still turns.</div>', array('fields', 'trees')),
);
$labels = array();
foreach ($posts as $route => $post) foreach ($post[5] as $label) $labels[$label][] = $route;
$labels['stillness'] = array('2025/11/river-bend.html');
$posts['2025/11/river-bend.html'][5][] = 'stillness';

$header = '<header><div class="header-outer"><h1 class="title"><a href="/index.html">Field Journal</a></h1><p class="description">Notes from walks around the valley.</p></div></header>';
$footer = '<footer><div class="footer-outer"><div class="widget Profile"><h2>About Me</h2><p>A walker who writes.</p></div></div></footer>';
$sidebar = '<div class="column-right-outer"><aside><div class="sidebar section">'
    . '<div class="widget BlogArchive"><h2>Blog Archive</h2><div class="widget-content"><ul class="hierarchy">'
    . '<li class="archivedate expanded"><a class="post-count-link" href="/2026/index.html">2026</a> <span class="post-count">(3)</span>'
    . '<ul class="hierarchy"><li class="archivedate expanded"><a class="post-count-link" href="/2026/04/index.html">Apr</a> <span class="post-count">(1)</span><ul class="posts"><li><a href="/2026/04/north-field.html">North field</a></li></ul></li></ul>'
    . '<ul class="hierarchy"><li class="archivedate collapsed"><a class="post-count-link" href="/2026/03/index.html">Mar</a> <span class="post-count">(1)</span></li></ul>'
    . '<ul class="hierarchy"><li class="archivedate collapsed"><a class="post-count-link" href="/2026/02/index.html">Feb</a> <span class="post-count">(1)</span></li></ul></li></ul>'
    . '<ul class="hierarchy"><li class="archivedate collapsed"><a class="post-count-link" href="/2025/index.html">2025</a> <span class="post-count">(2)</span></li></ul></div></div>'
    . '<div class="widget Label"><h2>Labels</h2><div class="widget-content list-label-widget-content"><ul>';
foreach ($labels as $label => $routes) $sidebar .= '<li><a dir="ltr" href="/search/label/' . $label . '/index.html">' . $label . '</a> <span dir="ltr">(' . count($routes) . ')</span></li>';
$sidebar .= '</ul></div></div></div></aside></div>';
$page = static function (string $title, string $column) use ($header, $footer, $sidebar): string {
    return '<!doctype html><html><head><title>' . $title . '</title></head><body><div class="content"><div class="content-outer"><div class="content-inner">' . $header
        . '<div class="main-outer"><div class="region-inner main-inner"><div class="columns-inner"><div class="column-center-outer"><div class="column-center-inner"><div class="main section"><div class="widget Blog"><div class="blog-posts hfeed">' . $column
        . '</div></div></div></div></div>' . $sidebar . '</div></div></div>' . $footer . '</div></div></div></body></html>';
};
$labelLinks = static fn(array $post): string => '<span class="post-labels">Labels: ' . implode(', ', array_map(static fn(string $label): string => '<a href="/search/label/' . $label . '/index.html" rel="tag">' . $label . '</a>', $post[5])) . '</span>';
$card = static function (string $route, array $post, bool $single) use ($labelLinks): string {
    $id = (string) crc32($route);
    $title = $single ? $post[0] : '<a href="/' . $route . '">' . $post[0] . '</a>';
    return '<div class="date-outer" style="height: auto !important"><h2 class="date-header"><span>' . $post[1] . '</span></h2><div class="date-posts" style="height: auto !important"><div class="post-outer">'
        . '<div class="post hentry" itemprop="blogPost" itemscope="itemscope" itemtype="http://schema.org/BlogPosting"><meta content="' . $id . '" itemprop="postId"><a name="' . $id . '"></a>'
        . '<h3 class="post-title entry-title" itemprop="name">' . $title . '</h3><div class="post-header"><div class="post-header-line-1"></div></div>'
        . '<div class="post-body entry-content" id="post-body-' . $id . '" itemprop="description articleBody">' . $post[4] . '<div style="clear: both;"></div></div>'
        . '<div class="post-footer"><div class="post-footer-line post-footer-line-1"><span class="post-author vcard">Posted by <span class="fn" itemprop="author" itemscope="itemscope" itemtype="http://schema.org/Person"><a class="g-profile" href="https://profiles.example.org/robin" rel="author" title="author profile"><span itemprop="name">Robin Hale</span></a></span></span> '
        . '<span class="post-timestamp">at <a class="timestamp-link" href="/' . $route . '" rel="bookmark" title="permanent link"><abbr class="published" itemprop="datePublished" title="' . $post[2] . '">' . $post[3] . '</abbr></a></span> '
        . '<span class="post-comment-link"><a class="comment-link" href="https://comments.example.org/post/' . $id . '">No comments:</a></span></div>'
        . '<div class="post-footer-line post-footer-line-2">' . $labelLinks($post) . '</div></div>'
        . '</div></div><div class="inline-ad"><!-- ad slot --></div></div></div>';
};
$status = static fn(string $label): string => '<div class="status-msg-wrap"><div class="status-msg-body">Showing posts with label <b>' . $label . '</b>. <a href="/index.html">Show all posts</a></div></div><div style="clear: both"></div>';
$pager = '<div class="blog-pager"><a class="home-link" href="/index.html">Home</a></div>';

// The export's content index declares each post's date and labels, and
// each label archive's term.
$files = array();
$add = static function (string $path, string $content, array $declared = array()) use (&$files): void {
    $route = '/' . preg_replace('~(?:/?index)?\.html$~', '', $path);
    $files[] = array('path' => $path, 'content' => $content, 'metadata' => array('route_path' => '' === trim($route, '/') ? '/' : $route) + (array() === $declared ? array() : array('declared_content' => $declared)) + (isset($declared['published']) ? array('post_type' => 'post') : array()));
};
$home = '';
foreach ($posts as $route => $post) {
    $document = $page($post[0] . ' | Field Journal', $card($route, $post, true) . $pager);
    if ('2025/10/old-mill.html' === $route) $document = str_replace('>Blog Archive</h2>', '>Mill Archive</h2>', $document);
    $add($route, $document, array('title' => $post[0], 'slug' => basename($route, '.html'), 'published' => $post[2], 'author' => 'Robin Hale', 'terms' => $post[5]));
    $home .= $card($route, $post, false);
}
$add('index.html', $page('Field Journal', $home . $pager));
foreach ($labels as $label => $routes) {
    $cards = '';
    foreach ($routes as $route) $cards .= $card($route, $posts[$route], false);
    $add('search/label/' . $label . '/index.html', $page('Field Journal: ' . $label, $status($label) . $cards . $pager), array('term_archive' => array('name' => $label)));
}

$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
$writes = array_column($plan['writes'], null, 'target_path');
$pages = array_column($plan['pages'], null, 'source_path');
$north = $pages['2026/04/north-field.html'];
$stone = $pages['2026/03/stone-bridge.html'];
$shared = $north['route_template'] ?? 'single';
$assert($shared === ($stone['route_template'] ?? 'single'), 'posts with the same layout share a single template', array($shared, $stone['route_template'] ?? null));
// Chrome that several designs print is a template part.
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$rendered = static fn(string $slug): string => (string) preg_replace_callback('~<!-- wp:template-part \{"slug":"([^"]+)"[^>]*/-->~', static fn(array $match): string => $parts[$match[1]] ?? '', $writes['templates/' . $slug . '.html']['payload']['data'] ?? '');
$single = $rendered($shared);
foreach (array('post-date', 'post-title', 'post-content') as $block) $assert(str_contains($single, '<!-- wp:' . $block), 'the shared template renders ' . $block);
$assert(str_contains($single, 'Blog Archive'), 'the sidebar stays in the template');
$assert(2 === count(array_filter($plan['pages'], static fn(array $entry): bool => 'post' === $entry['post_type'] && !isset($entry['route_template']))), 'a design posts share is the generic single template');
$assert(str_contains($rendered('single'), 'Blog Archive'), 'a new post gets the sidebar');
$frameHooks = array();
foreach ($plan['theme']['bootstrap_units'] as $unit) {
    if ('template_frame' === $unit['feature']) $frameHooks[] = $unit['hook'];
}
$assert(in_array('render_block_core/group', $frameHooks, true), 'the shared single chrome renderer is reported under template_frame');
$mill = $pages['2025/10/old-mill.html']['route_template'] ?? 'single';
$assert($mill !== $shared && str_contains($rendered($mill), 'Mill Archive'), 'a different sidebar keeps its own template');
foreach (array($north, $stone) as $post) {
    $assert(!str_contains($post['canonical_block_markup'], 'Blog Archive'), 'the article body excludes the sidebar');
    $fragments = json_decode($post['metadata']['post_meta']['blocks_engine_single_chrome'] ?? '{}', true);
    $assert(str_contains($fragments['post-footer'] ?? '', 'https://comments.example.org/post/' . crc32($post['source_path'])), 'the footer keeps its own comment link');
}
$template = static function (string $label) use ($writes, $assert): string {
    $paths = array_values(array_filter(array_keys($writes), static fn(string $path): bool => (bool) preg_match('~^templates/(?:tag|category)-' . $label . '\.html$~', $path)));
    $assert(1 === count($paths), 'the ' . $label . ' label archive has a term template', array_keys($writes));
    return (string) ($writes[$paths[0]]['payload']['data'] ?? '');
};
$sidebarText = array('Blog Archive', 'post-count', 'archivedate', 'Labels</h2>', 'list-label-widget-content');
foreach (array('walks', 'fields', 'trees', 'stillness') as $label) {
    $markup = $template($label);
    $loopCount = preg_match_all('/<!-- wp:post-template\b.*?<!-- \/wp:post-template -->/s', $markup, $loops);
    $assert(1 === $loopCount && 1 === substr_count($markup, '<!-- wp:query '), $label . ': the archive lists its posts through one query loop');
    $card = $loops[0][0];
    foreach (array_merge($sidebarText, array('Showing posts with label', 'status-msg', 'column-right-outer', 'blog-pager')) as $chrome) {
        $assert(!str_contains($card, $chrome), $label . ': the card does not repeat sibling widgets (' . $chrome . ')', $card);
    }
    $assert(str_contains($card, '<!-- wp:post-title'), $label . ': the card renders the post title', $card);
    $assert(str_contains($card, '<!-- wp:post-date'), $label . ': the card renders the post date', $card);
    $assert(1 === substr_count($card, '<!-- wp:post-content'), $label . ': the card renders exactly one post content slot', $card);
    $assert(str_contains($markup, 'Showing posts with label'), $label . ': the status bar stays outside the loop', $markup);
    foreach (array('This entry about the', 'The gate was open.', 'The arches held.', 'Moss covered the rail.', 'No fruit yet.', 'The water ran clear.', 'The wheel still turns.', 'gate.jpg') as $body) {
        $assert(!str_contains($markup, $body), $label . ': no post body is copied into the template: ' . $body, $markup);
    }
}
$declined = array_values(array_filter(array_merge($plan['diagnostics'] ?? array(), $plan['findings'] ?? array()), static fn(array $d): bool => 'wordpress_site_plan_listing_query_declined' === ($d['code'] ?? null) && str_starts_with((string) ($d['source_path'] ?? ''), 'search/label/')));
$assert(array() === $declined, 'no label listing query is declined', $declined);

fwrite(STDOUT, "label archive card bounded by post: passed\n");
