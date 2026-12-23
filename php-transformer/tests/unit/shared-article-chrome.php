<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// Articles whose chrome differs in one place keep their own templates. The
// chrome those templates still repeat byte for byte is stored in one template
// part each references, header and footer landmarks included.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$titles = array('first' => 'First story', 'second' => 'Second story', 'third' => 'Third story');
$extras = array(
    'first' => '<div class="extra"><a class="call" href="https://example.com/watch">Watch</a></div>',
    'second' => '<aside class="extra"><p>Second edition</p><ul><li>One</li><li>Two</li></ul></aside>',
    'third' => '<section class="extra"><h2>Notice</h2><form action="https://example.com/join" method="post"><label>Email <input type="email" name="email" required></label><button type="submit">Join</button></form></section>',
);
$style = '<style>.shell{display:block}.top{display:flex;padding:12px;background:#eee}.brand{font-weight:700;padding:4px}.hero{padding:80px 0;background:#123;color:#fff}.legal{padding:40px;background:#222;color:#fff}.legal .cols{display:flex;gap:24px}</style>';
$page = static function (string $title, string $extra, string $main, string $head = '') use ($style): string {
    return '<!doctype html><html><head><title>' . $title . '</title>' . $style . $head . '</head><body><div class="shell">'
        . '<div class="top"><div class="brand"><p>North <strong>Journal</strong> of everyday reading</p></div>' . $extra . '</div>'
        . $main
        . '<div class="legal"><footer><div class="cols"><p>North Journal contact details</p><p>12 Example Street, Exampleton</p></div><p>All rights reserved by North Journal</p></footer></div>'
        . '</div></body></html>';
};
$files = array('index.html' => str_replace('everyday reading', 'weekend reading', $page('Home', '', '<main><h1>Home</h1><p>Welcome.</p></main>')));
$month = 0;
foreach ($titles as $slug => $title) {
    ++$month;
    $files['journal/' . $slug . '/index.html'] = $page($title, $extras[$slug],
        '<div class="hero"><article><h1>' . $title . '</h1><time datetime="2026-0' . $month . '-01">2026-0' . $month . '-01</time><div class="body"><p>Body of the ' . $slug . ' story.</p><p>More of the ' . $slug . ' story.</p></div></article><div class="topics"><h2>Topics</h2><p>Browse all topics</p><p>Every story is filed under one topic, from local walks to seasonal recipes.</p><nav aria-label="Topics"><a href="/">Home</a><a href="/journal/first/">Latest</a></nav></div></div>',
        '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"' . $title . '","datePublished":"2026-0' . $month . '-01"}</script>');
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_filter(array_column($plan['templates'], 'canonical_block_markup', 'slug'), static fn(string $slug): bool => str_starts_with($slug, 'single'), ARRAY_FILTER_USE_KEY);
$parts = array_column($plan['template_parts'], null, 'slug');
if (getenv('SHOW')) { foreach ($templates as $s => $m) echo "== $s\n$m\n"; foreach ($parts as $s => $p) echo "-- $s\n{$p['canonical_block_markup']}\n"; foreach ($plan['pages'] as $p) echo $p['post_type'], ' ', $p['slug'] ?? '', ' ', $p['route_template'] ?? '-', "\n"; }
if (count($templates) < 3) $fail('the fixture should keep one template per article layout, found ' . count($templates));
foreach (array('everyday reading', 'Browse all topics') as $text) {
    $holders = array_keys(array_filter($parts, static fn(array $part): bool => str_contains($part['canonical_block_markup'], $text)));
    if (1 !== count($holders)) $fail("'{$text}' should be stored in exactly one part, found " . count($holders));
    if (true !== ($parts[$holders[0]]['placement']['unwrap_frontend'] ?? null)) $fail("the part holding '{$text}' renders without a transport wrapper");
    foreach ($templates as $slug => $markup) {
        if (str_contains($markup, $text)) $fail("{$slug} must not inline '{$text}'");
        if (1 !== substr_count($markup, '"slug":"' . $holders[0] . '"')) $fail("{$slug} must reference {$holders[0]} once");
    }
}
foreach ($templates as $slug => $markup) if (1 !== substr_count($markup, '<!-- wp:post-content')) $fail("{$slug} keeps its own content slot");
// A form anchored after the shared chrome follows its shortened template.
$anchored = 0;
$walk = static function (mixed $value) use (&$walk, &$anchored, $plan, $fail): void {
    if (!is_array($value)) return;
    if (isset($value['source_path'], $value['search_block_markup'], $value['position']['offset']) && str_starts_with($value['source_path'], 'wordpress-site-plan/templates/')) {
        $markup = array_column($plan['templates'], 'canonical_block_markup', 'source_path')[$value['source_path']] ?? '';
        if ($value['search_block_markup'] !== substr($markup, $value['position']['offset'], $value['position']['length'])) $fail('a template binding must point at its block');
        ++$anchored;
    }
    foreach ($value as $child) $walk($child);
};
$walk(array($plan['runtime_declarations'], $plan['runtime_entity_records'] ?? array()));
if (0 === $anchored) $fail('the fixture should bind a form inside an article template');
// Shared chrome can hold a shell part's reference. The template still binds
// that shell once publishing has renamed the reference's own class.
$reference = static fn(string $slug, string $class): string => '<!-- wp:template-part {"slug":"' . $slug . '","tagName":"div","className":"' . $class . '"} /-->';
foreach (array('blocks-engine-shell-transport' => array(), 'paper-transport' => array(ClassPublisher::MAP_KEY => array('blocks-engine-shell-transport' => 'paper-transport'))) as $class => $published) {
    $note = array('slug' => 'footer-note', 'area' => 'footer', 'placement' => array('kind' => 'inline_shared_shell'), 'canonical_block_markup' => '<!-- wp:paragraph --><p>Note</p><!-- /wp:paragraph -->');
    $holder = array('slug' => 'article-chrome', 'area' => 'uncategorized', 'placement' => array('kind' => 'shared_template_content', 'template_slugs' => array('single'), 'unwrap_frontend' => true), 'canonical_block_markup' => '<!-- wp:group --><div class="wp-block-group">' . $reference('footer-note', $class) . '</div><!-- /wp:group -->');
    $bound = $published + array('templates' => array(array('slug' => 'single', 'shell_frame' => array('footer-note'), 'canonical_block_markup' => $reference('article-chrome', $class))), 'template_parts' => array($note, $holder), 'taxonomy_entities' => array(), 'author_entities' => array(), 'pages' => array());
    try {
        foreach (array($note, $holder) as $part) ThemeTemplates::assertPartBound($part, $bound, array());
    } catch (InvalidArgumentException $exception) {
        $fail("a shell referenced inside shared chrome binds its template with {$class}: " . $exception->getMessage());
    }
}
echo "shared-article-chrome: passed\n";
