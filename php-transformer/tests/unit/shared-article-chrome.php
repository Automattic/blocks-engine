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
// This note is small but appears in all three article layouts.
$note = '<p class="edition-note">The weekend edition is printed on recycled paper and delivered to independent bookshops. You can also pick up a copy at the library, the station, or the Sunday market. Back issues are available from the reading room during opening hours.</p>';
$page = static function (string $title, string $extra, string $main, string $head = '', string $topTag = 'div', string $trailing = '') use ($style, $note): string {
    return '<!doctype html><html><head><title>' . $title . '</title>' . $style . $head . '</head><body><div class="shell">'
        . '<' . $topTag . ' class="top"><div class="brand"><p>North <strong>Journal</strong> of everyday reading</p></div>' . $extra . ('' !== $extra ? $note : '') . '</' . $topTag . '>'
        . $main
        . '<div class="legal"><footer><div class="cols"><p>North Journal contact details</p><p>12 Example Street, Exampleton</p></div><p>All rights reserved by North Journal</p></footer></div>'
        . $trailing . '</div></body></html>';
};
$topics = '<div class="topics"><h2>Topics</h2><p>Browse all topics</p><p>Every story is filed under one topic, from local walks to seasonal recipes.</p><nav aria-label="Topics"><a href="/">Home</a><a href="/journal/first/">Latest</a></nav></div>';
$files = array('index.html' => str_replace('everyday reading', 'weekend reading', $page('Home', '', '<main><h1>Home</h1><p>Welcome.</p></main>')));
$month = 0;
foreach ($titles as $slug => $title) {
    ++$month;
    $files['journal/' . $slug . '/index.html'] = $page($title, $extras[$slug],
        '<div class="hero"><article><h1>' . $title . '</h1><time datetime="2026-0' . $month . '-01">2026-0' . $month . '-01</time><div class="body"><p>Body of the ' . $slug . ' story.</p><p>More of the ' . $slug . ' story.</p></div></article>' . $topics . '</div>',
        '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"' . $title . '","datePublished":"2026-0' . $month . '-01"}</script>');
}
// A page that shows the topics box in its own content keeps that copy. It does
// not stop the article templates from storing theirs once.
$files['topics/index.html'] = $page('Topics', '', '<main><h1>Find a story</h1>' . $topics . '</main>');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_filter(array_column($plan['templates'], 'canonical_block_markup', 'slug'), static fn(string $slug): bool => str_starts_with($slug, 'single'), ARRAY_FILTER_USE_KEY);
$parts = array_column($plan['template_parts'], null, 'slug');
$holding = array_filter($plan['pages'], static fn(array $page): bool => str_contains($page['canonical_block_markup'], 'Browse all topics'));
if (array('topics/index.html') !== array_values(array_column($holding, 'source_path'))) $fail('the topics page keeps its own copy of the box in its content');
if (getenv('SHOW')) { foreach ($templates as $s => $m) echo "== $s\n$m\n"; foreach ($parts as $s => $p) echo "-- $s\n{$p['canonical_block_markup']}\n"; foreach ($plan['pages'] as $p) echo $p['post_type'], ' ', $p['slug'] ?? '', ' ', $p['route_template'] ?? '-', "\n"; }
if (count($templates) < 3) $fail('the fixture should keep one template per article layout, found ' . count($templates));
foreach (array('everyday reading', 'Browse all topics', 'The weekend edition is printed') as $text) {
    $holders = array_keys(array_filter($parts, static fn(array $part): bool => str_contains($part['canonical_block_markup'], $text)));
    if (1 !== count($holders)) $fail("'{$text}' should be stored in exactly one part, found " . count($holders));
    if (true !== ($parts[$holders[0]]['placement']['unwrap_frontend'] ?? null)) $fail("the part holding '{$text}' renders without a transport wrapper");
    foreach ($templates as $slug => $markup) {
        if (str_contains($markup, $text)) $fail("{$slug} must not inline '{$text}'");
        if (1 !== substr_count($markup, '"slug":"' . $holders[0] . '"')) $fail("{$slug} must reference {$holders[0]} once");
    }
}
foreach ($templates as $slug => $markup) if (1 !== substr_count($markup, '<!-- wp:post-content')) $fail("{$slug} keeps its own content slot");
// The first template also shows the menu box in its opened overlay. Every
// place it repeats the box references the one part the templates share (#9441).
$box = static fn(string $class, string $inner): string => '<!-- wp:group {"className":"' . $class . '"} --><div class="wp-block-group ' . $class . '">' . $inner . '</div><!-- /wp:group -->';
$menu = $box('menu', implode('', array_map(static fn(string $item): string => '<!-- wp:paragraph --><p>' . $item . '</p><!-- /wp:paragraph -->', array('All of our stories, newest first', 'Walks and routes near the town', 'Recipes for every season of the year', 'About the journal and its editors', 'Write to us or visit the office', 'Subscribe to the weekly letter'))));
$slot = '<!-- wp:post-content /-->';
$repeating = array(
    array('slug' => 'single', 'canonical_block_markup' => $box('top', $menu) . $box('overlay', $menu) . $slot),
    array('slug' => 'single-post-article-0123456789ab', 'canonical_block_markup' => $box('top solid', $menu) . $slot),
);
$repeatedParts = array();
$theme = array();
ThemeTemplates::shareArticleChrome($repeating, $repeatedParts, array_fill_keys(array_column($repeating, 'slug'), true), $theme, array(), array());
if (1 !== count($repeatedParts) || $menu !== $repeatedParts[0]['canonical_block_markup']) $fail('a box one template repeats is stored in one part, found ' . count($repeatedParts));
foreach (array(2, 1) as $index => $places) {
    $markup = $repeating[$index]['canonical_block_markup'];
    if ($places !== substr_count($markup, '"slug":"article-chrome"') || str_contains($markup, 'Recipes for every season')) $fail("{$repeating[$index]['slug']} must reference the menu part at all {$places} places");
}
try {
    ThemeTemplates::assertPartBound($repeatedParts[0], array('templates' => $repeating, 'template_parts' => $repeatedParts, 'taxonomy_entities' => array(), 'author_entities' => array(), 'pages' => array()), array());
} catch (InvalidArgumentException $exception) {
    $fail('a part referenced at each repeated place stays validly bound: ' . $exception->getMessage());
}
// Captured pages can share a box with an article that the template for new
// pages never held. The part binds the templates it was taken from only.
$lifecycle = static fn(string $slug, string $markup): array => array('slug' => $slug, 'canonical_block_markup' => $markup, 'source_relation' => 'generated_native_lifecycle', 'shell_frame' => array('header'));
$withNewPage = array(
    $lifecycle('page', $box('page', $slot . $menu)),
    $lifecycle(ThemeTemplates::AUTHORED_PAGE, $box('page', $slot)),
    array('slug' => 'single-post-article-0123456789ab', 'canonical_block_markup' => $box('article', $menu . $slot)),
);
$newPageParts = $newPageTheme = array();
$pageFrame = array('page' => array('opening' => '<!-- wp:group {"className":"page"} --><div class="wp-block-group page">', 'closing' => $menu . '</div><!-- /wp:group -->', 'shells' => array()));
ThemeTemplates::shareArticleChrome($withNewPage, $newPageParts, array('single-post-article-0123456789ab' => true), $newPageTheme, array(), array(), $pageFrame);
if (array($menu) !== array_column($newPageParts, 'canonical_block_markup')) $fail('the page and the article share the menu box');
try {
    ThemeTemplates::assertPartBound($newPageParts[0], array('templates' => $withNewPage, 'template_parts' => $newPageParts, 'taxonomy_entities' => array(), 'author_entities' => array(), 'pages' => array()), array());
} catch (InvalidArgumentException $exception) {
    $fail('a box the new-page template never held stays validly bound: ' . $exception->getMessage());
}
// Two different article layouts repeat one modestly sized group. Its two
// references cost less than the duplicate, but the net savings are smaller
// than one reference. A shorter group stays inline, and so does a longer one
// that shows nothing: a part for it would hold nothing to edit.
$painted = $box('ornamental-rule trim-accent trim-accent-muted trim-accent-narrow trim-accent-wide carries-corner-color', '<!-- wp:paragraph --><p>New issue</p><!-- /wp:paragraph -->');
$short = $box('small-trim', '<!-- wp:paragraph --><p>Free</p><!-- /wp:paragraph -->');
$blank = $box('ornamental-rule trim-accent trim-accent-muted trim-accent-narrow trim-accent-wide carries-corner-color', "<!-- wp:paragraph --><p><mark>\u{200B}</mark>&nbsp;</p><!-- /wp:paragraph -->");
$pair = array(
    array('slug' => 'single', 'canonical_block_markup' => $box('wide', $painted . $blank . $short . $slot)),
    array('slug' => 'single-post-article-0123456789ab', 'canonical_block_markup' => $box('narrow', $slot . $short . $blank . $painted)),
);
$originalPair = array_column($pair, 'canonical_block_markup', 'slug');
$pairParts = $pairTheme = array();
ThemeTemplates::shareArticleChrome($pair, $pairParts, array_fill_keys(array_keys($originalPair), true), $pairTheme, array(), array());
if (array($painted) !== array_column($pairParts, 'canonical_block_markup')) $fail('share the group that pays for its references, not the short or the blank one');
foreach ($pair as $template) {
    if (str_contains($template['canonical_block_markup'], $painted) || !str_contains($template['canonical_block_markup'], $short)) $fail('only the larger group moves to a part');
}
if ($originalPair !== ThemeTemplates::rendered(array('templates' => $pair, 'template_parts' => $pairParts))) $fail('the shared group must render in its original position');

// Leave a distinct frame around the returns page; the surrounding wrappers
// differ, so only the notice itself is common to the page and the article.
$returnsNote = 'The reading room accepts returns during market hours. Put your books in the blue box beside the desk. If you need a receipt, write your name and library card number on the slip. The librarian collects slips at closing time and checks the titles against the lending register. Ask at the desk if you need help renewing a loan or finding another book for the weekend.';
$notice = static fn(string $id): string => '<div id="' . $id . '"><p>' . $returnsNote . '</p></div>';
$mixedFiles = array();
foreach (array('index.html' => 'Home', 'hours/index.html' => 'Hours', 'parking/index.html' => 'Parking', 'returns/index.html' => 'Returns') as $path => $title) {
    $mixedFiles[$path] = $page($title, '', '<main><h1>' . $title . '</h1><p>Visit our reading room.</p></main>', '', 'header', 'Returns' === $title ? $notice('return-notice') : '');
}
foreach ($titles as $slug => $title) {
    $mixedFiles['journal/' . $slug . '/index.html'] = $page($title, $extras[$slug],
        '<div class="hero"><article><h1>' . $title . '</h1><div class="body"><p>Body of the ' . $slug . ' story.</p><p>More of the ' . $slug . ' story.</p></div></article>' . $topics . '</div>',
        '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"' . $title . '","datePublished":"2026-01-01"}</script>',
        'header', 'first' === $slug ? $notice('delivery-notice') : '');
}
$mixed = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $mixedFiles))->toWordPressSitePlanView()['wordpress_site_plan'];
$mixedParts = array_column($mixed['template_parts'], null, 'slug');
$holders = array_keys(array_filter($mixedParts, static fn(array $part): bool => str_contains($part['canonical_block_markup'], $returnsNote)));
if (1 !== count($holders) || empty($mixedParts[$holders[0]]['placement']['unwrap_frontend'])) $fail('the page frame and article must share one unwrapped notice');
$mixedTemplates = array_column($mixed['templates'], 'canonical_block_markup', 'slug');
$pageFrame = $mixedTemplates['page-returns'] ?? '';
$articleFrames = array_filter($mixedTemplates, static fn(string $markup, string $slug): bool => str_starts_with($slug, 'single') && str_contains($markup, 'id="delivery-notice"'), ARRAY_FILTER_USE_BOTH);
if (1 !== count($articleFrames)) $fail('one article template owns the delivery notice wrapper');
foreach (array('return-notice' => $pageFrame, 'delivery-notice' => reset($articleFrames)) as $id => $markup) {
    $reference = '<!-- wp:template-part {"slug":"' . $holders[0] . '",';
    if (str_contains($markup, $returnsNote) || 1 !== preg_match('~<div id="' . $id . '"[^>]*>' . preg_quote($reference, '~') . '~', $markup)) $fail("{$id} must reference the notice inside its original wrapper");
}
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
