<?php
declare(strict_types=1);

// A term archive that lists its posts in full, inside identical card chrome,
// becomes an inherited query loop whose card renders the post body. Bodies of
// different shapes must not decline the listing (#7652).

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); exit(1); } };

$long = static fn(string $topic): string => 'The ' . $topic . ' notebook gathers what the trail taught us this season: how the light moves across the ridge before noon, where the creek bends past the old mill, and which of the meadows still hold water late into the summer months.';
$posts = array(
    'first-light' => array(
        'title' => 'First light on the ridge',
        'date' => 'Monday, March 2, 2026',
        'iso' => '2026-03-02T07:15:00Z',
        'time' => '7:15 AM',
        'body' => '<p>' . $long('ridge') . '</p><p>We left before dawn.</p>',
    ),
    'creek-crossing' => array(
        'title' => 'Crossing the creek',
        'date' => 'Sunday, March 1, 2026',
        'iso' => '2026-03-01T09:40:00Z',
        'time' => '9:40 AM',
        'body' => '<p>The water was higher than expected.</p><figure><img src="/images/creek.png" alt="The creek in spring" width="640" height="480"><figcaption>The creek in spring.</figcaption></figure><p>' . $long('creek') . '</p><p>We crossed at the shallows.</p><p>Everyone stayed dry.</p>',
    ),
    'meadow-notes' => array(
        'title' => 'Notes from the meadow',
        'date' => 'Saturday, February 28, 2026',
        'iso' => '2026-02-28T16:05:00Z',
        'time' => '4:05 PM',
        'body' => '<div class="note"><p>' . $long('meadow') . '</p></div><blockquote><p>Quiet is a kind of weather.</p></blockquote>',
    ),
);
$bodyTexts = array('We left before dawn.', 'The water was higher than expected.', 'We crossed at the shallows.', 'Everyone stayed dry.', 'Quiet is a kind of weather.', 'The creek in spring.', $long('ridge'), $long('creek'), $long('meadow'));

$header = '<header class="site-header"><nav><a href="/">Trail Notebook</a> <a href="/tag/trail/">Trail</a></nav></header>';
$footer = '<footer class="site-footer"><p>Trail Notebook, a field journal.</p></footer>';
$card = static function (string $slug, array $post): string {
    return '<div class="date-outer"><h2 class="date-header"><span>' . $post['date'] . '</span></h2>'
        . '<div class="post-outer"><div class="post hentry">'
        . '<h3 class="post-title entry-title"><a href="/' . $slug . '/">' . $post['title'] . '</a></h3>'
        . '<div class="post-body entry-content">' . $post['body'] . '</div>'
        . '<div class="post-footer"><div class="post-footer-line post-footer-line-1"><span class="post-author vcard">Posted by <span class="fn">Robin Hale</span></span> <span class="post-timestamp">at ' . $post['time'] . '</span></div>'
        . '<div class="post-footer-line post-footer-line-2"><span class="post-labels">Labels: <a href="/tag/trail/">Trail</a></span></div></div>'
        . '</div></div></div>';
};
$files = array(
    'index.html' => '<html><body>' . $header . '<main><h1>Trail Notebook</h1><p>Welcome.</p></main>' . $footer . '</body></html>',
    'images/creek.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'),
);
$cards = '';
foreach ($posts as $slug => $post) {
    $files[$slug . '/index.html'] = '<html><body>' . $header . '<main><article class="post hentry" itemscope itemtype="https://schema.org/BlogPosting"><h1 class="post-title" itemprop="headline">' . $post['title'] . '</h1><p class="post-date"><time itemprop="datePublished" datetime="' . $post['iso'] . '">' . $post['date'] . '</time></p><div class="post-body entry-content">' . $post['body'] . '</div><p class="post-labels">Labels: <a href="/tag/trail/">Trail</a></p></article></main>' . $footer . '</body></html>';
    $cards .= $card($slug, $post);
}
$files['tag/trail/index.html'] = '<html><body>' . $header . '<main><h1 class="archive-title">Trail</h1><div class="blog-posts">' . $cards . '</div></main>' . $footer . '</body></html>';

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
$plan = (new WordPressSitePlan())->fromCompilerResult($result);
$assert(1 === count($plan['taxonomy_entities'] ?? array()), 'reciprocal labels prove one term', array_column($plan['pages'], 'post_type', 'source_path'));
$writes = array_column($plan['writes'], null, 'target_path');
$archive = array_values(array_filter(array_keys($writes), static fn(string $path): bool => (bool) preg_match('~^templates/(?:tag|category)-trail\.html$~', $path)));
$assert(1 === count($archive), 'the label archive has a term template', array_keys($writes));
$template = (string) ($writes[$archive[0]]['payload']['data'] ?? '');
$assert(str_contains($template, '<!-- wp:query '), 'the archive template is a query loop', $template);
$assert(str_contains($template, '<!-- wp:post-content'), 'the archive card renders post content', $template);
$assert(str_contains($template, 'blocks-engine-listing-bound-meta'), 'the per-card timestamp literal still binds as a field', $template);
foreach ($bodyTexts as $text) $assert(!str_contains($template, $text), 'no body text is copied into the archive template: ' . $text);
$declined = array_values(array_filter(array_merge($plan['diagnostics'] ?? array(), $plan['findings'] ?? array()), static fn(array $d): bool => 'wordpress_site_plan_listing_query_declined' === ($d['code'] ?? null)));
$assert(array() === $declined, 'no listing query is declined', $declined);
$lost = array_values(array_filter($plan['diagnostics'] ?? array(), static fn(array $d): bool => 'wordpress_site_plan_content_lost' === ($d['code'] ?? null)));
$assert(array() === $lost, 'the card chrome around the body is kept', $lost);
WordPressSitePlan::assertValid($plan);

fwrite(STDOUT, "full-post listing query loop tests: passed\n");
