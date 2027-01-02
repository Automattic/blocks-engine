<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// #8156: a post captured as desktop and mobile documents holds its article
// once per device. A per-post control (a like button keyed by the post) in
// each copy must not keep the whole article page-owned: the single template
// still binds the title and the content column, and the post keeps only its
// body. Single-device captures and captures without the control factor too.
$titles = array('first' => 'First field note', 'second' => 'Second field note', 'third' => 'Third field note');
$dates = array('first' => '2026-01-05', 'second' => '2026-02-09', 'third' => '2026-03-16');
$files = static function (bool $devices, bool $leaf, bool $islands = false) use ($titles, $dates): array {
    $chrome = static fn(string $main): string => '<header class="site-header"><a href="/">Field Notes</a><nav><a href="/">Home</a><a href="/blog/">Blog</a></nav></header><main class="site-main">' . $main . '</main><footer class="site-footer"><p>© Field Notes</p></footer>';
    $body = static function (string $main) use ($chrome, $devices, $islands): string {
        if (!$devices) return $chrome($main);
        // A desktop document can hold a tablet-only island and its
        // tablet-hidden counterpart, each with its own copy of the article.
        $desktop = $islands && str_contains($main, '<article') ? '<div class="tablet-copy" data-blocks-engine-capture-device-only="tablet">' . $main . '</div><div class="wide-copy" data-blocks-engine-capture-device-hide="tablet">' . $main . '</div>' : $main;
        $copy = static fn(string $device): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope="">' . $chrome('desktop' === $device ? $desktop : $main) . '</div>';
        return $copy('desktop') . $copy('mobile');
    };
    $page = static fn(string $title, string $head, string $main): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css">' . $head . '</head><body>' . $body($main) . '</body></html>';
    $links = '';
    foreach ($titles as $slug => $title) $links .= '<li><a href="/blog/' . $slug . '/">' . $title . '</a></li>';
    $out = array(
        'site.css' => '.data-blocks-engine-capture-mobile-document{display:none}@media (max-width:600px){.data-blocks-engine-capture-mobile-document{display:block}.data-blocks-engine-capture-desktop-document{display:none}}.post{max-width:740px;margin:0 auto}',
        'index.html' => $page('Home', '', '<h1>Welcome</h1><p>Notes from the field.</p><ul>' . $links . '</ul>'),
        'blog/index.html' => $page('Blog', '', '<h1>Blog</h1><ul>' . $links . '</ul>'),
    );
    foreach ($titles as $slug => $title) {
        $head = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $dates[$slug] . 'T09:00:00+00:00"}</script>';
        $article = '<article class="post"><h1 class="post-title">' . $title . '</h1><time datetime="' . $dates[$slug] . '">' . $dates[$slug] . '</time><div class="post-body"><p>Opening of ' . $slug . '.</p><p>Middle of ' . $slug . '.</p><p>Closing of ' . $slug . '.</p></div>' . ($leaf ? '<div class="actions"><button type="button" id="like-' . $slug . '">Like</button></div>' : '') . '</article>';
        $out['blog/' . $slug . '/index.html'] = $page($title, $head, $article);
    }
    return $out;
};

$failures = array();
foreach (array('single' => array(false, false, false), 'devices' => array(true, false, false), 'single + leaf' => array(false, true, false), 'devices + leaf' => array(true, true, false), 'devices + islands + leaf' => array(true, true, true)) as $case => [$devices, $leaf, $islands]) {
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files($devices, $leaf, $islands)))->toArray());
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $single = $templates['single'] ?? '';
    if (!str_contains($single, '<!-- wp:post-title')) $failures[] = $case . ': the single template binds the post title';
    if (!str_contains($single, '<!-- wp:post-date')) $failures[] = $case . ': the single template binds the post date';
    // The content slot sits inside the article column, not bare in the frame.
    if (!preg_match('/"className":"[^"]*\bpost\b[^"]*"[^\n]*?-->.*?<!-- wp:post-content/s', $single)) $failures[] = $case . ': post-content sits in the article column';
    // Each device copy places its own title and content slot; no copy's body
    // is frozen into post-meta fields a new post would leave empty.
    $copies = $devices ? ($islands ? 3 : 2) : 1;
    if ($copies !== substr_count($single, '<!-- wp:post-title') || $copies !== substr_count($single, '<!-- wp:post-content')) $failures[] = $case . ': one title and content slot per device copy';
    if (str_contains($single, 'core/post-meta')) $failures[] = $case . ': no body text is bound to post meta';
    $posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
    if (count($titles) !== count($posts)) $failures[] = $case . ': every article is a post';
    foreach ($posts as $post) {
        $slug = basename(dirname($post['source_path']));
        $content = $post['canonical_block_markup'];
        if (($post['route_template'] ?? 'single') !== 'single') $failures[] = $case . ': ' . $slug . ' renders the single template';
        if (str_contains($content, $titles[$slug])) $failures[] = $case . ': ' . $slug . ' content holds no title copy';
        if (str_contains($content, 'Field Notes')) $failures[] = $case . ': ' . $slug . ' content holds no site chrome';
        foreach (array('Opening', 'Middle', 'Closing') as $part) {
            if (!str_contains($content, $part . ' of ' . $slug)) $failures[] = $case . ': ' . $slug . ' keeps its body (' . $part . ')';
        }
        if ($leaf && !str_contains($content, 'id="like-' . $slug . '"')) $failures[] = $case . ': ' . $slug . ' keeps its per-post control';
        // Device bodies that differ each keep their own device gate, so every
        // device still renders only its own copy.
        $bodies = substr_count($content, 'Opening of ' . $slug);
        if (1 !== $bodies && !($devices && ($islands ? 3 : 2) === $bodies && ($islands ? 2 : 1) === substr_count($content, '"data-blocks-engine-capture-device-document":"desktop"') && 1 === substr_count($content, '"data-blocks-engine-capture-device-document":"mobile"'))) $failures[] = $case . ': ' . $slug . ' keeps one body per device';
    }
}
if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));

echo "post-chrome-device-documents-per-post-leaf: passed\n";
