<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

/*
 * A post's sidebar lists the other posts inside a <nav>: picture, title, date.
 * Read as a menu it is a different menu on every post, which leaves the posts
 * without a shared layout. It is a list of posts: one query in the template.
 */
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$posts = array('one' => array('Rivers in spring', '10 Feb 2025', '2025-02-10', '10 February 2025'), 'two' => array('Bridges at night', '9 Feb 2025', '2025-02-09', '9 February 2025'), 'three' => array('Hills in autumn', '8 Feb 2025', '2025-02-08', '8 February 2025'));
$pixel = static fn(string $slug): string => base64_encode("\x89PNG\r\n\x1a\n" . $slug);
$compile = static function (callable $picture, bool $dated = true) use ($posts, $pixel): array {
    $css = '.column{max-width:600px;margin:0 auto}.c2-1{float:left;width:110px;height:110px;margin-right:16px;background-position:center center;background-size:auto,cover;background-repeat:no-repeat}';
    foreach (array_keys($posts) as $slug) $css .= '.c3-' . $slug . '{' . $picture($slug) . '}';
    $files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><body><h1>Home</h1></body></html>'), array('path' => 'site.css', 'content' => $css));
    foreach (array_merge(array_keys($posts), array('shared')) as $slug) $files[] = array('path' => 'media/' . $slug . '.png', 'content_base64' => $pixel($slug), 'mime_type' => 'image/png');
    foreach ($posts as $slug => [$title, , $day, $long]) {
        $items = '';
        foreach ($posts as $other => [$name, $date]) {
            if ($other !== $slug) $items .= '<li class="item"><a class="entry" href="/' . $other . '.html"><div class="c2-1 c3-' . $other . '" role="img"></div><p class="name">' . $name . '</p>' . ($dated ? '<p class="when">' . $date . '</p>' : '') . '</a></li>';
        }
        $files[] = array('path' => $slug . '.html', 'metadata' => array('post_type' => 'post'), 'content' => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"><meta property="article:published_time" content="' . $day . 'T12:00:00Z"></head><body><main><div class="column"><h3>' . $title . '</h3><div class="meta"><span class="details">' . $long . '</span></div><div class="body"><p>First paragraph of ' . $title . ', long enough to be the article text of this page.</p><p>Second paragraph of ' . $title . ', which carries on with the same subject.</p>' . str_repeat('<p>' . $title . ' continues with another long paragraph of article text, so the article outweighs its sidebar.</p>', 6) . '</div></div><div class="side"><nav class="recent"><h4>Recent Posts</h4>' . $items . '</nav></div></main></body></html>');
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $plan['by_source'] = array_column($plan['pages'], null, 'source_path');
    $plan['single'] = array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'];
    return $plan;
};
$own = static fn(string $slug): string => 'background-image:linear-gradient(rgba(0,0,0,0) 0%,rgba(0,0,0,0) 100%),url(/media/' . $slug . '.png)';

$menus = static fn(array $plan): array => array_filter($plan['menus'], static fn(array $menu): bool => 'navigation_entity' === $menu['source_relation']);

$plan = $compile($own);
$assert(array() === $menus($plan), 'Dated entries make no menu.');
$assert(str_contains($plan['single'], 'column') && str_contains($plan['single'], '<!-- wp:post-title'), 'The posts share one layout.');
$assert(1 === substr_count($plan['single'], '<!-- wp:query ') && str_contains($plan['single'], '<!-- wp:post-date '), 'The sidebar is one query of posts.');
$assert(str_contains($plan['single'], '"excludeCurrent":true'), 'The list leaves out the post it is shown on.');
$assert(1 === substr_count($plan['single'], '<!-- wp:post-featured-image {"className":"blocks-engine-listing-background"}'), 'Each entry shows its own picture.');
$assert(1 !== preg_match('/\bc3-(?:one|two|three)\b/', $plan['single']), 'No entry repeats another post\'s picture.');
$tokens = array_column($plan['reference_tokens'], 'token', 'source_path');
foreach (array_keys($posts) as $slug) {
    $page = $plan['by_source'][$slug . '.html'];
    $assert($tokens['media/' . $slug . '.png'] === ($page['metadata']['featured_image']['asset_token'] ?? null), $slug . ' features the picture its card shows.');
    $assert(!str_contains($page['canonical_block_markup'], 'Recent Posts'), $slug . ' leaves the sidebar to the template.');
}

foreach (array(
    'a picture every card shares' => static fn(string $slug): string => 'background-image:url(/media/shared.png)',
    'a picture under a visible gradient' => static fn(string $slug): string => 'background-image:linear-gradient(rgba(0,0,0,.5),rgba(0,0,0,.5)),url(/media/' . $slug . '.png)',
) as $case => $picture) {
    $assert(!str_contains(json_encode(array($compile($picture)['templates'])) ?: '', 'post-featured-image'), $case . ' is not a featured image.');
}
$assert(array() !== $menus($compile($own, false)), 'Links without dates are still a menu.');
fwrite(STDOUT, "post-sidebar-dated-cards: ok\n");
