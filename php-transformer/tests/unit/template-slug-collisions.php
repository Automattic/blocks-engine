<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\TemplateSlugs;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// Pages whose terminal slugs collide take a readable route-qualified template.
// When that readable name is the shared key itself, a short route hash makes
// it distinct. The front page and pages with a unique slug keep their key.
$page = static fn(string $path, string $slug, array $extra = array()): array => array('source_path' => ltrim($path, '/') . '.html', 'post_type' => 'page', 'slug' => $slug, 'route' => array('path' => $path)) + $extra;
$pages = TemplateSlugs::qualifyColliding(array(
    $page('/', 'home', array('entrypoint' => true)),
    $page('/about', 'about'),
    $page('/north/about', 'about'),
    $page('/work', 'work'),
));
$expected = array(
    '.html' => null,
    'about.html' => 'page-about-' . substr(hash('sha256', '/about'), 0, 8),
    'north/about.html' => 'page-north-about',
    'work.html' => null,
);
foreach ($pages as $row) {
    $template = $expected[$row['source_path']];
    if (($row['route_template'] ?? null) !== $template || ($row['metadata']['post_meta']['_wp_page_template'] ?? null) !== $template) {
        throw new RuntimeException('Unexpected template for ' . $row['source_path'] . ': ' . var_export($row['route_template'] ?? null, true));
    }
}

// A parent page that only gives its children an address has no layout of its
// own. It still makes the shared key ambiguous for the captured page, but it
// renders through the generic page template instead of a bare one of its own.
$pages = TemplateSlugs::qualifyColliding(array(
    $page('/members', 'members', array('synthetic' => true)),
    $page('/members/one/members', 'members'),
    $page('/members/two/members', 'members'),
));
$templates = array_map(static fn(array $row): ?string => $row['route_template'] ?? null, $pages);
if (array(null, 'page-members-one-members', 'page-members-two-members') !== $templates || isset($pages[0]['metadata']['post_meta']['_wp_page_template'])) {
    throw new RuntimeException('Unexpected templates around a parent page without content: ' . var_export($templates, true));
}

// An article design copies the single template's markup. Its route slug must
// not opt it into the blog page's footer unless single already binds it.
$derived = 'single-post-article-28437348af8d';
$footer = '<!-- wp:template-part {"slug":"footer-blog","area":"footer"} /-->';
foreach (array(false, true) as $baseBindsFooter) {
    $part = array('slug' => 'footer-blog', 'area' => 'footer', 'placement' => array(
        'kind' => 'shared_shell',
        'template_slugs' => $baseBindsFooter ? array('page-blog', 'single') : array('page-blog'),
    ));
    $part = TemplateSlugs::withDerivedTemplate($part, 'single', $derived);
    $article = '<!-- wp:post-content /-->' . ($baseBindsFooter ? $footer : '');
    $plan = array(
        'templates' => array(
            array('slug' => 'page-blog', 'canonical_block_markup' => $footer),
            array('slug' => 'single', 'canonical_block_markup' => $article),
            array('slug' => $derived, 'canonical_block_markup' => $article),
        ),
        'pages' => array(),
        'taxonomy_entities' => array(),
        'author_entities' => array(),
    );
    if (array() !== ThemeTemplates::partBindingMismatches($part, $plan, array($derived => true))) {
        throw new RuntimeException('The derived article and its base must place the footer where expected.');
    }
    $field = $baseBindsFooter ? 'template_slugs' : 'excluded_template_slugs';
    if (!in_array($derived, $part['placement'][$field] ?? array(), true)) {
        throw new RuntimeException('The derived article must inherit the base template footer placement in ' . $field . '.');
    }
}
echo "template-slug-collisions: passed\n";
