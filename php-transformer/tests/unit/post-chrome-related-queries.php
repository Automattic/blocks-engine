<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

// Rows contain a fixture builder, artifact options, expectations, and a checker.
$listTitles = array('alpha' => 'Alpha notes', 'beta' => 'Beta notes');

// #6073: list items, even a single item behind wrappers, are related cards.
$listFiles = static function (string $tag, int $wrappers) use ($listTitles): array {
    $files = array('index.html' => '<!doctype html><html><head><title>Home</title></head><body><h1>Home</h1><p>Welcome.</p></body></html>');
    $titles = $listTitles;
    foreach ($titles as $slug => $title) {
        $other = 'alpha' === $slug ? 'beta' : 'alpha';
        $date = 'alpha' === $slug ? '2024-01-10' : '2024-01-11';
        $related = str_repeat('<div class="wrapper">', $wrappers) . '<' . $tag . '><li><a href="/' . $other . '/">' . $titles[$other] . '</a></li></' . $tag . '>' . str_repeat('</div>', $wrappers);
        $files[$slug . '/index.html'] = '<!doctype html><html><head><title>' . $title . '</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script></head><body><header class="site-header"><p>Shared header</p></header><main class="site-main"><article class="post"><h1 class="post-title">' . $title . '</h1><p class="post-date"><time datetime="' . $date . '">' . $date . '</time></p><div class="post-body"><p>' . $title . ' opening paragraph.</p><p>' . $title . ' middle paragraph.</p><p>' . $title . ' closing paragraph.</p></div><div class="related"><h3>Related</h3>' . $related . '</div></article></main><footer class="site-footer"><p>Footer text</p></footer></body></html>';
    }
    return $files;
};

$listCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $titles = $expect['titles'];
    $context = $case . ': ';
    foreach ($plan['diagnostics'] as $diagnostic) {
        if ('wordpress_site_plan_post_chrome_order_retained' === ($diagnostic['code'] ?? null)) $failures[] = $context . 'no order-retained finding';
    }
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    if (2 !== count($posts)) $failures[] = $context . 'two posts';
    $templates = array_values(array_filter($plan['templates'], static fn(array $entry): bool => str_starts_with($entry['slug'], 'single')));
    if (1 !== count($templates)) $failures[] = $context . 'one shared single template';
    $template = $templates[0]['canonical_block_markup'] ?? '';
    foreach ($expect['blocks'] as $block) {
        if (!str_contains($template, '<!-- wp:' . $block)) $failures[] = $context . 'shared template contains core/' . $block;
    }
    foreach ($posts as $post) {
        $slug = basename(dirname($post['source_path']));
        $other = 'alpha' === $slug ? 'beta' : 'alpha';
        $content = $post['canonical_block_markup'];
        if (($post['route_template'] ?? 'single') !== ($templates[0]['slug'] ?? null)) $failures[] = $context . 'both posts use the shared template';
        foreach (array('opening', 'middle', 'closing') as $paragraph) {
            if (!str_contains($content, $titles[$slug] . ' ' . $paragraph . ' paragraph.')) $failures[] = $context . $slug . ' retains its ' . $paragraph . ' paragraph';
        }
        foreach (array('Related', '<ul', '<ol', $titles[$other], 'Shared header', 'Footer text') as $excluded) {
            if (str_contains($content, $excluded)) $failures[] = $context . $slug . ' post_content excludes ' . $excluded;
        }
    }
};

// #6152: repeated thumbnail cards and carousel controls must not retain post chrome.
$thumbsFiles = static function (bool $disjoint, bool $carousel): array {
    $titles = array('a' => 'Alpha notes', 'b' => 'Beta notes', 'c' => 'Gamma notes');
    $nav = '<header class="site-header"><nav><ul class="nav"><li><a href="/index.html">Home</a></li><li><a href="/p/about.html">About</a></li></ul></nav></header>';
    $footer = '<footer class="site-footer"><p>Footer text</p></footer>';
    $links = '';
    foreach ($titles as $slug => $title) $links .= '<p><a href="/2024/01/' . $slug . '.html">' . $title . '</a></p>';
    $files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Example Journal</title></head><body>' . $nav . '<div class="main-content"><h1>Example Journal</h1>' . $links . '</div>' . $footer . '</body></html>'));
    foreach (array_keys($titles) as $i => $slug) {
        $title = $titles[$slug];
        $date = sprintf('2024-01-%02d', 10 + 2 * $i);
        $relatedSlugs = $disjoint ? array(array('a' => 'b', 'b' => 'c', 'c' => 'a')[$slug]) : array_values(array_diff(array_keys($titles), array($slug)));
        $cards = '';
        foreach ($relatedSlugs as $other) $cards .= '<li><div class="card-0"><a class="thumb" href="/2024/01/' . $other . '.html"><img src="/media/' . $other . '.png" width="120" height="80" alt=""></a><a href="/2024/01/' . $other . '.html">' . $titles[$other] . '</a></div></li>';
        $list = '<ul class="related-list">' . $cards . '</ul>';
        if ($carousel) {
            $list = '<div class="slider">' . $list . '<ul class="dots">' . str_repeat('<li></li>', count($relatedSlugs)) . '</ul><a class="prev" href="#"><svg width="14" height="24" viewBox="0 0 14 24" xmlns="http://www.w3.org/2000/svg"><polyline fill="none" stroke="#000" points="12 1 1 12 12 23"></polyline></svg></a><a class="next" href="#"><svg width="14" height="24" viewBox="0 0 14 24" xmlns="http://www.w3.org/2000/svg"><polyline fill="none" stroke="#000" points="1 1 12 12 1 23"></polyline></svg></a></div>';
        }
        $related = '<div class="related"><h3 class="related-title">Related Posts</h3>' . $list . '</div>';
        $html = <<<HTML
<!doctype html><html><head><title>{$title}</title><meta property="article:published_time" content="{$date}T00:00:00Z"><style>.main-content{max-width:1200px;margin:0 auto;padding:0 16px}.grid{display:flex;gap:24px}.col-main{flex:2}.col-side{flex:1}.nav{display:flex;gap:12px;list-style:none}.nav>li>a{color:#007bff}</style></head><body>
{$nav}
<div class="main-content"><div class="grid">
<div class="col-main"><div class="blog"><article class="post"><div class="post-content">
<h1 class="post-title">{$title}</h1>
<p class="post-date"><time datetime="{$date}">{$date}</time></p>
<div class="post-body"><p>{$slug} opening paragraph.</p><p>{$slug} middle paragraph.</p><p>{$slug} closing paragraph.</p></div>
{$related}
</div></article></div></div>
<div class="col-side"><div class="sidebar"><h2>About</h2><p>Sidebar text.</p></div></div>
</div></div>
{$footer}
</body></html>
HTML;
        $files[] = array('path' => '2024/01/' . $slug . '.html', 'content' => $html, 'metadata' => array('post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => $date . 'T00:00:00Z', 'updated' => $date . 'T00:00:00Z', 'author' => 'Example Author', 'terms' => array('Notes'))));
        $files[] = array('path' => 'media/' . $slug . '.png', 'content' => hex2bin('89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d4944415478da63000100000500010d0a2db40000000049454e44ae426082'));
    }
    return $files;
};

$thumbsCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    $templates = array_values(array_filter($plan['templates'], static fn(array $entry): bool => str_starts_with($entry['slug'], 'single')));
    if (3 !== count($posts) || 1 !== count($templates)) $failures[] = $case . ': three posts share one single template';
    $template = $templates[0]['canonical_block_markup'] ?? '';
    foreach ($expect['blocks'] as $block) {
        if (!str_contains($template, '<!-- wp:' . $block)) $failures[] = $case . ': template contains core/' . $block;
    }
    if ($expect['carousel'] && !str_contains($template, '<!-- wp:custom/authored-carousel')) $failures[] = $case . ': preserves carousel wrapper';
    // #6289: only template-owned related queries need both listing handoffs.
    // The front page lists every post, so that list is a query of its own.
    foreach ($plan['pages'] as $page) {
        if ('index.html' !== $page['source_path'] && str_contains($page['canonical_block_markup'], '<!-- wp:query')) $failures[] = $case . ': no page-owned query on ' . $page['source_path'];
    }
    $bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'] ?? '';
    if (!str_contains($bootstrap, "wp_enqueue_style( 'blocks-engine-listing-query' )") || !str_contains($bootstrap, ThemeBootstrap::LISTING_QUERY_CSS)) $failures[] = $case . ': enqueues listing query transport CSS';
    foreach ($posts as $post) {
        $image = $post['metadata']['featured_image'] ?? array();
        if (!is_string($image['asset_token'] ?? null) || '' === ($image['target_path'] ?? '') || '' !== ($image['alt'] ?? null)) $failures[] = $case . ': resolved related-card featured image for ' . $post['source_path'];
    }
    $findings = array_filter($plan['diagnostics'], static fn(array $entry): bool => str_contains($entry['code'] ?? '', 'post_chrome_order_retained'));
    if (array() !== $findings) $failures[] = $case . ': no order-retained findings';
    foreach ($posts as $post) {
        $slug = basename($post['source_path'], '.html');
        if (($post['route_template'] ?? 'single') !== ($templates[0]['slug'] ?? null)) $failures[] = $case . ': shared template for ' . $slug;
        $content = $post['canonical_block_markup'];
        $text = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<!--.*?-->/s', '', $content))));
        if ($text !== $slug . ' opening paragraph.' . $slug . ' middle paragraph.' . $slug . ' closing paragraph.' || str_contains($content, '<img')) $failures[] = $case . ': body only for ' . $slug;
    }
};

// Real Blogger/UIkit capture: two layout groups, cross-group cards, and
// route-dependent slider state plus responsive thumbnail geometry.
$realCarouselFiles = static function (): array {
    $width = 'data-blocks-engine-capture-width-class-9bda9046a11b';
    $states = array(
        'a' => array('c' => '', 'd' => 'uk-active', 'e' => 'uk-active', 'b' => $width),
        'b' => array('d' => '', 'e' => 'uk-active', 'c' => $width, 'a' => ''),
        'c' => array('a' => 'uk-active', 'b' => 'uk-active', 'd' => $width, 'e' => ''),
        'd' => array('e' => '', 'a' => 'uk-active', 'c' => 'uk-active', 'b' => $width),
        'e' => array('b' => '', 'c' => 'uk-active', 'a' => $width, 'd' => ''),
    );
    $css = '.uk-container{max-width:1200px;margin:0 auto}.uk-grid{display:flex;gap:24px;list-style:none;padding:0}.main{flex:2}.side{flex:1}.uk-slider-items{display:flex;list-style:none;padding:0}.uk-slider-items>li{flex:0 0 33%}.thumb img{width:100%;height:auto}.uk-slidenav{position:absolute;top:40%}.post_title{font-size:2rem}';
    $nav = '<header class="site-header"><nav><ul class="uk-grid"><li><a href="/index.html">Home</a></li><li><a href="/p/about.html">About</a></li></ul></nav></header>';
    $links = '';
    $files = array();
    foreach (array_keys($states) as $i => $slug) {
        $title = strtoupper($slug) . ' notes';
        $date = '2023-11-' . (10 + $i);
        $label = 'Nov ' . (10 + $i) . ', 2023';
        $pid = (string) (6275337154789398000 + $i);
        $links .= '<p><a href="/2023/11/' . $slug . '.html">' . $title . '</a></p>';
        $cards = '';
        foreach ($states[$slug] as $other => $state) {
            $otherTitle = strtoupper($other) . ' notes';
            $otherLabel = 'Nov ' . (10 + array_search($other, array_keys($states), true)) . ', 2023';
            $path = '/2023/11/' . $other . '.html';
            $class = '' === $state ? '' : ' class="' . $state . '"';
            $cards .= '<li' . $class . '><div class="uk-card uk-card-hover uk-card-default"><div class="post_thumbnail uk-card-media-top uk-position-relative" data-title="' . $otherTitle . '"><a href="' . $path . '"><div class="thumb thumb_default" style=""><img width="510" height="286" alt="preview" src="/media/t510.png" sizes="(min-width: 1200px) 225px, 510px" srcset="/media/t225.png 225w, /media/t510.png 510w" style="aspect-ratio: 222.047 / 124.516"></div><div class="uk-position-cover uk-overlay-primary"></div></a></div><div class="post_content uk-card-small uk-card-body"><h3 class="post_title entry-title uk-margin"><a title="" href="' . $path . '">' . $otherTitle . '</a></h3><div class="post_meta uk-grid uk-grid-small"><div class="post_date uk-width-auto"><span>' . $otherLabel . '</span></div></div></div></div></li>';
        }
        $controls = '';
        foreach (array('previous' => '12 1 1 12 12 23', 'next' => '1 1 12 12 1 23') as $direction => $points) {
            $position = 'previous' === $direction ? 'left' : 'right';
            $controls .= '<a class="uk-position-center-' . $position . ' uk-slidenav-' . $direction . ' uk-slidenav" href="#" data-uk-slider-item="' . $direction . '"><svg width="14" height="24" viewBox="0 0 14 24" xmlns="http://www.w3.org/2000/svg"><polyline fill="none" stroke="#000" stroke-width="1.4" points="' . $points . '"></polyline></svg></a>';
        }
        $related = '<div class="post_related" data-count="5" data-id="' . $pid . '" data-title="Related Posts"><h3 class="post_related_title">Related Posts</h3><div class="uk-position-relative uk-slider uk-slider-container" data-uk-slider="autoplay:true;finite:true"><ul class="blog_posts uk-slider-items uk-grid uk-grid-medium" style="transform: translateX(0px)">' . $cards . '</ul>' . $controls . '</div></div>';
        $body = '';
        for ($paragraph = 1; $paragraph <= 8; ++$paragraph) $body .= '<p>' . $slug . ' paragraph ' . $paragraph . '.</p>';
        $widget = in_array($slug, array('c', 'd', 'e'), true) ? '<div class="widget Archive"><h3>Archive</h3><p>Archive text.</p></div>' : '';
        $html = '<!doctype html><html><head><title>' . $title . '</title><meta property="article:published_time" content="' . $date . 'T20:30:00-08:00"><style>' . $css . '</style></head><body>' . $nav . '<div class="uk-container"><div class="uk-grid"><div class="main"><div id="single_post" class="single_post hfeed"><article class="post hentry"><div class="post_content"><h1 class="post_title entry-title uk-article-title">' . $title . '</h1><div class="post_header uk-article-meta"><span class="post_timestamp"><time datetime="' . $date . '">' . $label . '</time></span></div><div class="post_body entry-content" id="post_body_' . $pid . '">' . $body . '</div>' . $related . '</div></article></div></div><div class="side"><div class="widget About"><h3>About</h3><p>Sidebar text.</p></div>' . $widget . '</div></div></div><footer class="site-footer"><p>Footer text</p></footer></body></html>';
        $files[] = array('path' => '2023/11/' . $slug . '.html', 'content' => $html, 'metadata' => array('post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => $date . 'T20:30:00-08:00', 'updated' => $date . 'T20:30:00-08:00', 'author' => 'Example Author', 'terms' => array('Notes'))));
    }
    $files[] = array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Example Journal</title></head><body><div class="uk-container"><h1>Example Journal</h1>' . $links . '</div></body></html>');
    foreach (array('t225', 't510', 'mq') as $image) $files[] = array('path' => 'media/' . $image . '.png', 'content' => hex2bin('89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d4944415478da63000100000500010d0a2db40000000049454e44ae426082'));
    return $files;
};

// The same posts with fewer wrappers: the article is a native group, not part
// of a folded chain, and must factor the same way.
$shallowCarouselFiles = static function () use ($realCarouselFiles): array {
    $files = $realCarouselFiles();
    foreach ($files as &$file) $file['content'] = str_replace(
        array('<div class="main"><div id="single_post" class="single_post hfeed"><article class="post hentry">', '</article></div></div>'),
        array('<article class="main post hentry">', '</article>'),
        $file['content'],
    );
    unset($file);
    return $files;
};

$realCarouselCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    $findings = array_filter($plan['diagnostics'], static fn(array $entry): bool => str_contains($entry['code'] ?? '', 'post_chrome_order_retained'));
    if (count($expect['dateLabels']) !== count($posts)) $failures[] = $case . ': five posts';
    if (array() !== $findings) $failures[] = $case . ': no order-retained findings';
    foreach ($posts as $post) {
        $slug = basename($post['source_path'], '.html');
        $expected = '';
        for ($paragraph = 1; $paragraph <= 8; ++$paragraph) $expected .= $slug . ' paragraph ' . $paragraph . '.';
        $content = $post['canonical_block_markup'];
        $text = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<!--.*?-->/s', '', $content))));
        if ($expected !== $text || str_contains($content, '<img')) $failures[] = $case . ': body only for ' . $slug;
        $dateLabel = $expect['dateLabels'][$slug] ?? '';
        if ('' === $dateLabel) $failures[] = $case . ': unexpected post ' . $post['source_path'];
        if (in_array('<span>' . $dateLabel . '</span>', $post['metadata']['post_meta'] ?? array(), true)) $failures[] = $case . ': card date for ' . $slug . ' renders through post-date, not post meta';
    }
    $relatedSingle = array_column($plan['templates'], null, 'slug')['single']['canonical_block_markup'] ?? '';
    // Related cards several article templates repeat are stored in a part.
    foreach ($plan['template_parts'] as $part) if (str_starts_with($part['slug'], 'article-chrome')) $relatedSingle = str_replace('<!-- wp:template-part {"slug":"' . $part['slug'] . '","tagName":"div","className":"blocks-engine-shell-transport"} /-->', $part['canonical_block_markup'], $relatedSingle);
    if (!preg_match('/<!-- wp:query .*<!-- wp:post-date \{[^}]*"format":"M j, Y"/s', $relatedSingle)) $failures[] = $case . ': related cards render their dates with core/post-date';
};

// #6334: source `container > *` rules reach the rendered card root through
// the Query Loop transport wrappers for related and listing loops alike.
$cssRules = static function (string $css): array {
    $rules = array();
    (new CssStylesheetTransformer())->transformStyleRules($css, static function (string $prelude, string $body) use (&$rules): string {
        $rules[] = array('selectors' => CssStylesheetTransformer::splitSelectorList($prelude) ?? array(), 'body' => $body);
        return $prelude . '{' . $body . '}';
    });
    return $rules;
};
$listingTitles = array('first' => 'First notes', 'second' => 'Second notes', 'third' => 'Third notes');
$transportFiles = static function (bool $related, string $css) use ($listingTitles): array {
    $files = array();
    if ($related) {
        $links = '';
        foreach ($listingTitles as $slug => $title) $links .= '<p><a href="/2024/02/' . $slug . '.html">' . $title . '</a></p>';
        $files[] = array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Example Journal</title></head><body><main><h1>Example Journal</h1>' . $links . '</main></body></html>');
        foreach (array_keys($listingTitles) as $i => $slug) {
            $date = sprintf('2024-02-%02d', 10 + $i);
            $cards = '';
            foreach (array_diff(array_keys($listingTitles), array($slug)) as $other) $cards .= '<li><div class="card"><a class="thumb" href="/2024/02/' . $other . '.html"><img src="/media/' . $other . '.png" width="120" height="80" alt=""></a><a href="/2024/02/' . $other . '.html">' . $listingTitles[$other] . '</a></div></li>';
            $html = '<!doctype html><html><head><title>' . $listingTitles[$slug] . '</title><meta property="article:published_time" content="' . $date . 'T00:00:00Z"><style>' . $css . '</style></head><body><main><article class="post"><h1 class="post-title">' . $listingTitles[$slug] . '</h1><p class="post-date"><time datetime="' . $date . '">' . $date . '</time></p><div class="post-body"><p>' . $slug . ' opening paragraph.</p><p>' . $slug . ' closing paragraph.</p></div><div class="related"><h3>Related Posts</h3><ul class="track">' . $cards . '</ul></div></article></main></body></html>';
            $files[] = array('path' => '2024/02/' . $slug . '.html', 'content' => $html, 'metadata' => array('post_type' => 'post', 'declared_content' => array('title' => $listingTitles[$slug], 'slug' => $slug, 'published' => $date . 'T00:00:00Z', 'updated' => $date . 'T00:00:00Z', 'author' => 'Example Author', 'terms' => array('Notes'))));
            $files[] = array('path' => 'media/' . $slug . '.png', 'content' => hex2bin('89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d4944415478da63000100000500010d0a2db40000000049454e44ae426082'));
        }
    } else {
        $cards = '';
        foreach (array('first' => 'Jan 3, 2026', 'second' => 'Jan 2, 2026') as $slug => $date) $cards .= '<article class="card"><h2><a href="/' . $slug . '.html">' . $listingTitles[$slug] . '</a></h2><p><time datetime="' . date('Y-m-d', strtotime($date)) . '">' . $date . '</time></p></article>';
        $files[] = array('path' => 'index.html', 'content' => '<style>' . $css . '</style><main><section class="cards">' . $cards . '</section></main>');
        foreach (array('first' => '2026-01-03', 'second' => '2026-01-02') as $slug => $date) $files[] = array('path' => $slug . '.html', 'content' => '<html><head><title>' . $listingTitles[$slug] . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="' . $date . 'T00:00:00Z"></head><body><main><h1>' . $listingTitles[$slug] . '</h1><p>' . $slug . ' article body.</p></main></body></html>');
    }
    return $files;
};

$transportCheck = static function (array $plan, array $expect, string $case, array &$failures) use ($cssRules): void {
    $owners = 'template' === $expect['owner'] ? $plan['templates'] : $plan['pages'];
    $query = '';
    foreach ($owners as $owner) if (str_contains($owner['canonical_block_markup'], 'blocks-engine-listing-query')) { $query = $owner['canonical_block_markup']; break; }
    // Model the server-rendered query: core/post-template renders a ul whose
    // li.wp-block-post holds the card. The placeholder keeps the HTML parser
    // from closing that li at an li card root; the tree is rebuilt below.
    $rendered = preg_replace('/<!--.*?-->/s', '', strtr($query, array('<!-- wp:post-template -->' => '<ul class="wp-block-post-template"><be-post>', '<!-- /wp:post-template -->' => '</be-post></ul>')));
    $document = HtmlSerialization::parseDocument('<body>' . $rendered . '</body>');
    $placeholder = $document->getElementsByTagName('be-post')->item(0);
    $transport = null;
    if ($placeholder instanceof DOMElement) {
        $transport = $document->createElement('li');
        $transport->setAttribute('class', 'wp-block-post');
        while (null !== $placeholder->firstChild) $transport->appendChild($placeholder->firstChild);
        $placeholder->parentNode->replaceChild($transport, $placeholder);
    }
    $root = null;
    foreach ($transport?->childNodes ?? array() as $child) if ($child instanceof DOMElement) { $root = $child; break; }
    if (null === $root) { $failures[] = $case . ': renders a card root under li.wp-block-post'; return; }
    $css = implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '') && is_string($asset['content'] ?? null)), 'content'));
    $reachesRoot = false;
    foreach ($cssRules($css) as $rule) {
        $declarations = array();
        foreach (CssRuleAnalyzer::declarationList($rule['body']) as $declaration) $declarations[$declaration['name']] = trim($declaration['value']);
        if (array_intersect_key($declarations, $expect['declarations']) != $expect['declarations']) continue;
        foreach ($rule['selectors'] as $selector) {
            $parsed = CssSelectorMatcher::parse(trim($selector));
            if (!($parsed['supported'] ?? false)) continue;
            if (CssSelectorMatcher::matches($transport, $parsed)['matches']) $failures[] = $case . ': rule ' . $selector . ' does not target the transport li';
            if (CssSelectorMatcher::matches($root, $parsed)['matches'] && str_contains($selector, '.wp-block-post-template)')) $reachesRoot = true;
        }
    }
    if (!$reachesRoot) $failures[] = $case . ': width and flex reach the ' . $root->tagName . ' card root through the transport wrappers';
};

// Each entry shows the two newest other entries in the same tag.
$sharedQueryFiles = static function (): array {
    $titles = array('oak' => 'Oak notes', 'elm' => 'Elm notes', 'ash' => 'Ash notes', 'maple' => 'Maple notes');
    $archive = '';
    foreach ($titles as $slug => $title) {
        $archive .= '<li><a href="/journal/' . $slug . '/">' . $title . '</a></li>';
    }
    $header = '<header><p>Tree Journal</p></header>';
    $footer = '<footer><p>End of journal</p></footer>';
    $files = array(array('path' => 'index.html', 'content' => '<html><body>' . $header . '<main><h1>Tree Journal</h1><ul>' . $archive . '</ul></main>' . $footer . '</body></html>'));
    foreach (array_keys($titles) as $i => $slug) {
        $title = $titles[$slug];
        $date = sprintf('2024-04-%02d', $i + 1);
        $peers = array_slice(array_diff(array_reverse(array_keys($titles)), array($slug)), 0, 2);
        $items = '';
        foreach ($peers as $peer) {
            $items .= '<li><a href="/journal/' . $peer . '/">' . $titles[$peer] . '</a></li>';
        }
        $html = <<<HTML
<!doctype html><html><head><title>{$title}</title></head><body>{$header}<main class="site-main"><article class="post">
<h1 class="post-title">{$title}</h1><p class="post-date"><time datetime="{$date}">{$date}</time></p>
<div class="post-body"><p>Observations about {$slug} trees.</p><p>A second note about {$slug} leaves.</p><p>A final note about {$slug} bark.</p></div>
<div class="related"><h3>Related Posts</h3><ul class="related-list">{$items}</ul></div>
</article></main>{$footer}</body></html>
HTML;
        $files[] = array(
            'path' => 'journal/' . $slug . '/index.html',
            'content' => $html,
            'metadata' => array(
                'post_type' => 'post',
                'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => $date . 'T00:00:00Z', 'terms' => array('Trees')),
            ),
        );
    }
    return $files;
};

$sharedQueryCheck = static function (array $plan, array $expect, string $case, array &$failures): void {
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $single = $templates['single'] ?? '';
    $assert = static function (bool $condition, string $message) use ($case, &$failures): void {
        if (!$condition) {
            $failures[] = $case . ': ' . $message;
        }
    };

    $assert($expect['postCount'] === count($posts), 'All entries are projected as posts');
    $assert(1 === preg_match_all('~<!-- wp:query (\{[^\n]*\}) -->~', $single, $matches), 'The shared single template has one related query');
    $query = json_decode($matches[1][0] ?? '{}', true, 512, JSON_THROW_ON_ERROR)['query'] ?? array();
    $assert($expect['perPage'] === ($query['perPage'] ?? null) && 'date' === ($query['orderBy'] ?? null) && 'desc' === ($query['order'] ?? null), 'The query selects the two newest entries');
    $assert(true === ($query['excludeCurrent'] ?? null), 'The related query excludes the current post');
    $assert(array('include' => array('post_tag' => array('{{wordpress-site-plan:term:post_tag:trees}}'))) === ($query['taxQuery'] ?? null), 'The related query stays scoped to the Trees tag');
    $assert(str_contains($single, '>Related Posts</h3>'), 'The template retains the related section heading');
    $assert(1 === preg_match('~<!-- wp:post-template\b.*?<!-- wp:post-title \{"isLink":true\} /-->.*?<!-- /wp:post-template -->~s', $single), 'The loop renders linked post titles dynamically');
    foreach ($posts as $post) {
        $assert('single' === ($post['route_template'] ?? 'single'), $post['source_path'] . ' uses the shared single template');
        $body = $post['canonical_block_markup'];
        $assert(str_contains($body, 'Observations about') && !str_contains($body, 'Related Posts') && !str_contains($body, '<!-- wp:query'), $post['source_path'] . ' retains its prose, not the related section');
    }
};

$listExpect = array('titles' => $listTitles, 'blocks' => array('post-content', 'query'));
$thumbBlocks = array('post-content', 'query', 'post-featured-image');
$cardDeclarations = array('flex' => '0 0 auto', 'width' => '33%');
$cases = array(
    'ul without wrappers' => array(static fn(): array => $listFiles('ul', 0), array(), $listExpect, $listCheck),
    'ul behind two wrappers' => array(static fn(): array => $listFiles('ul', 2), array(), $listExpect, $listCheck),
    'ol without wrappers' => array(static fn(): array => $listFiles('ol', 0), array(), $listExpect, $listCheck),
    'ol behind two wrappers' => array(static fn(): array => $listFiles('ol', 2), array(), $listExpect, $listCheck),
    'related thumbnails' => array(static fn(): array => $thumbsFiles(false, false), array(), array('blocks' => $thumbBlocks, 'carousel' => false), $thumbsCheck),
    'disjoint related thumbnails' => array(static fn(): array => $thumbsFiles(true, false), array(), array('blocks' => $thumbBlocks, 'carousel' => false), $thumbsCheck),
    'related carousel' => array(static fn(): array => $thumbsFiles(false, true), array(), array('blocks' => $thumbBlocks, 'carousel' => true), $thumbsCheck),
    'Blogger carousel' => array($realCarouselFiles, array('block_namespace' => 'ssi-example-journal'), array('dateLabels' => array('a' => 'Nov 10, 2023', 'b' => 'Nov 11, 2023', 'c' => 'Nov 12, 2023', 'd' => 'Nov 13, 2023', 'e' => 'Nov 14, 2023')), $realCarouselCheck),
    'Blogger carousel with fewer wrappers' => array($shallowCarouselFiles, array('block_namespace' => 'ssi-example-journal'), array('dateLabels' => array('a' => 'Nov 10, 2023', 'b' => 'Nov 11, 2023', 'c' => 'Nov 12, 2023', 'd' => 'Nov 13, 2023', 'e' => 'Nov 14, 2023')), $realCarouselCheck),
    'template-owned related track CSS' => array(static fn(): array => $transportFiles(true, '.track{display:flex;list-style:none;padding:0}.track>*{flex:0 0 auto;width:33%}'), array(), array('owner' => 'template', 'declarations' => $cardDeclarations), $transportCheck),
    'page-owned listing card CSS' => array(static fn(): array => $transportFiles(false, '.cards{display:flex}.cards>*{flex:0 0 auto;width:33%}:where(.cards>:not(:last-child)){margin-bottom:24px}'), array(), array('owner' => 'page', 'declarations' => $cardDeclarations), $transportCheck),
    'term-scoped shared related query' => array($sharedQueryFiles, array(), array('postCount' => 4, 'perPage' => 2), $sharedQueryCheck),
);

$compiler = new ArtifactCompiler();
$failures = array();
foreach ($cases as $case => [$input, $options, $expect, $check]) {
    $artifact = array('entrypoint' => 'index.html', 'files' => $input()) + $options;
    $plan = $compiler->compile($artifact)->toArray()['source_reports']['wordpress_site_plan'];
    $check($plan, $expect, $case, $failures);
}
if (array() !== $failures) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo "post chrome related queries: passed\n";
