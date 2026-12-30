<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// The layout boxes around every article's content also hold the home page's
// own blocks. They belong to the home page's template, not to its content.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$style = '<style>.top{padding:12px;background:#eee}.cols{display:flex;gap:24px;padding:20px}.col{flex:1;background:#fafafa}.feed{padding:16px;border:1px solid #ccc}.side{width:260px;background:#ddd;padding:10px}.legal{padding:40px;background:#222;color:#fff}</style>';
$sidebar = '<div class="side"><h2>Topics</h2><p>Browse all topics</p><p>Every story is filed under one topic, from local walks to seasonal recipes.</p><nav aria-label="Topics"><a href="/">Home</a><a href="/journal/first/">Latest</a></nav></div>';
$note = '<p>Readers keep this journal going.</p>';
$document = static fn(string $title, string $column, string $extra = '', string $head = '', string $beside = ''): string => '<!doctype html><html><head><title>' . $title . '</title>' . $style . $head . '</head><body>'
    . '<header class="top"><p>North Journal of everyday reading</p><a href="#stories">Skip to stories</a></header>' . $extra
    . '<div class="cols"><div class="col"><main id="stories"><div class="feed">' . $column . '</div>' . $beside . '</main></div>' . $sidebar . '</div>'
    . '<footer class="legal"><p>North Journal, 12 Example Street, Exampleton</p></footer></body></html>';
$compile = static function (string $home, string $beside = '', string $articleNote = '', string $firstNote = '') use ($document, $note): array {
    $files = array('index.html' => $document('Home', $home, beside: $beside));
    foreach (array('first' => '<div class="extra"><p>Watch the film</p></div>', 'second' => '<aside class="extra"><p>Second edition</p><ul><li>One</li></ul></aside>', 'third' => '<section class="extra"><h2>Notice</h2></section>') as $slug => $extra) {
        $date = '2026-01-0' . (1 + strlen($slug) % 7);
        $files["journal/{$slug}/index.html"] = $document(ucfirst($slug), '<article><h1>' . ucfirst($slug) . '</h1><time datetime="' . $date . '">' . $date . '</time><div class="body"><p>Body of the ' . $slug . ' story.</p><p>More of the ' . $slug . ' story.</p></div></article>' . $note . $articleNote . ('first' === $slug ? $firstNote : ''), $extra,
            '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"' . ucfirst($slug) . '","datePublished":"' . $date . '"}</script>');
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    $page = array_values(array_filter($plan['pages'], static fn(array $page): bool => !empty($page['entrypoint'])))[0];
    return array($page['canonical_block_markup'], array_column($plan['templates'], 'canonical_block_markup', 'slug')['front-page'] ?? '');
};
$own = '<h2>Welcome</h2><p>Welcome to the front page.</p>';

[$content, $template] = $compile($own . $note);
if (str_contains($content, 'wp:group')) $fail('the home page must hold its own blocks without the layout around them: ' . $content);
foreach (array('>Welcome<', 'Welcome to the front page.') as $text) {
    if (1 !== substr_count($content, $text)) $fail("the home page keeps \"{$text}\"");
    if (str_contains($template, $text)) $fail("\"{$text}\" must not move into the template");
}
if (str_contains($content, 'Readers keep') || 1 !== substr_count($template, 'Readers keep')) $fail('a block every article shows beside its content belongs to the template');
// The boxes render as before, around a slot that adds no element.
$slot = '<!-- wp:post-content {"className":"blocks-engine-frame-content"} /-->';
if (1 !== preg_match('~<main id="stories"[^>]*><!-- wp:group [^>]*"className":"feed".*?--><div class="wp-block-group feed"[^>]*>' . preg_quote($slot, '~') . '<!-- wp:paragraph -->~', $template)) $fail('the template holds the boxes around the content, with the anchor the header links to: ' . $template);

// A block of its own beside the feed box keeps that box in the content.
[$content, $template] = $compile($own . $note, '<p>Written for the front page.</p>');
foreach (array('Written for the front page.', 'Welcome to the front page.', 'Readers keep', 'wp-block-group feed') as $text) {
    if (1 !== substr_count($content, $text) || str_contains($template, $text)) $fail("the home page keeps \"{$text}\" next to its own block");
}
if (1 !== substr_count($template, 'id="stories"')) $fail('the box around both blocks is still the template\'s');

// So does chrome between two of its own blocks: it holds its place there.
[$content, $template] = $compile('<h2>Welcome</h2>' . $note . '<p>Welcome to the front page.</p>');
if (1 !== preg_match('~>Welcome<.*Readers keep.*Welcome to the front page~s', $content) || str_contains($template, 'Readers keep')) $fail('blocks between the page\'s own keep their place');

// Text one article alone shows is not chrome, and a date is its entry's.
[$content, $template] = $compile('<p>Seen in one story.</p>' . $own . $note, firstNote: '<p>Seen in one story.</p>');
if (!str_contains($content, 'Seen in one story.') || str_contains($template, 'Seen in one story.')) $fail('a block of one article is no chrome of the home page');
[$content, $template] = $compile('<p>March 4, 2025</p>' . $own . $note, articleNote: '<p>March 4, 2025</p>');
if (!str_contains($content, 'March 4, 2025') || str_contains($template, 'March 4, 2025')) $fail('the date of a shown entry stays in the content');

// A form a runtime entity binds stays in the page that declares it.
$form = '<form action="/subscribe" method="post"><label for="email">Email</label><input id="email" type="email" name="email" required><button type="submit">Subscribe</button></form>';
[$content, $template] = $compile($own . $note . $form, articleNote: $form);
if (!str_contains($content, 'action="/subscribe"') || str_contains($template, 'action="/subscribe"')) $fail('a bound form must not leave the home page');
if (1 !== substr_count($template, 'id="stories"')) $fail('the boxes above the form are still the template\'s');
echo "front-page-shares-article-layout: ok\n";
