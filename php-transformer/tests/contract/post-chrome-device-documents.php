<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

$compiler = new ArtifactCompiler();
$cases = array(
    'single' => array(false, false, false),
    'devices' => array(true, false, false),
    'single + leaf' => array(false, true, false),
    'devices + leaf' => array(true, true, false),
    'different device bodies' => array(true, true, true),
);
foreach ($cases as $case => [$devices, $leaf, $differentBodies]) {
    $files = array('index.html' => '<h1>Journal</h1>');
    foreach (array('alpha', 'beta', 'gamma') as $i => $slug) {
        $title = ucfirst($slug) . ' story';
        $date = '2026-01-0' . ($i + 1);
        $files['index.html'] .= '<a href="/' . $slug . '.html">' . $title . '</a>';
        $chrome = '<header><p>Journal header</p></header><main><article class="post-column"><h1 class="post-title">' . $title . '</h1><time datetime="' . $date . '">' . $date . '</time><div class="entry"><p>Intro for ' . $slug . '</p><p>Middle for ' . $slug . '</p><p>End for ' . $slug . '</p></div>' . ($leaf ? '<div class="actions"><button type="button" id="like-' . $slug . '">Like</button></div>' : '') . '</article><aside class="journal-sidebar"><p>About the journal</p></aside></main><footer><p>Journal footer</p></footer>';
        $capture = '';
        foreach (array('desktop', 'mobile') as $profile) {
            $copy = $differentBodies && 'mobile' === $profile ? str_replace('Middle for ', 'Mobile-only middle for ', $chrome) : $chrome;
            $capture .= '<div class="data-blocks-engine-capture-' . $profile . '-document" data-blocks-engine-capture-device-document="' . $profile . '" data-blocks-engine-capture-document-scope="">' . $copy . '</div>';
        }
        $files[$slug . '.html'] = '<!doctype html><html><head><title>' . $title . '</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script></head><body>' . ($devices ? $capture : $chrome) . '</body></html>';
    }
    $plan = $compiler->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $single = $templates['single'];
    $assert = static function (bool $condition, string $message) use ($case): void {
        if (!$condition) throw new RuntimeException($case . ': ' . $message);
    };
    $assert(str_contains($single, '<!-- wp:post-title') && str_contains($single, '<!-- wp:post-date') && str_contains($single, 'post-column'), 'single keeps the title, date and article column');
    $assert(2 === substr_count($single, '<!-- wp:template-part'), 'single keeps the shared header and footer');
    $assert(str_contains($single, 'journal-sidebar'), 'single keeps the sidebar');
    $posts = array_filter($plan['pages'], static fn(array $page): bool => 'post' === $page['post_type']);
    $assert(3 === count($posts), 'all articles import as posts');
    if ($devices && $leaf) {
        $assert(2 === substr_count($single, '<!-- wp:post-content'), 'both device copies have a body slot in the hierarchy template');
        $assert(!str_contains($single, 'like-'), 'authored posts do not inherit a captured post’s control');
    }
    foreach ($posts as $post) {
        $body = $post['canonical_block_markup'];
        $slug = basename($post['source_path'], '.html');
        if ($differentBodies) {
            $assert(str_contains($body, 'Mobile-only middle for ' . $slug) && str_contains($body, '>Middle for ' . $slug), 'both distinct bodies survive');
            $assert(!str_contains($templates[$post['route_template']], '<!-- wp:post-title'), 'retained captures still use their original frame');
            continue;
        }
        $assert(!str_contains($body, '<h1') && str_contains($body, 'End for ' . $slug), 'post content keeps the article without the title');
        if (!$devices || !$leaf) continue;
        $assert(1 === substr_count($body, 'Intro for ' . $slug) && !str_contains($body, 'like-'), 'one editable body with no per-post controls');
        $template = $templates[$post['route_template'] ?? 'single'];
        $copies = 0;
        foreach ((new BlockMarkupIndex($template))->topLevel() as $range) {
            $copy = substr($template, $range['offset'], $range['length']);
            if (!preg_match('/data-blocks-engine-capture-(desktop|mobile)-document/', $copy, $match)) continue;
            ++$copies;
            $title = strpos($copy, '<!-- wp:post-title');
            $date = strpos($copy, '<!-- wp:post-date');
            $content = strpos($copy, '<!-- wp:post-content');
            $assert(false !== $title && false !== $date && false !== $content && $title < $date && $date < $content, 'each capture binds the title, date and body in order');
            $anchor = 'like-' . $slug . ('mobile' === $match[1] ? '--data-blocks-engine-capture-mobile' : '');
            $assert(str_contains($copy, 'id="' . $anchor . '"'), 'the capture keeps its original control anchor');
        }
        $assert(2 === $copies, 'each imported template preserves both device documents');
    }
    if ($devices && $leaf) $assert(!in_array('wordpress_site_plan_post_chrome_order_retained', array_column($plan['diagnostics'], 'code'), true), 'no order-retained fallback for factored documents');
}
echo "post chrome device documents: passed\n";
