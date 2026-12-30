<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Repeat performances print the same venue and article: only the time and the
// links to the neighbouring dates differ. Each post must read in source order,
// and the pager must never stand for the article.
$days = array(5, 6, 7, 8);
$title = static fn(int $day): string => 'Show Night - Nov ' . $day . ' @ 7 PM';
$files = array('index.html' => '<h1>Theatre</h1><p>Welcome.</p><a href="/events/">Events</a>', 'events/index.html' => '<h1>Events</h1>');
foreach ($days as $i => $day) {
    // One date's own page spells its title differently from the links to it.
    $own = 5 === $day ? 'Show Night - Nov 5 @ 7pm' : $title($day);
    $pager = '';
    foreach (array('Previous' => $days[$i - 1] ?? null, 'Next' => $days[$i + 1] ?? null) as $label => $peer) {
        if (null !== $peer) $pager .= '<a class="pager-link" href="/events/night-' . $peer . '"><div><p>' . $label . ' night</p><p>November ' . $peer . '</p><h2>' . $title($peer) . '</h2></div></a>';
    }
    $date = '2026-11-0' . $day;
    $files['events/index.html'] .= '<article><h2><a href="/events/night-' . $day . '">' . $own . '</a></h2><time datetime="' . $date . '">November ' . $day . ', 2026</time></article>';
    $files['events/night-' . $day . '/index.html'] = '<!doctype html><html><head><title>' . $own . '</title><script type="application/ld+json">{"@type":"BlogPosting","headline":"' . $own . '","datePublished":"' . $date . '"}</script></head><body><main><article class="event"><div class="meta"><h1>' . $own . '</h1><ul class="when"><li><time datetime="' . $date . '">November ' . $day . ', 2026</time></li><li class="time"><span>Doors for night ' . $day . '</span></li></ul><ul class="where"><li>Festival Hall</li><li>Main Street</li></ul><ul class="calendar"><li><a href="https://calendar.example.test/?night=' . $day . '">Add to calendar</a></li></ul></div><div class="content"><h2>About the show</h2><p>A story of kindness told by twelve actors.</p></div></article><section class="pager">' . $pager . '</section></main></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$failures = array();
$checked = 0;
foreach ($plan['pages'] as $page) {
    if ('post' !== ($page['post_type'] ?? null)) continue;
    ++$checked;
    $body = $page['canonical_block_markup'];
    $rendered = preg_replace_callback('/<!-- wp:post-content(?:\s+\{.*?\})?\s*\/-->/', static fn(): string => $body, $templates[$page['route_template'] ?? 'single'] ?? '');
    $day = (int) substr($page['slug'], -1);
    $last = -1;
    foreach (array('Doors for night', 'Festival Hall', 'Add to calendar', 'About the show', 'A story of kindness', $day === 5 ? 'Next night' : 'Previous night') as $text) {
        $at = strpos($rendered, $text);
        if (false === $at || $at < $last) $failures[] = $page['slug'] . ': "' . $text . '" is missing or out of source order';
        $last = max($last, (int) $at);
    }
    if (!str_contains($body, 'A story of kindness')) $failures[] = $page['slug'] . ': the article is not the post content';
}
if (count($days) !== $checked) $failures[] = 'expected every performance to import as a post, got ' . $checked;
if (array() !== $failures) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo "post pager article order: passed\n";
