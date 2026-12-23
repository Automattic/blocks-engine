<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryLoops;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\TemplateSlugs;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// A post whose content carries its own footer renders through the implicit
// per-slug override ThemeTemplates::build gave it (a bare content slot), not
// through `single`. Article chrome factoring must resolve that effective
// template: it must not re-route the post away and leave the override in the
// plan with no route, which the shared shell footer would then bind with no
// reference and no chrome-carrying page (#8829).
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};
$group = static fn(string $class, string $inner): string => '<!-- wp:group {"className":"' . $class . '"} --><div class="wp-block-group ' . $class . '">' . $inner . '</div><!-- /wp:group -->';
$paragraph = static fn(string $html): string => '<!-- wp:paragraph --><p>' . $html . '</p><!-- /wp:paragraph -->';
$article = static function (string $title, string $day) use ($group, $paragraph): string {
    $header = $group('entry-header', '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">' . $title . '</h1><!-- /wp:heading -->' . $paragraph('August ' . $day . ', 2020'));
    $body = $group('entry-content', $paragraph('Body text for ' . $title . '.') . $paragraph('More body for ' . $title . '.'));
    $share = $group('share', $paragraph('Share this story with friends.'));
    return '<!-- wp:group {"tagName":"article"} --><article class="wp-block-group">' . $header . $body . $share . '</article><!-- /wp:group -->';
};
$ownFooter = '<!-- wp:group {"tagName":"footer"} --><footer class="wp-block-group">' . $paragraph('Page footer authored in the content.') . '</footer><!-- /wp:group -->';
$footerReference = '<!-- wp:template-part {"slug":"footer","area":"footer","tagName":"footer","className":"blocks-engine-shell-transport"} /-->';
$headerReference = '<!-- wp:template-part {"slug":"header","area":"header","tagName":"header","className":"blocks-engine-shell-transport"} /-->';
$part = static fn(string $slug, string $area, array $placement): array => array('slug' => $slug, 'area' => $area, 'tag_name' => $area, 'title' => ucfirst($slug), 'canonical_block_markup' => $paragraph('Shared ' . $slug), 'placement' => array('kind' => 'shared_shell') + $placement);
$template = static fn(string $slug, string $markup): array => array('slug' => $slug, 'target_path' => 'templates/' . $slug . '.html', 'canonical_block_markup' => $markup, 'source_relation' => 'generated_native_lifecycle');
$identity = static fn(string $markup): string => ChromeIdentity::markup($markup);
// One chrome-carrying post has no peer to cut against, so it stays on its
// override. Two of them are cut into one derived article template, which
// takes over the overrides they no longer render through. Posts that
// ThemeTemplates::shareOverrides gave one shared override can also be cut into
// several derived templates, which leaves the shared one to no post (#9442).
foreach (array('retained on its override' => array(array('rates'), null), 'cut from their overrides' => array(array('rates', 'prices'), null), 'split from a shared override' => array(array('rates', 'prices', 'plans', 'terms'), 'single-post-shared-0123456789ab')) as $case => [$carriers, $sharedOverride]) {
    $posts = array();
    foreach (array_merge(array('first', 'second', 'third'), $carriers) as $i => $slug) {
        $markup = $article(ucfirst($slug) . ' story', (string) ($i + 1));
        if (in_array($slug, $carriers, true)) $markup .= $ownFooter;
        // A second layout among the posts on the shared override.
        if (in_array($slug, array('plans', 'terms'), true)) $markup .= $paragraph('Prices exclude tax.');
        $posts[] = array(
            'post_type' => 'post',
            'slug' => $slug,
            'title' => ucfirst($slug) . ' story',
            'source_path' => $slug . '/index.html',
            'reconciliation_identity' => 'post:' . $slug,
            'route' => array('path' => '/' . $slug . '/'),
            'publication_timestamp' => '2020-08-0' . ($i + 1) . 'T00:00:00Z',
            'canonical_block_markup' => $markup,
        ) + (null !== $sharedOverride && in_array($slug, $carriers, true) ? array('route_template' => $sharedOverride) : array());
    }
    $overrides = null === $sharedOverride ? array_map(static fn(string $slug): string => 'single-post-' . $slug, $carriers) : array($sharedOverride);
    foreach ($posts as $post) if (in_array($post['slug'], $carriers, true)) $assert(in_array(TemplateSlugs::forPage($post), $overrides, true), "{$case}: the chrome-carrying post resolves to its override");
    // The override exists because the post does not share the header. The
    // shared footer still applies to it, but the post's content carries its
    // own footer, so build left the override a bare content slot.
    $parts = array(
        $part('header', 'header', array('template_slugs' => array('index', 'single', 'page'), 'excluded_template_slugs' => $overrides)),
        $part('footer', 'footer', array('template_slugs' => array('index', 'single', 'page'))),
    );
    $templates = array(
        $template('index', $headerReference . "\n<!-- wp:post-content /-->\n" . $footerReference . "\n"),
        $template('single', $headerReference . "\n<!-- wp:post-content /-->\n" . $footerReference . "\n"),
    );
    foreach ($overrides as $override) $templates[] = $template($override, "<!-- wp:post-content /-->\n");
    $chrome = new PostChrome(new ListingQueryLoops('', $identity), $identity, static function (array $finding): void {});
    $result = $chrome->extractArticleChrome($posts, $parts, array(), array(), $templates);

    $bySlug = array_column($result['templates'], null, 'slug');
    $routed = array();
    foreach ($result['pages'] as $page) $routed[TemplateSlugs::forPage($page)][] = $page['source_path'];
    foreach (array_keys($bySlug) as $slug) {
        if (str_starts_with((string) $slug, 'single-post-')) $assert(isset($routed[$slug]), "{$case}: article factoring leaves no per-route template without a routed post: {$slug}");
    }
    foreach ($result['pages'] as $page) {
        if (!in_array($page['slug'], $carriers, true)) continue;
        $rendered = $bySlug[TemplateSlugs::forPage($page)]['canonical_block_markup'] ?? null;
        $assert(is_string($rendered), "{$case}: {$page['slug']} keeps a template");
        $assert(!str_contains($rendered, '"slug":"header"'), "{$case}: {$page['slug']} does not gain the header its override excluded");
        $assert(1 === substr_count($rendered . $page['canonical_block_markup'], '<footer') && !str_contains($rendered, '"slug":"footer"'), "{$case}: {$page['slug']} renders only its own footer");
    }

    $overrideSlugs = TemplateSlugs::overrides($result['parts'], array());
    foreach ($result['pages'] as $page) if (isset($page['route_template'])) $overrideSlugs[$page['route_template']] = true;
    $plan = array('templates' => $result['templates'], 'pages' => $result['pages'], 'taxonomy_entities' => array(), 'author_entities' => array());
    foreach ($result['parts'] as $boundPart) {
        try {
            ThemeTemplates::assertPartBound($boundPart, $plan, $overrideSlugs);
        } catch (InvalidArgumentException $error) {
            $assert(false, "{$case}: the {$boundPart['slug']} part stays validly bound after article factoring: " . $error->getMessage());
        }
    }
}

// Articles factored from their overrides can take the `single` slot. An
// override that keeps its own template inherits its shell from `single`, so
// it must keep the binding its markup was built with, whether the new
// design drops a shell the old one had or gains one.
foreach (array('the new design drops the header' => false, 'the new design gains the header' => true) as $case => $gains) {
    $posts = array();
    foreach (array('rates', 'prices', 'profile') as $i => $slug) {
        $posts[] = array(
            'post_type' => 'post',
            'slug' => $slug,
            'title' => ucfirst($slug) . ' story',
            'source_path' => $slug . '/index.html',
            'reconciliation_identity' => 'post:' . $slug,
            'route' => array('path' => '/' . $slug . '/'),
            'publication_timestamp' => '2020-08-0' . ($i + 1) . 'T00:00:00Z',
            'canonical_block_markup' => 'profile' === $slug ? $paragraph('A member profile.') : $article(ucfirst($slug) . ' story', (string) ($i + 1)),
        );
    }
    $articles = array('single-post-rates', 'single-post-prices');
    $with = $headerReference . "\n<!-- wp:post-content /-->\n";
    $without = "<!-- wp:post-content /-->\n";
    $parts = array(
        $part('header', 'header', $gains
            ? array('template_slugs' => array_merge(array('index'), $articles), 'excluded_template_slugs' => array('single'))
            : array('template_slugs' => array('index', 'single'), 'excluded_template_slugs' => $articles)),
    );
    $templates = array($template('index', $with), $template('single', $gains ? $without : $with), $template('single-post-profile', $gains ? $without : $with));
    foreach ($articles as $slug) $templates[] = $template($slug, $gains ? $with : $without);
    $chrome = new PostChrome(new ListingQueryLoops('', $identity), $identity, static function (array $finding): void {});
    $result = $chrome->extractArticleChrome($posts, $parts, array(), array(), $templates);
    $bySlug = array_column($result['templates'], null, 'slug');
    $assert($gains === str_contains($bySlug['single']['canonical_block_markup'], '"slug":"header"'), "{$case}: the factored articles own `single`");
    $assert(isset($bySlug['single-post-profile']), "{$case}: the profile keeps its override");
    $assert(!$gains === TemplateSlugs::partBindsTemplate($result['parts'][0], 'single-post-profile'), "{$case}: the profile override keeps its header binding");
}
fwrite(STDOUT, "article chrome override template: passed\n");
