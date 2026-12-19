<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$posts = array(16 => array('C'), 10 => array(), 9 => array('A', 'B'));
$compile = static function (bool $padded) use ($posts): array {
    $files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><body><h1>Home</h1></body></html>'));
    foreach ($posts as $day => $terms) {
        $path = 'note-' . $day . '.html';
        $title = 'Note ' . $day;
        $iso = sprintf('2026-12-%02dT12:00:00Z', $day);
        $links = array() === $terms ? '' : '<span class="byline post-labels">' . implode(' ', array_map(static fn(string $term): string => '<a href="/tag/' . strtolower($term) . '/" rel="tag">' . $term . '</a>', $terms)) . '</span>';
        $files[] = array('path' => $path, 'metadata' => array('post_type' => 'post', 'declared_content' => array('published' => $iso, 'terms' => $terms)), 'content' => '<!doctype html><html><head><title>' . $title . '</title><meta property="article:published_time" content="' . $iso . '"><style>.post-labels a {background-color: #eee; border-radius: 8px; padding: 4px 8px;}</style></head><body><article class="post"><header><h1 class="post-title">' . $title . '</h1><p class="post-meta"><time datetime="' . $iso . '">December ' . ($padded ? sprintf('%02d', $day) : $day) . ', 2026</time></p></header><div class="entry-content"><p>First paragraph of ' . $title . '.</p><p>Second paragraph of ' . $title . '.</p></div><div class="post-footer"><div class="post-footer-line post-footer-line-2">' . $links . '</div><p>End of article.</p></div></article></body></html>');
    }
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};

foreach (array(true, false) as $padded) {
    $plan = $compile($padded);
    WordPressSitePlan::assertValid($plan);
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $pages = array_filter($plan['pages'], static fn(array $page): bool => 'post' === $page['post_type']);
    $assert(3 === count($pages), 'Three posts were imported.');
    $slugs = array_unique(array_map(static fn(array $page): string => $page['route_template'] ?? 'single', $pages));
    $assert(1 === count($slugs), 'All three posts use the same template.');
    $markup = $templates[reset($slugs)];
    $assert(1 === substr_count($markup, '<!-- wp:post-date ') && str_contains($markup, $padded ? '"format":"F d, Y"' : '"format":"F j, Y"'), 'All posts use the one byline format proved by the ninth.');
    $assert(1 === substr_count($markup, '<!-- wp:post-terms ') && str_contains($markup, '"term":"post_tag"'), 'The footer binds native post tags.');
    $assert(str_contains($markup, 'post-footer-line-2') && str_contains($markup, 'post-labels') && !str_contains($markup, 'href="/tag/'), 'The source row and chip classes survive without literal terms.');
    $assert(str_contains($templates['single'], '<!-- wp:post-terms '), 'The authored template uses the same native binding.');
    $css = implode("\n", array_column($plan['assets'], 'content'));
    $assert(1 === preg_match('/\.post-labels a\s*\{[^}]*border-radius:8px/', $css), 'The source chip rule still targets the generated term links.');
    $termsByDay = array();
    foreach ($pages as $page) {
        $assert(!str_contains($page['canonical_block_markup'], 'post-footer-line-2'), 'The label row belongs to the template, not the editable post body.');
        $terms = array();
        foreach ($plan['taxonomy_entities'] as $entity) {
            if ('post_tag' === ($entity['taxonomy'] ?? null) && in_array($page['source_path'], $entity['membership_source_paths'], true)) $terms[] = $entity['name'];
        }
        sort($terms);
        $day = (int) substr($page['source_path'], 5);
        $assert($posts[$day] === $terms, 'The post owns its source terms, including the empty case.');
        $termsByDay[$day] = $terms;
    }
    if (function_exists('do_blocks')) {
        // Run through the actual core render callbacks in the WordPress integration suite.
        $render = static function (int $day, array $terms, string $template) use ($assert, $padded): void {
            $previous = $GLOBALS['post'] ?? null;
            $postId = wp_insert_post(array('post_title' => 'Post terms render contract', 'post_status' => 'publish', 'post_date' => sprintf('2020-12-%02d 12:00:00', $day)), true);
            $assert(is_int($postId) && $postId > 0, 'The render post was created.');
            $created = array();
            try {
                $termIds = array();
                foreach ($terms as $name) {
                    $term = term_exists($name, 'post_tag');
                    if (!$term) {
                        $term = wp_insert_term($name, 'post_tag');
                        $assert(!is_wp_error($term), 'The render term was created.');
                        $created[] = (int) $term['term_id'];
                    }
                    $termIds[] = (int) $term['term_id'];
                }
                wp_set_object_terms($postId, $termIds, 'post_tag');
                $GLOBALS['post'] = get_post($postId);
                $html = do_blocks($template);
                $dom = new DOMDocument();
                @$dom->loadHTML($html);
                $xpath = new DOMXPath($dom);
                $row = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " post-footer-line-2 ")]')->item(0);
                $assert($row instanceof DOMElement, 'The footer row renders, even without terms.');
                $rendered = array();
                foreach ($row->getElementsByTagName('a') as $link) $rendered[] = $link->textContent;
                sort($rendered);
                $assert($terms === $rendered, 'Native post terms render exactly the current post tags.');
                $labels = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " post-labels ")]', $row)->length;
                $assert((array() === $terms ? 0 : 1) === $labels, 'Labels render only for tagged posts.');
                // Untagged source rows carry only .post-footer-line-2; core/post-terms renders nothing without terms.
                if (array() === $terms) $assert('' === trim($row->textContent), 'An untagged post renders the empty source row.');
                $assert(str_contains($html, 'December ' . ($padded ? sprintf('%02d', $day) : $day) . ', 2020'), 'The date format renders from current post data.');
            } finally {
                $GLOBALS['post'] = $previous;
                wp_delete_post($postId, true);
                foreach ($created as $termId) wp_delete_term($termId, 'post_tag');
            }
        };
        foreach ($termsByDay as $day => $terms) $render($day, $terms, $markup);
        $render(7, array('New tag'), $templates['single']);
    }
}
fwrite(STDOUT, "post-chrome-terms-and-date: ok\n");
