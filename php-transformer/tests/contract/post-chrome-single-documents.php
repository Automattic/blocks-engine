<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

foreach (array('proven' => true, 'ambiguous' => false) as $case => $proven) {
    $files = array('index.html' => '<h1>Journal</h1>');
    // Different sections: neither post's route-specific chrome merges into the other's design.
    foreach (array('2026/alpha', '2025/beta') as $i => $path) {
        $slug = basename($path);
        $title = ucfirst($slug) . ' story';
        $date = '2026-01-0' . ($i + 1);
        $body = '<div class="entry-content" id="body-' . $slug . '"><p>Article for ' . $slug . '</p><p>End for ' . $slug . '</p></div>';
        $files['index.html'] .= '<a href="/' . $path . '.html">' . $title . '</a>';
        $files[$path . '.html'] = '<!doctype html><html><head><title>' . $title . '</title><script type="application/ld+json">{"@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script></head><body><main><article>'
            . ($proven ? '<h1>' . $title . '</h1>' : '') . '<time datetime="' . $date . '">' . $date . '</time>' . $body
            . '<ul class="labels"><li>Label ' . $slug . '</li></ul></article></main></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $posts = array_column($plan['pages'], null, 'source_path');
    foreach (array('2026/alpha', '2025/beta') as $path) {
        $slug = basename($path);
        $post = $posts[$path . '.html'];
        $body = $post['canonical_block_markup'];
        $template = $templates[$post['route_template'] ?? 'single'];
        $assert = static function (bool $condition, string $message) use ($case, $slug): void {
            if (!$condition) throw new RuntimeException($case . '/' . $slug . ': ' . $message);
        };
        $assert('post' === $post['post_type'] && str_contains($body, 'Article for ' . $slug), 'article content remains editable');
        if ($proven) {
            $assert(str_contains($template, '<!-- wp:post-title') && str_contains($template, '<!-- wp:post-date') && 1 === substr_count($template, '<!-- wp:post-content'), 'imported template owns the title, date and body slot');
            $assert(str_contains($template, 'Label ' . $slug) && !str_contains($body, 'Label ') && !str_contains($body, '<h1'), 'route-specific chrome stays outside the article');
            $assert(str_contains($templates['single'], '<!-- wp:post-date'), 'new posts get the same design');
            $assert(!in_array('wordpress_site_plan_post_chrome_order_retained', array_column($plan['diagnostics'], 'code'), true), 'a factored post reports no retained order');
        } else {
            $assert(str_contains($body, 'Label ' . $slug), 'declined factoring retains the capture');
            $findings = array_filter($plan['diagnostics'], static fn(array $row): bool => ($row['source_path'] ?? null) === $post['source_path'] && 'page' === ($row['unit'] ?? null) && str_starts_with($row['code'], 'wordpress_site_plan_post_chrome_') && !empty($row['reason_code']));
            $assert(array() !== $findings, 'declined factoring reports a page-specific reason');
        }
    }
}
echo "post chrome single documents: passed\n";
