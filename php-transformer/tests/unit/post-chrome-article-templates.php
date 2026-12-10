<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

// Each row names a fixture builder, compiler options, expected outcomes, and
// the checks that interpret those outcomes. Only compile each artifact once.

// The rich-header and mixed-link fixtures use the same journal shell.
$document = static fn(string $title, string $head, string $main): string => '<!doctype html><html><head><title>' . $title . '</title>' . $head . '</head><body><header><nav><a href="/">Home</a><a href="/journal/">Journal</a></nav></header><main>' . $main . '</main><footer><p>Footer</p></footer></body></html>';
$titles = array('first' => 'First story', 'second' => 'Second story', 'third' => 'Third story');
$slugs = array_keys($titles);

// #4676: rich header fields, a lead image, a weekday date and related cards
// wrapped in a grid all get native slots in one shared single template.
$richHeaderFiles = static function (array $ledes) use ($document, $titles, $slugs): array {
    $files = array('index.html' => $document('Home', '', '<h1>Home</h1><p>Welcome.</p>'), 'img/clock.svg' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><rect width="1" height="1"/></svg>');
    $dates = array('Thursday, January 1, 2026', 'Sunday, February 1, 2026', 'Sunday, March 1, 2026');
    foreach ($slugs as $position => $slug) {
        $next = $slugs[($position + 1) % count($slugs)];
        $head = '<meta name="description" content="SEO summary for ' . $slug . '."><script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"' . $titles[$slug] . '","datePublished":"2026-0' . ($position + 1) . '-01"}</script>';
        $files['journal/' . $slug . '/index.html'] = $document($titles[$slug], $head, '<article><header class="center"><span class="pill">Journal</span><h1>' . $titles[$slug] . '</h1><p class="lede">' . $ledes[$slug] . '</p><div class="byline"><time datetime="2026-0' . ($position + 1) . '-01">' . $dates[$position] . '</time><p class="read"><img src="/img/clock.svg" alt="">' . ($position + 3) . ' min read</p></div></header><figure class="lead"><img src="/img/' . $slug . '.jpg" alt=""></figure><div class="body"><p>Body text for ' . $slug . '.</p><h2>Section of ' . $slug . '</h2><p>More body for ' . $slug . '.</p></div><aside class="author"><p>Written by</p><h3>The Team</h3></aside></article><div class="related"><h2>Related posts</h2><div class="grid"><a href="/journal/' . $next . '/" class="card"><img src="/img/' . $next . '.jpg" alt=""><h3>' . $titles[$next] . '</h3><p>' . $ledes[$next] . '</p></a></div></div>');
        $files['img/' . $slug . '.jpg'] = 'image';
    }
    return $files;
};

$richHeaderCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $ledes = $expect['ledes'];
    $slugs = array_keys($ledes);
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    if (count($ledes) !== count($posts)) $failures[] = $case . ': all Article posts';
    $templates = array_values(array_filter($plan['templates'], static fn(array $entry): bool => str_starts_with($entry['slug'], 'single')));
    if (1 !== count($templates)) $failures[] = $case . ': one shared single template';
    $template = $templates[0]['canonical_block_markup'] ?? '';
    foreach ($plan['templates'] as $entry) {
        if (preg_match('/Lede| min read|First story|Second story|Third story/', $entry['canonical_block_markup'])) $failures[] = $case . ': ' . $entry['slug'] . ' excludes post-specific text';
    }
    $keys = array();
    $bodyWrapper = false;
    foreach ((new BlockMarkupIndex($template))->ranges() as $range) {
        $slice = substr($template, $range['offset'], $range['length']);
        if (!preg_match('/^<!-- wp:[^ ]+ (\{[^\n]*?\}) -->/', $slice, $match)) continue;
        $attrs = json_decode($match[1], true);
        $classes = explode(' ', $attrs['className'] ?? '');
        if (in_array('center', $classes, true) && str_contains($slice, '<!-- wp:post-content')) $failures[] = $case . ': body outside centered header';
        if (in_array('body', $classes, true)) $bodyWrapper = str_contains($slice, '<!-- wp:post-content');
        foreach (array('lede', 'read') as $field) {
            if (!in_array($field, $classes, true)) continue;
            $binding = $attrs['metadata']['bindings']['content'] ?? array();
            if ('core/post-meta' !== ($binding['source'] ?? null)) $failures[] = $case . ': ' . "$field uses native post meta";
            $keys[$field] = $binding['args']['key'] ?? '';
        }
    }
    if (!$bodyWrapper) $failures[] = $case . ': post-content in body container';
    if (!str_contains($template, '<!-- wp:post-featured-image')) $failures[] = $case . ': lead image is the featured image';
    if (!str_contains($template, '"format":"' . $expect['dateFormat'] . '"')) $failures[] = $case . ': post date keeps its weekday format';
    if (2 !== count($keys)) $failures[] = $case . ': both header fields bound';
    if (false === strpos($template, '<!-- wp:query') || strpos($template, '<!-- wp:query') < strpos($template, 'The Team') || !str_contains($template, '<!-- wp:post-template')) $failures[] = $case . ': related query after author';
    foreach ($posts as $post) {
        $slug = basename(dirname($post['source_path']));
        $position = array_search($slug, $slugs, true);
        if (($post['route_template'] ?? 'single') !== ($templates[0]['slug'] ?? null)) $failures[] = $case . ': ' . $slug . ' uses the shared template';
        $meta = $post['metadata']['post_meta'] ?? array();
        if (($meta[$keys['lede'] ?? ''] ?? null) !== $ledes[$slug]) $failures[] = $case . ': ' . $slug . ' preserves its rich lede';
        if (($position + 3) . ' min read' !== trim(strip_tags($meta[$keys['read'] ?? ''] ?? ''))) $failures[] = $case . ': ' . $slug . ' preserves its read time';
        if (!str_contains($post['canonical_block_markup'], 'More body for ' . $slug)) $failures[] = $case . ': ' . $slug . ' preserves its body';
        if (!isset($post['metadata']['featured_image'])) $failures[] = $case . ': ' . $slug . ' has its own featured image';
    }
    foreach ($plan['diagnostics'] as $diagnostic) {
        if ('wordpress_site_plan_content_lost' === ($diagnostic['code'] ?? null)) $failures[] = $case . ': no content lost: ' . json_encode($diagnostic);
    }
    $resolved = (new WordPressSitePlanResolver())->resolve($plan, array('theme_uri' => 'https://example.test/wp-content/themes/site'));
    foreach ($resolved['pages'] as $page) {
        foreach ($page['metadata']['post_meta'] ?? array() as $value) if (str_contains($value, '{{wordpress-site-plan:') || (str_contains($value, '<img') && !str_contains($value, 'https://example.test/'))) $failures[] = $case . ': ' . $page['source_path'] . ' post fields carry resolved asset URLs: ' . $value;
    }
};

// Posts share a link ("Visit the shop") inside a row whose other link varies.
// Factoring post chrome must keep that whole row in each post body.
$mixedLinksFiles = static function () use ($document, $titles, $slugs): array {
    $cards = '';
    foreach ($titles as $slug => $title) $cards .= '<a class="post" href="/journal/' . $slug . '/"><h3>' . $title . '</h3></a>';
    $files = array(
        'index.html' => $document('Home', '', '<h1>Home</h1><p>Welcome.</p>'),
        'journal/index.html' => $document('Journal', '', '<h1>Journal</h1><div class="posts">' . $cards . '</div>'),
    );
    foreach ($slugs as $position => $slug) {
        $next = $slugs[($position + 1) % count($slugs)];
        $article = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"' . $titles[$slug] . '","datePublished":"2026-0' . ($position + 1) . '-01"}</script>';
        $files['journal/' . $slug . '/index.html'] = $document($titles[$slug], $article, '<article><div class="hero"><p class="meta">Guide</p><h1>' . $titles[$slug] . '</h1><p>Lede for ' . $slug . '.</p></div><div class="body"><p>Body text for ' . $slug . '.</p></div><div class="after"><a class="link" href="/shop/">Visit the shop</a><a class="link" href="/journal/' . $next . '/">Next: ' . $titles[$next] . '</a></div></article>');
    }
    return $files;
};

$mixedLinksCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    if ($expect['postCount'] !== count($posts)) $failures[] = $case . ': the three articles import as posts';
    foreach ($posts as $post) {
        $markup = $post['canonical_block_markup'];
        if (1 !== preg_match($expect['linkSequence'], $markup)) $failures[] = $case . ': ' . $post['source_path'] . ' keeps the shared link beside the varying link';
    }
    // The posts' own <h1> is not a link, so the single template's title is not one either.
    foreach ($plan['templates'] as $template) {
        if (str_starts_with($template['slug'], 'single') && preg_match('/<!-- wp:post-title [^>]*"isLink":true/', $template['canonical_block_markup'])) $failures[] = $case . ': ' . $template['slug'] . ' keeps the unlinked source title unlinked';
    }
    foreach ($plan['diagnostics'] as $diagnostic) {
        if ('wordpress_site_plan_content_lost' === ($diagnostic['code'] ?? null) && in_array($diagnostic['source_path'] ?? '', array_column($posts, 'source_path'), true)) {
            $failures[] = $case . ': no post text is lost: ' . json_encode($diagnostic['lost_text'] ?? null);
        }
    }
};

$breadcrumbFiles = static function (): array {
    $files = array('index.html' => '<main><ul><li><a href="/news/one/">One award</a></li><li><a href="/news/two/">Two award</a></li><li><a href="/news/three/">Three award</a></li></ul></main>');
    foreach (array('One award', 'Two award', 'Three award') as $i => $title) {
        $day = $i + 1;
        $slug = strtolower(strtok($title, ' '));
        $files['news/' . $slug . '/index.html'] = '<html><head><title>' . $title . ' | Dept</title><meta property="og:type" content="article"></head><body><header><a href="/">Dept</a></header>'
            . '<div id="content" class="column" role="main"><nav class="breadcrumb"><ol><li><a href="/">Home</a> › </li><li><a href="/news/">News</a> › </li><li>' . $title . '</li></ol></nav>'
            . '<a id="main-content"></a><h1 class="page__title title">' . $title . '</h1>'
            . '<article class="node node-news"><div class="field-date"><span class="date-display-single" content="2025-01-0' . $day . 'T00:00:00-08:00">Wednesday, January ' . $day . ', 2025</span></div>'
            . '<div class="field-body"><p>First paragraph of ' . $title . '.</p><p>Second paragraph of ' . $title . '.</p></div></article></div>'
            . '<footer><p>© Dept</p></footer></body></html>';
    }
    return $files;
};

$breadcrumbCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $assert = static function (bool $condition, string $message) use ($case, &$failures): void {
        if (!$condition) $failures[] = $case . ': ' . $message;
    };
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $posts = array_filter($plan['pages'], static fn(array $page): bool => 'post' === $page['post_type']);
    $assert($expect['postCount'] === count($posts), 'All three news articles must become posts.');
    foreach ($posts as $post) {
        $context = $post['source_path'] . ': ';
        $markup = $templates[$post['route_template'] ?? 'single'] ?? '';
        if ('' === $markup) {
            $failures[] = $case . ': ' . $context . 'missing bound template markup';
            continue;
        }
        $content = strpos($markup, '<!-- wp:post-content');
        $title = strpos($markup, '<!-- wp:post-title');
        $assert(false !== $content && false !== $title && $title < $content, $context . 'The heading title must precede post content.');
        $document = new DOMDocument();
        @$document->loadHTML($markup);
        $xpath = new DOMXPath($document);
        $assert(0 === $xpath->query('//nav//comment()[contains(., "wp:post-content")] | //ol//comment()[contains(., "wp:post-content")] | //ul//comment()[contains(., "wp:post-content")]')->length, $context . 'Post content must never render inside navigation or a list.');
        $assert(1 === $xpath->query('//nav[contains(@class, "breadcrumb")]//ol')->length, $context . 'Keep the authored breadcrumb list.');
        $assert(3 === $xpath->query('//nav[contains(@class, "breadcrumb")]//li')->length, $context . 'Keep all three breadcrumb items.');
        $assert(str_contains($markup, '"source":"core/post-data","args":{"field":"title"}'), $context . 'The last breadcrumb item binds to the current post title.');
        $assert(str_contains($markup, '"level":1,"className":"page__title title"'), $context . 'The post title replaces the authored H1.');
        $assert(strpos($markup, '<article') > $title && strpos($markup, '<article') < $content, $context . 'The article wrapper remains after the H1 and owns the body slot.');
        $assert(str_contains($markup, 'field-date') && strpos($markup, 'field-date') < $content, $context . 'The article date remains ahead of the body.');
        $assert(str_contains($post['canonical_block_markup'], 'First paragraph of ' . $post['title']) && str_contains($post['canonical_block_markup'], 'Second paragraph of ' . $post['title']), $context . 'Each post retains both article paragraphs.');
    }
};

// A replacement section is not an absent optional section. Keep both complete
// articles page-owned even when the section has exactly the same block shape.
$replacementFiles = static function (string $tag): array {
    $files = array('index.html' => '<html><body><main><h1>Home</h1><p>Welcome.</p></main></body></html>');
    foreach (array('First', 'Second') as $title) {
        $files[strtolower($title) . '.html'] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="2024-01-01T00:00:00Z"></head><body><' . $tag . '><p>' . $title . ' chrome</p></' . $tag . '><main><h1>' . $title . '</h1><p class="date">1/1/2024</p><p>' . str_repeat($title . ' body. ', 40) . '</p></main></body></html>';
    }
    return $files;
};

$replacementCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $pages = array_column($plan['pages'], null, 'source_path');
    foreach ($expect['titles'] as $title) {
        $post = $pages[strtolower($title) . '.html'] ?? array();
        if ('post' !== ($post['post_type'] ?? null) || !str_contains($post['canonical_block_markup'], $title . ' chrome')) {
            $failures[] = $case . ': replacement section stays with ' . $title;
        }
    }
};

// Blogger/UIkit bylines in a WordPress-named content document (#6417).
$bylineFiles = static function (bool $labelled, string $anchor): array {
    $files = array('index.html' => '<!doctype html><html><head><title>Home</title></head><body><a href="/first.html">First story</a><a href="/second.html">Second story</a></body></html>');
    foreach (array('first' => '2023-11-28', 'second' => '2023-11-29') as $slug => $date) {
        $time = '<time class="published" datetime="' . $date . 'T11:44:00-08:00">November ' . ('first' === $slug ? '28' : '29') . ', 2023</time>';
        $byline = $labelled
            ? '<span class="post_timestamp uk-text-small"><span class="post_timestamp_label"><span class="uk-icon"><svg width="16" height="16" viewBox="0 0 20 20"><circle cx="10" cy="10" r="9"></circle><path d="M10 4v6h4"></path></svg></span>Posted at</span><a class="timestamp-link" href="/' . $slug . '.html">' . $time . '</a></span>'
            : $time;
        $files[$slug . '.html'] = '<!doctype html><html><head><title>' . ucfirst($slug) . ' story</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"' . ucfirst($slug) . ' story","datePublished":"' . $date . 'T11:44:00-08:00"}</script></head><body><main><article><h1>' . ucfirst($slug) . ' story</h1>' . $byline . '<div class="wp-block-post-content" id="' . htmlspecialchars($anchor, ENT_QUOTES, 'UTF-8') . '"><p>Body of the ' . $slug . ' story.</p></div></article></main></body></html>';
    }
    return $files;
};

$bylineCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $templates = array_values(array_filter($plan['templates'], static fn(array $entry): bool => 'single' === $entry['slug']));
    if (1 !== count($templates)) $failures[] = "$case: one single template";
    $template = $templates[0]['canonical_block_markup'] ?? '';
    if (1 !== substr_count($template, '<!-- wp:post-content')
        || 1 !== preg_match('/<!-- wp:post-content (\{.*?\}) \/-->/', $template, $slot)
        || preg_match('/--|[<>&]/', $slot[1])
        || str_contains($template, '<sample>')
        || $expect['anchor'] !== (json_decode($slot[1], true)['anchor'] ?? null)) {
        $failures[] = "$case: post-content slot retains its anchor in one escaped comment";
    }
    if ($expect['dateCount'] !== substr_count($template, '<!-- wp:post-date')) $failures[] = "$case: one dynamic date";
    if (2 !== count(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)))) $failures[] = "$case: two posts";
    if (array() !== $expect['labelMarkup']) {
        foreach ($expect['labelMarkup'] as $kept) {
            if (!str_contains($template, $kept)) $failures[] = "$case: preserve $kept";
        }
        if (strpos($template, 'Posted at') > strpos($template, '<!-- wp:post-date')) $failures[] = "$case: label precedes date";
    } elseif (str_contains($template, '<!-- wp:paragraph')) {
        $failures[] = "$case: date alone needs no label paragraph";
    }
    foreach ($plan['diagnostics'] as $diagnostic) {
        if ('wordpress_site_plan_content_lost' === ($diagnostic['code'] ?? null)) $failures[] = "$case: " . json_encode($diagnostic);
    }
};

// #7146: a post whose own template has a wider content slot than its layout's
// (a photo ahead of the details) still renders its own hero image.
$ownHeroFiles = static function (): array {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    $files = array('index.html' => '<!doctype html><html><head><title>Home</title></head><body><h1>Home</h1></body></html>');
    foreach (array('alpha' => 'plain', 'beta' => 'sidebar', 'gamma' => 'photo') as $slug => $shape) {
        $title = ucfirst($slug) . ' event';
        $date = '2026-10-0' . strlen($slug);
        $files['media/' . $slug . '.png'] = $png . $slug;
        $files['media/' . $slug . '-photo.png'] = $png . $slug . '-photo';
        $details = '<h2>' . $title . '</h2><p><strong>From:</strong> ' . $date . '</p><p>' . $title . ' details.</p>';
        $body = match ($shape) {
            'plain' => '<div class="col-12">' . $details . '</div>',
            'photo' => '<div class="col-12"><img class="event-img" src="/media/' . $slug . '-photo.png" alt="">' . $details . '</div>',
            'sidebar' => '<div class="col-md-8 col-12">' . $details . '</div><div class="col-md-4 col-12"><button>Register</button><form action="/register/"><input name="email"><button>Send</button></form></div>',
        };
        $files['events/' . $slug . '/index.html'] = '<!doctype html><html><head><title>' . $title . '</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script></head><body><header class="site-header"><p>Shared header</p></header><main><section id="header-container" class="hero" style="background-image:url(/media/' . $slug . '.png)"><div class="container"><h1>' . $title . '</h1></div></section><section class="container-y"><div class="row">' . $body . '<ul class="more-events-list"><li><a href="/events/alpha/">Alpha event</a></li><li><a href="/events/beta/">Beta event</a></li></ul></div></section></main><footer class="site-footer"><p>Footer text</p></footer></body></html>';
    }
    return $files;
};

$ownHeroCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $stylesheets = json_encode($plan, JSON_UNESCAPED_SLASHES);
    $pages = array_column($plan['pages'], null, 'source_path');
    foreach ($expect['heroOwners'] as $slug) {
        $page = $pages['events/' . $slug . '/index.html'] ?? array();
        if ('post' !== ($page['post_type'] ?? null)) {
            $failures[] = $case . ': missing post ' . $slug;
            continue;
        }
        // The post renders its content inside its template; the hero is in one.
        $rendered = $page['canonical_block_markup'] . ($templates[$page['route_template'] ?? 'single'] ?? '');
        preg_match('/<section id="header-container" class="[^"]*\b(be-inline-geometry-[0-9a-f]+)/', $rendered, $hero);
        if (!str_contains($stylesheets, '.' . ($hero[1] ?? '-') . '{background-image:url(media/' . $slug . '.png)')) $failures[] = $case . ': ' . $slug . ' renders its own hero image';
    }
};

// #6874: posts of one section share one design even when their hero chrome
// varies, so they share one single template instead of one per variant. Each
// post keeps its own hero image, not one layout member's.
// A section whose posts all share one layout (differing only in hero image)
// and a section whose hero chrome varies take the same path.
$sectionFiles = static function (array $posts): array {
    $files = array('index.html' => '<!doctype html><html><head><title>Home</title></head><body><h1>Home</h1><p>Welcome.</p></body></html>');
    foreach ($posts as $slug => $overlay) {
        $title = ucfirst($slug) . ' event';
        $date = '2024-01-1' . strlen($slug);
        $heading = '<h1 class="post-title">' . $title . '</h1>';
        $files['media/' . $slug . '.png'] = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==') . $slug;
        $hero = '<section class="hero" style="background-image:url(/media/' . $slug . '.png)">' . ($overlay ? '<div class="overlay">' . $heading . '</div>' : $heading) . '</section>';
        $files['events/' . $slug . '/index.html'] = '<!doctype html><html><head><title>' . $title . '</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script></head><body><header class="site-header"><p>Shared header</p></header><main class="site-main"><article class="post">' . $hero . '<p class="post-date"><time datetime="' . $date . '">' . $date . '</time></p><div class="post-body"><p>' . $title . ' opening paragraph.</p><p>' . $title . ' closing paragraph.</p></div><div class="contact"><h3>Contact us</h3><p>Shared contact banner.</p></div></article></main><footer class="site-footer"><p>Footer text</p></footer></body></html>';
    }
    return $files;
};

$sectionCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $templates = array_values(array_filter($plan['templates'], static fn(array $entry): bool => str_starts_with($entry['slug'], 'single')));
    if ($expect['templates'] !== array_column($templates, 'slug')) $failures[] = $case . ': one shared single template, got ' . implode(', ', array_column($templates, 'slug'));
    $template = $templates[0]['canonical_block_markup'] ?? '';
    foreach (array('<!-- wp:post-content', 'Shared contact banner.') as $needle) {
        if (!str_contains($template, $needle)) $failures[] = $case . ': template keeps ' . $needle;
    }
    foreach ($plan['pages'] as $page) {
        if ('post' !== ($page['post_type'] ?? null)) continue;
        $slug = basename(dirname($page['source_path']));
        $content = $page['canonical_block_markup'];
        if ('single' !== ($page['route_template'] ?? 'single')) $failures[] = $case . ': ' . $slug . ' uses single';
        if (!str_contains($content, ucfirst($slug) . ' event opening paragraph.')) $failures[] = $case . ': ' . $slug . ' keeps its body';
        if ($expect['overlays'][$slug] !== str_contains($content, 'overlay')) $failures[] = $case . ': ' . $slug . ' keeps its own hero variant';
        foreach (array('Shared contact banner.', 'Shared header', 'Footer text') as $excluded) {
            if (str_contains($content, $excluded)) $failures[] = $case . ': ' . $slug . ' post_content excludes ' . $excluded;
        }
    }
    // The hero's background is a post-scoped stylesheet rule on its own class.
    $css = json_encode($plan, JSON_UNESCAPED_SLASHES);
    foreach ($plan['pages'] as $page) {
        if ('post' !== ($page['post_type'] ?? null)) continue;
        $slug = basename(dirname($page['source_path']));
        preg_match('/<section class="[^"]*\\b(be-inline-geometry-[0-9a-f]+)/', $page['canonical_block_markup'], $hero);
        if (!str_contains($css, '.' . ($hero[1] ?? '-') . '{background-image:url(media/' . $slug . '.png)')) $failures[] = $case . ': ' . $slug . ' keeps its own hero image';
    }
};

$blogHeader = '<header class="site-header"><nav><ul class="nav"><li><a href="/index.html">Home</a></li><li><a href="/p/about.html">About</a></li></ul></nav></header>';
$blogFooter = '<footer class="site-footer"><p>Footer text</p></footer>';

$blogCss = '.main-content{max-width:1200px;margin:0 auto;padding:0 16px}.grid{display:flex;gap:24px}.col-main{flex:2}.col-side{flex:1}.nav{display:flex;gap:12px;list-style:none}.nav>li>a{color:#007bff}';
$blogIndex = static function (array $titles, string $header, string $footer): array {
    $links = '';
    foreach ($titles as $slug => $title) $links .= '<p><a href="/2024/01/' . $slug . '.html">' . ($title ?: 'Untitled') . '</a></p>';
    return array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Example Journal</title></head><body>' . "\n" . $header . "\n" . '<div class="main-content"><h1>Example Journal</h1>' . $links . '</div>' . "\n" . $footer . "\n" . '</body></html>' . "\n");
};

// #6153 and #6154: landmarks and sidebar links are not body anchors.
$landmarkFiles = static function (array $input) use ($blogHeader, $blogFooter, $blogCss, $blogIndex): array {
    $titles = array('a' => 'Alpha notes', 'b' => 'Beta notes', 'c' => 'Gamma notes');
    $css = $blogCss;
    $header = $blogHeader;
    $footer = $blogFooter;
    $files = array($blogIndex($titles, $header, $footer));
    if ($input['duplicateTitles'] ?? false) $titles['a'] = $titles['b'] = 'My Splendid Concubine';
    $untitled = $input['untitled'] ?? false;
    $main = $input['main'] ?? false;
    $i = 0;
    foreach ($titles as $slug => $title) {
        $title = $untitled ? '' : $title;
        $date = '2024-01-' . (10 + 2 * $i++);
        $heading = '' === $title ? '' : '<h1 class="post-title">' . $title . '</h1>';
        $cards = '';
        foreach ($titles as $other => $otherTitle) {
            if ($other === $slug) continue;
            $thumbnail = ($input['shortMedia'] ?? false) ? '<img src="/thumb-' . $other . '.jpg" alt="">' : '';
            $cards .= '<li><div class="card-0"><a href="/2024/01/' . $other . '.html">' . $thumbnail . $otherTitle . '</a></div></li>';
        }
        $popular = '';
        if ($input['selfLinks'] ?? false) {
            $popular = '<div class="widget popular"><h2>Popular Posts</h2>';
            foreach ($titles as $other => $otherTitle) $popular .= '<p class="pop-item"><a href="/2024/01/' . $other . '.html">' . $otherTitle . '</a></p>';
            $popular .= '</div>';
        }
        $open = $main ? '<main><div class="top-strip"><p>Top strip</p></div>' : '';
        $close = $main ? '<div class="bottom-strip"><p>Bottom strip</p></div></main>' : '';
        $documentTitle = $title ?: 'Example Journal';
        $articleBody = '<p>' . $slug . ' opening paragraph.</p><p>' . $slug . ' middle paragraph.</p><p>' . $slug . ' closing paragraph.</p>';
        if (($input['shortMedia'] ?? false) && 'a' === $slug) $articleBody = '<div class="separator"><img src="/cover-a.jpg" alt=""></div><p><a href="https://example.com/buy">Buy it today</a></p>';
        $html = <<<HTML
<!doctype html><html><head><title>{$documentTitle}</title><meta property="article:published_time" content="{$date}T00:00:00Z"><style>{$css}</style></head><body>
{$header}
{$open}<div class="main-content"><div class="grid">
<div class="col-main"><div class="blog"><article class="post"><div class="post-content">
{$heading}
<p class="post-date"><time datetime="{$date}">{$date}</time></p>
<div class="post-body">{$articleBody}</div>
<div class="related"><h3 class="related-title">Related Posts</h3><ul class="related-list">{$cards}</ul></div>
</div></article></div></div>
<div class="col-side"><div class="sidebar"><h2>About</h2><p>Sidebar text.</p></div>{$popular}</div>
</div></div>{$close}
{$footer}
</body></html>

HTML;
        $files[] = array(
            'path' => '2024/01/' . $slug . '.html',
            'metadata' => array('post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => $date . 'T00:00:00Z', 'updated' => $date . 'T00:00:00Z', 'author' => 'Example Author', 'terms' => array('Notes'))),
            'content' => $html,
        );
    }
    return $files;
};

$landmarkCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    $templates = array_values(array_filter($plan['templates'], static fn(array $template): bool => str_starts_with($template['slug'], 'single')));
    if ($expect['posts'] !== count($posts)) $failures[] = $case . ': three posts';
    if ($expect['templates'] !== count($templates)) $failures[] = $case . ': one shared single-post template';
    if (($expect['titleSlot'] ?? false) && !str_contains($templates[0]['canonical_block_markup'] ?? '', 'wp:post-title')) $failures[] = $case . ': template has a post-title slot';
    foreach ($posts as $post) {
        $slug = basename($post['source_path'], '.html');
        if (($post['route_template'] ?? 'single') !== ($templates[0]['slug'] ?? null)) $failures[] = $case . ': ' . $slug . ' uses shared template';
        $body = $post['canonical_block_markup'];
        $text = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<!--.*?-->/s', '', $body))));
        $short = ($expect['mediaPost'] ?? null) === $slug;
        $expectedText = $short ? 'Buy it today' : $slug . ' opening paragraph.' . $slug . ' middle paragraph.' . $slug . ' closing paragraph.';
        if ($text !== $expectedText) $failures[] = $case . ': ' . $slug . ' body only: ' . $text;
        if (isset($expect['mediaPost'])) {
            if (substr_count($body, '<img ') !== ($short ? 1 : 0) || str_contains($body, '/thumb-')) $failures[] = $case . ': ' . $slug . ' body excludes related thumbnails';
            if ($short && (!str_contains($body, '<!-- wp:image ') || !str_contains($body, 'https://example.com/buy'))) $failures[] = $case . ': short body retains image and purchase link';
        }
    }
    foreach ($plan['diagnostics'] as $finding) {
        if (str_contains($finding['code'] ?? '', 'post_chrome_order_retained')) $failures[] = $case . ': no order-retained findings';
    }
};

// Real UIkit/Blogger layout: Docs wrappers and per-post anchors must stay
// body-owned. Identical text-only related lists isolate this from #6159.
$bloggerBodyFiles = static function () use ($blogHeader, $blogFooter): array {
    $header = $blogHeader;
    $footer = $blogFooter;
    $realTitles = array('x' => 'X notes', 'y' => 'Y notes', 'z' => 'Z notes');
    $realCss = '.uk-container{max-width:1200px;margin:0 auto}.uk-grid{display:flex;gap:24px;list-style:none;padding:0}.main{flex:2}.side{flex:1}.post_title{font-size:2rem}';
    $related = '<div class="post_related"><h3 class="post_related_title">Related Posts</h3><ul>';
    $popular = '<div class="widget PopularPosts"><h3>Popular Posts</h3><ul>';
    $indexLinks = '';
    foreach ($realTitles as $slug => $title) {
        $link = '<a href="/2023/11/' . $slug . '.html">' . $title . '</a>';
        $related .= '<li>' . $link . '</li>';
        $popular .= '<li><h4 class="post_title">' . $link . '</h4></li>';
        $indexLinks .= '<p>' . $link . '</p>';
    }
    $related .= '</ul></div>';
    $popular .= '</ul></div>';
    $files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Example Journal</title></head><body><div class="uk-container"><h1>Example Journal</h1>' . $indexLinks . '</div></body></html>'));
    $i = 0;
    foreach ($realTitles as $slug => $title) {
        $date = '2023-11-' . (10 + $i);
        $label = 'Nov ' . (10 + $i) . ', 2023';
        $pid = '627533715478939800' . $i++;
        $paragraphs = '';
        for ($n = 1; $n <= 8; ++$n) $paragraphs .= '<p dir="ltr"><span style="font-size:12pt">' . $slug . ' paragraph ' . $n . '.</span></p>';
        $docs = '<p></p><div class="separator" style="clear: both"><b id="docs-internal-guid-' . substr($pid, 0, 8) . '-7fff" style="font-weight:normal">' . $paragraphs . '</b></div>' . ('x' === $slug ? '<br>' : '') . '<p></p>';
        $html = <<<HTML
<!doctype html><html><head><title>{$title}</title><style>{$realCss}</style></head><body>
{$header}
<div class="uk-container"><div class="uk-grid">
<div class="main"><div id="single_post" class="single_post hfeed"><article class="post hentry"><div class="post_content">
<h1 class="post_title entry-title uk-article-title">{$title}</h1>
<div class="post_header uk-article-meta"><span class="post_timestamp"><time datetime="{$date}">{$label}</time></span></div>
<div class="post_body entry-content" id="post_body_{$pid}">{$docs}</div>
{$related}
</div></article></div></div>
<div class="side"><div class="widget About"><h3>About</h3><p>Sidebar text.</p></div>{$popular}</div>
</div></div>
{$footer}
</body></html>

HTML;
        $files[] = array(
            'path' => '2023/11/' . $slug . '.html',
            'metadata' => array('post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => $date . 'T00:00:00Z', 'updated' => $date . 'T00:00:00Z', 'author' => 'Example Author', 'terms' => array('Notes'))),
            'content' => $html,
        );
    }
    return $files;
};

$bloggerBodyCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    $templates = array_values(array_filter($plan['templates'], static fn(array $template): bool => str_starts_with($template['slug'], 'single')));
    if (3 !== count($posts)) $failures[] = $case . ': three posts';
    if (1 !== count($templates)) $failures[] = $case . ': one shared single-post template';
    foreach ($posts as $post) {
        $slug = basename($post['source_path'], '.html');
        if (($post['route_template'] ?? 'single') !== ($templates[0]['slug'] ?? null)) $failures[] = $case . ': ' . $slug . ' uses shared template';
        $body = $post['canonical_block_markup'];
        $text = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<!--.*?-->/s', '', $body))));
        $expectedText = '';
        for ($n = 1; $n <= 8; ++$n) $expectedText .= $slug . ' paragraph ' . $n . '.';
        if ($expectedText !== $text) $failures[] = $case . ': ' . $slug . ' body only: ' . $text;
        if (!str_contains($body, 'id="' . $expect['anchors'][$slug] . '"') || !str_contains($body, 'post_body')) $failures[] = $case . ': ' . $slug . ' retains body wrapper and anchor';
        if (str_contains($templates[0]['canonical_block_markup'] ?? '', $expect['anchors'][$slug])) $failures[] = $case . ': ' . $slug . ' body anchor is not template-owned';
    }
    $findings = array_values(array_filter($plan['diagnostics'], static fn(array $finding): bool => 'info' !== ($finding['severity'] ?? null)));
    if (array() !== $findings) $failures[] = $case . ': zero findings ' . json_encode($findings);
};

// #6155: optional chrome must not strand a singleton's complete article.
$optionalFiles = static function (array $input) use ($blogHeader, $blogFooter, $blogCss, $blogIndex): array {
    $titles = array('a' => 'Alpha notes', 'b' => 'Beta notes', 'c' => 'Gamma notes', 'd' => 'Delta notes');
    $header = $blogHeader;
    $footer = $blogFooter;
    $files = array($blogIndex($titles, $header, $footer));
    foreach ($titles as $slug => $title) {
        $date = array('a' => '2024-01-10', 'b' => '2024-01-12', 'c' => '2024-01-14', 'd' => '2024-01-16')[$slug];
        $relatedSlugs = array_slice(array_values(array_diff(array_keys($titles), array($slug))), 0, 2);
        if ($input['hiddenRelated'] ?? false) $relatedSlugs = array('a' => array('b'), 'b' => array('c'), 'c' => array('a'), 'd' => array())[$slug];
        $cards = '';
        foreach ($relatedSlugs as $other) $cards .= '<li><div class="card-0"><a href="/2024/01/' . $other . '.html">' . $titles[$other] . '</a></div></li>';
        $related = '<div class="related"><h3 class="related-title">Related Posts</h3><ul class="related-list">' . $cards . '</ul></div>';
        if (array() === $relatedSlugs) $related = '<div class="related" style="display: none"><div class="spinner"><svg width="30" height="30" viewBox="0 0 30 30" xmlns="http://www.w3.org/2000/svg"><circle fill="none" stroke="#000" cx="15" cy="15" r="14"></circle></svg></div></div>';
        $box = '';
        if (in_array($slug, $input['authorBoxes'], true)) {
            $box = '<div class="author-box"><div class="author-photo"><a href="https://profiles.example.test/42"><img src="/media/author.png" width="60" height="60" alt="author photo"></a></div><div class="author-desc"><p>Writes about examples.</p></div></div>';
        }
        $html = <<<HTML
<!doctype html><html><head><title>{$title}</title><meta property="article:published_time" content="{$date}T00:00:00Z"><style>{$blogCss}</style></head><body>
{$header}
<div class="main-content"><div class="grid">
<div class="col-main"><div class="blog"><article class="post"><div class="post-content">
<h1 class="post-title">{$title}</h1>
<p class="post-date"><time datetime="{$date}">{$date}</time></p>
<div class="post-body"><p>{$slug} opening paragraph.</p><p>{$slug} middle paragraph.</p><p>{$slug} closing paragraph.</p></div>
{$related}
{$box}</div></article></div></div>
<div class="col-side"><div class="sidebar"><h2>About</h2><p>Sidebar text.</p></div></div>
</div></div>
{$footer}
</body></html>
HTML;
        $files[] = array('path' => '2024/01/' . $slug . '.html', 'content' => $html, 'metadata' => array('post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => $date . 'T00:00:00Z', 'updated' => $date . 'T00:00:00Z', 'author' => 'Example Author', 'terms' => array('Notes'))));
    }
    return $files;
};

$optionalCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    if ($expect['posts'] !== count($posts)) $failures[] = $case . ': four posts';
    $templates = array_column($plan['templates'], null, 'slug');
    foreach ($posts as $post) {
        $slug = basename($post['source_path'], '.html');
        $template = $templates[$post['route_template'] ?? 'single']['canonical_block_markup'] ?? '';
        foreach (array('post-title', 'post-date', 'post-content') as $block) {
            if (!str_contains($template, '<!-- wp:' . $block)) $failures[] = $case . '/' . $slug . ': single template contains ' . $block;
        }
        $text = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<!--.*?-->/s', '', $post['canonical_block_markup']))));
        if ($text !== $slug . ' opening paragraph.' . $slug . ' middle paragraph.' . $slug . ' closing paragraph.') $failures[] = $case . '/' . $slug . ': body only: ' . $text;
        // #6438: d lists no cards, so it is outside the term proof; as a
        // member of the proven term its hidden section keeps the peers' query.
        if (isset($expect['termToken']) && !str_contains($template, $expect['termToken'])) $failures[] = $case . '/' . $slug . ': related query scoped to its term';
        if ('d' === $slug && str_contains($template, 'author-box')) $failures[] = $case . ': absent author box stays absent';
    }
    foreach ($plan['diagnostics'] ?? array() as $finding) {
        if (str_contains($finding['code'] ?? '', 'post_chrome_order_retained')) $failures[] = $case . ': no stray findings';
    }
};

// #6105: the untitled/ reproduction, including an explicitly declared empty title.
$untitledFiles = static function (array $order) use ($blogIndex): array {
    $titles = array('a' => 'Alpha notes', 'b' => 'Beta notes', 'u' => '');
    $header = '<header class="site-header"><p>Shared header</p></header>';
    $footer = '<footer class="site-footer"><p>Footer text</p></footer>';
    $files = array($blogIndex($titles, $header, $footer));
    // Generator defaults: cardDepth=1 and filled related sections on every post.
    foreach ($order as $slug) {
        $title = $titles[$slug];
        $date = array('a' => '2024-01-10', 'b' => '2024-01-12', 'u' => '2024-01-14')[$slug];
        $heading = '' === $title ? '' : '<h1 class="post-title">' . $title . '</h1>';
        $cards = '';
        foreach ($titles as $otherSlug => $otherTitle) {
            if ($otherSlug === $slug) continue;
            $cards .= '<li><div class="card-0"><a href="/2024/01/' . $otherSlug . '.html">' . ($otherTitle ?: 'Untitled') . '</a></div></li>';
        }
        $related = '<div class="related"><h3 class="related-title">Related Posts</h3><ul class="related-list">' . $cards . '</ul></div>';
        $documentTitle = $title ?: 'Example Journal';
        $html = <<<HTML
<!doctype html><html><head><title>{$documentTitle}</title><meta property="article:published_time" content="{$date}T00:00:00Z"><style>.main-content{max-width:1200px;margin:0 auto;padding:0 16px}.grid{display:flex;gap:24px}.col-main{flex:2}.col-side{flex:1}</style></head><body>
<header class="site-header"><p>Shared header</p></header>
<div class="main-content"><div class="grid">
<div class="col-main"><div class="blog"><article class="post"><div class="post-content">
{$heading}
<p class="post-date"><time datetime="{$date}">{$date}</time></p>
<div class="post-body"><p>{$slug} opening paragraph.</p><p>{$slug} middle paragraph.</p><p>{$slug} closing paragraph.</p></div>
{$related}
</div></article></div></div>
<div class="col-side"><div class="sidebar"><h2>About</h2><p>Sidebar text.</p></div></div>
</div></div>
<footer class="site-footer"><p>Footer text</p></footer>
</body></html>

HTML;
        $files[] = array(
            'path' => '2024/01/' . $slug . '.html',
            'metadata' => array('post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => $date . 'T00:00:00Z', 'updated' => $date . 'T00:00:00Z', 'author' => 'Example Author', 'terms' => array('Notes'))),
            'content' => $html,
        );
    }
    return $files;
};

$untitledCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    if (3 !== count($posts)) $failures[] = $case . ': three posts';
    $templates = array_values(array_filter($plan['templates'], static fn(array $template): bool => str_starts_with($template['slug'], 'single')));
    if (1 !== count($templates)) $failures[] = $case . ': one shared single-post template';
    $template = $templates[0]['canonical_block_markup'] ?? '';
    foreach (array('post-title', 'post-date', 'post-content') as $block) {
        if (!str_contains($template, '<!-- wp:' . $block)) $failures[] = $case . ': template contains core/' . $block;
    }
    foreach ($posts as $post) {
        $slug = basename($post['source_path'], '.html');
        if ($post['title'] !== $expect['titles'][$slug]) $failures[] = $case . ': ' . $slug . ' preserves its declared title';
        if (($post['route_template'] ?? 'single') !== ($templates[0]['slug'] ?? null)) $failures[] = $case . ': ' . $slug . ' uses the shared template';
        $text = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<!--.*?-->/s', '', $post['canonical_block_markup']))));
        if ($text !== $slug . ' opening paragraph.' . $slug . ' middle paragraph.' . $slug . ' closing paragraph.') $failures[] = $case . ': ' . $slug . ' post_content contains only body paragraphs: ' . $text;
    }
};

// #6104: content depth must not split equivalent wrapper encodings.
$wrapperFiles = static function (array $order): array {
    $files = array();
    $records = array();
    $links = '';
    foreach ($order as $slug) {
        $title = strtoupper($slug) . ' journal notes';
        $date = '2024-01-' . (10 + 2 * (ord($slug) - ord('a')));
        $related = '<div class="related" style="display: none"><div class="spinner"><svg width="30" height="30" viewBox="0 0 30 30" xmlns="http://www.w3.org/2000/svg"><circle fill="none" stroke="#000" cx="15" cy="15" r="14"></circle></svg></div></div>';
        if ('c' !== $slug) {
            $cards = '';
            foreach ($order as $other) {
                if ($other === $slug || 'c' === $other) continue;
                $card = '<a href="/2024/01/' . $other . '.html">' . strtoupper($other) . ' journal notes</a>';
                for ($depth = 0; $depth < 5; ++$depth) $card = '<div class="card-' . $depth . '">' . $card . '</div>';
                $cards .= '<li>' . $card . '</li>';
            }
            $related = '<div class="related"><h3 class="related-title">Related Posts</h3><ul class="related-list">' . $cards . '</ul></div>';
        }
        $files['2024/01/' . $slug . '.html'] = '<!doctype html><html><head><title>' . $title . '</title><meta property="article:published_time" content="' . $date . 'T00:00:00Z"><style>.main-content{max-width:1200px;margin:0 auto;padding:0 16px}.grid{display:flex;gap:24px}.col-main{flex:2}.col-side{flex:1}</style></head><body>
<header class="site-header"><p>Shared header</p></header>
<div class="main-content"><div class="grid">
<div class="col-main"><div class="blog"><article class="post"><div class="post-content">
<h1 class="post-title">' . $title . '</h1>
<p class="post-date"><time datetime="' . $date . '">' . $date . '</time></p>
<div class="post-body"><p>' . $slug . ' opening paragraph.</p><p>' . $slug . ' middle paragraph.</p><p>' . $slug . ' closing paragraph.</p></div>
' . $related . '
</div></article></div></div>
<div class="col-side"><div class="sidebar"><h2>About</h2><p>Sidebar text.</p></div></div>
</div></div>
<footer class="site-footer"><p>Footer text</p></footer>
</body></html>';
        $links .= '<p><a href="/2024/01/' . $slug . '.html">' . $title . '</a></p>';
        $records[] = array('permalink' => 'https://example.test/2024/01/' . $slug . '.html', 'slug' => $slug, 'kind' => 'post', 'title' => $title, 'published' => $date . 'T00:00:00Z', 'updated' => $date . 'T00:00:00Z', 'author' => 'Example Author', 'terms' => 'c' === $slug ? array() : array('Notes'), 'path' => '/2024/01/' . $slug . '.html');
    }
    $files['index.html'] = '<!doctype html><html><head><title>Example Journal</title></head><body><header class="site-header"><p>Shared header</p></header><div class="main-content"><h1>Example Journal</h1>' . $links . '</div><footer class="site-footer"><p>Footer text</p></footer></body></html>';
    $files['content-index.json'] = json_encode(array('schema' => 'data-liberation-agent/content-index/v1', 'posts' => $records, 'terms' => array(), 'redirects' => array()), JSON_THROW_ON_ERROR);
    return $files;
};

$wrapperCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    if (3 !== count($posts)) $failures[] = $case . ': three posts';
    $templates = array_values(array_filter($plan['templates'], static fn(array $template): bool => str_starts_with($template['slug'], 'single')));
    if (1 !== count($templates)) $failures[] = $case . ': one single-post template';
    $template = $templates[0]['canonical_block_markup'] ?? '';
    foreach ($expect['templateMarkup'] as $expected) {
        if (!str_contains($template, $expected)) $failures[] = $case . ': shared template contains ' . $expected;
    }
    foreach ($posts as $post) {
        $slug = pathinfo($post['source_path'], PATHINFO_FILENAME);
        if (($post['route_template'] ?? 'single') !== ($templates[0]['slug'] ?? null)) $failures[] = $case . ': ' . $slug . ' uses shared template';
        $content = $post['canonical_block_markup'];
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($content)) ?? '');
        if ($text !== $slug . ' opening paragraph.' . $slug . ' middle paragraph.' . $slug . ' closing paragraph.') $failures[] = $case . ': ' . $slug . ' post_content contains only body text';
        foreach (array('opening', 'middle', 'closing') as $paragraph) {
            if (!str_contains($content, $slug . ' ' . $paragraph . ' paragraph.')) $failures[] = $case . ': ' . $slug . ' retains ' . $paragraph;
        }
        foreach (array('post-title', 'post-date', 'related', 'spinner', 'Shared header', 'Footer text', 'Sidebar text', 'main-content', 'col-main') as $excluded) {
            if (str_contains($content, $excluded)) $failures[] = $case . ': ' . $slug . ' body excludes ' . $excluded;
        }
    }
    foreach ($plan['diagnostics'] as $diagnostic) {
        if (str_contains($diagnostic['code'] ?? '', 'post_chrome_order_retained')) $failures[] = $case . ': no order-retained finding';
    }
};

// One microformat article among plain posts leaves the shared single frame
// for its own route template, which still renders the site header and footer
// parts, and its pager navigation still references a saved menu.
$microformatFiles = static function (): array {
    $page = static fn(string $title, string $main, string $head = ''): string => '<!doctype html><html><head><title>' . $title . '</title>' . $head . '</head><body><div class="site"><header class="site-header"><p>Site</p><nav><a href="/">Home</a> <a href="/about/">About</a> <a href="/news/">News</a></nav></header><main>' . $main . '</main><footer class="site-footer"><p>Shared footer</p></footer></div></body></html>';
    $titles = array('first' => 'First story', 'second' => 'Second story', 'third' => 'Third story');
    $slugs = array_keys($titles);
    $files = array(array('path' => 'index.html', 'content' => $page('Home', '<h1>Home</h1><p>Welcome.</p>')), array('path' => 'about/index.html', 'content' => $page('About', '<h1>About</h1><p>About us.</p>')));
    $listing = '';
    foreach ($titles as $slug => $title) $listing .= '<article class="hentry"><h2><a href="/news/' . $slug . '/">' . $title . '</a></h2></article>';
    $files[] = array('path' => 'news/index.html', 'content' => $page('News', '<h1>News</h1>' . $listing));
    foreach ($slugs as $position => $slug) {
        $pager = '<nav class="pager">' . (isset($slugs[$position - 1]) ? '<a href="/news/' . $slugs[$position - 1] . '/">Previous</a>' : '') . (isset($slugs[$position + 1]) ? '<a href="/news/' . $slugs[$position + 1] . '/">Next</a>' : '') . '</nav>';
        $head = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"' . $titles[$slug] . '","datePublished":"2026-0' . ($position + 1) . '-01"}</script>';
        $article = '<article' . ('third' === $slug ? ' class="hentry"' : '') . '><h1 class="entry-title">' . $titles[$slug] . '</h1><time datetime="2026-0' . ($position + 1) . '-01">Date</time><div class="entry-content"><p>Body of ' . $slug . '.</p></div></article>';
        $files[] = array('path' => 'news/' . $slug . '/index.html', 'content' => $page($titles[$slug], $article . $pager, $head));
    }
    return $files;
};

$microformatCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    foreach ($plan['pages'] as $page) {
        if ('post' !== ($page['post_type'] ?? null)) continue;
        $slug = $page['route_template'] ?? 'single';
        $template = $templates[$slug] ?? '';
        foreach (array('header', 'footer') as $area) {
            if (!str_contains($template, '"slug":"' . $area . '"')) $failures[] = $case . ': ' . $page['slug'] . ' template ' . $slug . ' renders the ' . $area . ' part';
        }
        if (str_contains($page['canonical_block_markup'], 'Shared footer')) $failures[] = $case . ': ' . $page['slug'] . ' content excludes the footer';
    }
    if (!isset($templates[$expect['routeTemplate']])) $failures[] = $case . ': microformat article gets ' . $expect['routeTemplate'];
    foreach ($templates as $slug => $markup) {
        preg_match_all('/<!-- wp:navigation (\{.*?\}) \/?-->/', $markup, $navigations);
        foreach ($navigations[1] as $json) if (!isset(json_decode($json, true)['ref'])) $failures[] = $case . ': ' . $slug . ' navigation references a saved menu';
    }
};

// A capture whose box tree covers only some posts: its rule-match table
// compiles `.mx-auto` to an engine class on those posts alone. The same
// article chrome still shares one single template with title and date slots.
$partialRuleMatchFiles = static function (): array {
    $page = static fn(string $title, string $main): string => '<!doctype html><html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><title>' . $title . '</title><meta property="og:type" content="article" data-blocks-engine-node-id="og"><style data-blocks-engine-node-id="s">.mx-auto{margin-inline:auto;max-width:48rem}</style></head><body data-blocks-engine-node-id="b"><header data-blocks-engine-node-id="hr"><a href="/" data-blocks-engine-node-id="hl">Cafe</a></header><main data-blocks-engine-node-id="m">' . $main . '</main><footer data-blocks-engine-node-id="f"><p data-blocks-engine-node-id="fp">Footer</p></footer></body></html>';
    $posts = array('holiday' => array('Holiday hours', '10 December 2026', false), 'music' => array('Music night', '24 October 2026', true), 'menu' => array('Spring menu', '1 October 2026', true));
    $cards = '';
    foreach ($posts as $slug => [$title, $date]) $cards .= '<a href="/news/' . $slug . '/"><time>' . $date . '</time><h2>' . $title . '</h2></a>';
    $files = array('index.html' => $page('Home', '<h1>Home</h1><p>Welcome.</p>'), 'news/index.html' => $page('News', '<h1>News</h1><div>' . $cards . '</div>'));
    foreach ($posts as $slug => [$title, $date, $observed]) {
        $path = 'news/' . $slug . '/index.html';
        $files[$path] = $page($title, '<article class="mx-auto" data-blocks-engine-node-id="a"><a href="/news/" data-blocks-engine-node-id="bl">All news</a><time data-blocks-engine-node-id="d">' . $date . '</time><h1 data-blocks-engine-node-id="t">' . $title . '</h1><div data-blocks-engine-node-id="bd"><p data-blocks-engine-node-id="p1">First paragraph of ' . $slug . '.</p><p data-blocks-engine-node-id="p2">Second paragraph of ' . $slug . '.</p></div></article>');
        if (!$observed) continue;
        $sidecar = box_tree_fixture_sidecar($path, $files[$path], array_fill_keys(array('h', 'hd', 'og', 's', 'b', 'hr', 'hl', 'm', 'a', 'bl', 'd', 't', 'bd', 'p1', 'p2', 'f', 'fp'), array()));
        $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
        $tree['rule_matches'] = array('schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => array(array('owner' => 's', 'inline' => 0)), 'rules' => array(array('sheet' => 0, 'path' => array(0), 'selector' => '.mx-auto', 'selectors' => array(array('text' => '.mx-auto')))), 'viewports' => array('desktop' => array(array(array('a'))), 'mobile' => array(array(array('a')))));
        $files[$sidecar['path']] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
    }
    return $files;
};
$partialRuleMatchCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $singles = array_column(array_filter($plan['templates'], static fn(array $entry): bool => str_starts_with($entry['slug'], 'single')), 'canonical_block_markup', 'slug');
    if (array('single') !== array_keys($singles)) $failures[] = $case . ': one shared single template, got ' . implode(', ', array_keys($singles));
    $single = $singles['single'] ?? '';
    foreach (array('<!-- wp:post-title', '<!-- wp:post-date', '<!-- wp:post-content', 'All news') as $needle) {
        if (!str_contains($single, $needle)) $failures[] = $case . ': single template carries ' . $needle;
    }
    if (!preg_match('/<article\b[^>]*\bclass="[^"]*\bmx-auto ' . preg_quote(BoxTree::RULE_MATCH_CLASS_PREFIX, '/') . '[0-9a-f]+\b/', $single)) $failures[] = $case . ': shared article keeps both authored and compiled classes';
    foreach ($plan['pages'] as $page) {
        if ('post' !== ($page['post_type'] ?? null)) continue;
        $source = $page['source_path'];
        $slug = basename(dirname($source));
        $body = $page['canonical_block_markup'];
        if ('single' !== ($page['route_template'] ?? 'single')) $failures[] = $case . ': ' . $source . ' uses single';
        if (preg_match('/<h1|<time|wp:post-title|wp:post-date|All news/', $body)) $failures[] = $case . ': ' . $source . ' keeps article chrome in its content';
        if (2 !== substr_count($body, '<!-- wp:paragraph') || !str_contains($body, 'First paragraph of ' . $slug . '.') || !str_contains($body, 'Second paragraph of ' . $slug . '.')) $failures[] = $case . ': ' . $source . ' preserves both body paragraphs';
    }
    if ($expect['posts'] !== count(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)))) $failures[] = $case . ': every news page is a post';
};

$ledes = array('first' => 'Lede for first.', 'second' => '<em>Lede</em> for second.', 'third' => 'Lede for third.');
$untitledTitles = array('a' => 'Alpha notes', 'b' => 'Beta notes', 'u' => '');
$variantHeroes = array('alpha' => true, 'beta' => true, 'gamma' => false, 'delta' => false);
$uniformHeroes = array('alpha' => true, 'beta' => true, 'gamma' => true);
$wrapperOptions = array('artifact' => array('block_namespace' => 'ssi-example-journal'));
$wrapperExpect = array('templateMarkup' => array('<!-- wp:post-content', '<!-- wp:post-title', '<!-- wp:ssi-example-journal/layout-shell'));
$landmarkExpect = array('posts' => 3, 'templates' => 1);
$optionalExpect = array('posts' => 4);
$labelledAnchor = 'body';
$dateOnlyAnchor = 'body } --> <sample> &';
$cases = array(
    'rich article header and body container' => array(static fn(): array => $richHeaderFiles($ledes), array(), array('ledes' => $ledes, 'dateFormat' => 'l, F j, Y'), $richHeaderCheck),
    'shared link in varying subtree' => array($mixedLinksFiles, array(), array('postCount' => 3, 'linkSequence' => '/Visit the shop.*Next: /s'), $mixedLinksCheck),
    'breadcrumb and headline repeat the title' => array($breadcrumbFiles, array('rebuildPlan' => true), array('postCount' => 3), $breadcrumbCheck),
    'replacement header' => array(static fn(): array => $replacementFiles('header'), array(), array('titles' => array('First', 'Second')), $replacementCheck),
    'replacement aside' => array(static fn(): array => $replacementFiles('aside'), array(), array('titles' => array('First', 'Second')), $replacementCheck),
    'labelled date' => array(static fn(): array => $bylineFiles(true, $labelledAnchor), array(), array('anchor' => $labelledAnchor, 'dateCount' => 1, 'labelMarkup' => array('Posted at', '<img', 'post_timestamp', 'post_timestamp_label', 'uk-icon', 'timestamp-link', 'published')), $bylineCheck),
    'date only' => array(static fn(): array => $bylineFiles(false, $dateOnlyAnchor), array(), array('anchor' => $dateOnlyAnchor, 'dateCount' => 1, 'labelMarkup' => array()), $bylineCheck),
    'wider content slot in own template' => array($ownHeroFiles, array(), array('heroOwners' => array('alpha', 'beta', 'gamma')), $ownHeroCheck),
    'section with variant heroes' => array(static fn(): array => $sectionFiles($variantHeroes), array(), array('templates' => array('single'), 'overlays' => $variantHeroes), $sectionCheck),
    'section with one layout' => array(static fn(): array => $sectionFiles($uniformHeroes), array(), array('templates' => array('single'), 'overlays' => $uniformHeroes), $sectionCheck),
    'untitled main landmark' => array(static fn(): array => $landmarkFiles(array('main' => true, 'untitled' => true)), array(), $landmarkExpect, $landmarkCheck),
    'titled main landmark' => array(static fn(): array => $landmarkFiles(array('main' => true)), array(), $landmarkExpect, $landmarkCheck),
    'self-link listing' => array(static fn(): array => $landmarkFiles(array('selfLinks' => true)), array(), $landmarkExpect, $landmarkCheck),
    'body anchor control' => array(static fn(): array => $landmarkFiles(array()), array(), $landmarkExpect, $landmarkCheck),
    'duplicate titles' => array(static fn(): array => $landmarkFiles(array('duplicateTitles' => true)), array(), array('titleSlot' => true) + $landmarkExpect, $landmarkCheck),
    'short media body' => array(static fn(): array => $landmarkFiles(array('shortMedia' => true)), array(), array('mediaPost' => 'a') + $landmarkExpect, $landmarkCheck),
    'Blogger self-link listing' => array($bloggerBodyFiles, array(), array('anchors' => array('x' => 'post_body_6275337154789398000', 'y' => 'post_body_6275337154789398001', 'z' => 'post_body_6275337154789398002')), $bloggerBodyCheck),
    'author box missing on singleton' => array(static fn(): array => $optionalFiles(array('authorBoxes' => array('a', 'b', 'c'))), array(), $optionalExpect, $optionalCheck),
    'optional author box' => array(static fn(): array => $optionalFiles(array('authorBoxes' => array('a', 'b'))), array(), $optionalExpect, $optionalCheck),
    'hidden related singleton with disjoint peers' => array(static fn(): array => $optionalFiles(array('authorBoxes' => array(), 'hiddenRelated' => true)), array(), array('termToken' => '{{wordpress-site-plan:term:post_tag:notes}}') + $optionalExpect, $optionalCheck),
    'untitled post last' => array(static fn(): array => $untitledFiles(array('a', 'b', 'u')), array(), array('titles' => $untitledTitles), $untitledCheck),
    'untitled post first' => array(static fn(): array => $untitledFiles(array('u', 'a', 'b')), array(), array('titles' => $untitledTitles), $untitledCheck),
    'wrapped cards with hidden related last' => array(static fn(): array => $wrapperFiles(array('a', 'b', 'c')), $wrapperOptions, $wrapperExpect, $wrapperCheck),
    'wrapped cards with hidden related first' => array(static fn(): array => $wrapperFiles(array('c', 'a', 'b')), $wrapperOptions, $wrapperExpect, $wrapperCheck),
    'microformat article among plain posts keeps the shell' => array($microformatFiles, array(), array('routeTemplate' => 'single-post-third'), $microformatCheck),
    'box-tree rule matches on some posts only' => array($partialRuleMatchFiles, array(), array('posts' => 3), $partialRuleMatchCheck),
);

$compiler = new ArtifactCompiler();
$failures = array();
foreach ($cases as $case => [$input, $options, $expect, $check]) {
    $artifact = array('entrypoint' => 'index.html', 'files' => $input()) + ($options['artifact'] ?? array());
    $result = $compiler->compile($artifact)->toArray();
    // The breadcrumb fixture exercises the explicit result-to-plan boundary.
    $plan = ($options['rebuildPlan'] ?? false)
        ? (new WordPressSitePlan())->fromCompilerResult($result)
        : $result['source_reports']['wordpress_site_plan'];
    $check($plan, $expect, $case, $failures);
}
$folded = '<!-- wp:custom/layout-shell {"wrappers":[{"tagName":"div","attributes":{"class":"outer"}},{"tagName":"article","attributes":{"class":"inner"}}]} --><div class="outer"><article class="inner"><!-- wp:post-content /--></article></div><!-- /wp:custom/layout-shell -->';
$native = '<!-- wp:group {"className":"outer"} --><div class="outer"><!-- wp:group {"tagName":"article","className":"inner"} --><article class="inner"><!-- wp:post-content /--></article><!-- /wp:group --></div><!-- /wp:group -->';
$nativeIdentity = ChromeIdentity::markup($native);
$foldedIdentity = ChromeIdentity::markup($folded);
$wrapperIdentities = array(
    'custom wrapper encoding matches native' => array($folded, $nativeIdentity, true),
    'importer-namespaced wrapper encoding matches native' => array(str_replace('custom/', 'ssi-example-journal/', $folded), $nativeIdentity, true),
    'different wrapper tag' => array(str_replace('article', 'section', $native), $foldedIdentity, false),
    'different wrapper class' => array(str_replace('inner', 'different', $native), $foldedIdentity, false),
    'different wrapper order' => array(str_replace(array('outer', 'inner'), array('inner', 'outer'), $native), $foldedIdentity, false),
);
foreach ($wrapperIdentities as $case => [$input, $reference, $sameIdentity]) {
    $identity = $input === $folded ? $foldedIdentity : ChromeIdentity::markup($input);
    if ($sameIdentity !== ($reference === $identity)) $failures[] = $case . ': unexpected wrapper identity';
}

if (array() !== $failures) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo "post chrome article templates: passed\n";
