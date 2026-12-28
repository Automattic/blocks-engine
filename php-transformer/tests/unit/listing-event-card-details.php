<?php
declare(strict_types=1);

// An event card repeats its post's time row beside the post's summary. That
// row must not become the slot that prints the whole post inside the card.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = array();
foreach (array('list rows' => array('ul', 'li'), 'paragraph rows' => array('div', 'p')) as $variant => [$box, $row]) {
    $files = array('index.html' => '<title>Home</title><main><h1>Home</h1><p><a href="/events/">Events</a></p></main>');
    $cards = '';
    foreach (array('14' => 'Saturday', '13' => 'Friday', '12' => 'Thursday') as $day => $weekday) {
        $title = 'The show, ' . $weekday;
        $details = "<$box class=\"meta\"><$row><time class=\"event-date\" datetime=\"2026-11-$day\">$weekday, November $day, 2026</time></$row><$row><span>$day:00 to $day:30</span></$row><$row>Festival Hall</$row></$box>";
        $cards .= "<article class=\"event\"><h2><a href=\"/events/nov-$day/\">$title</a></h2>$details<div><p>The true story of $title.</p></div></article>";
        $files["events/nov-$day/index.html"] = "<head><title>$title</title><meta property=\"og:type\" content=\"article\"><meta property=\"article:published_time\" content=\"2026-11-{$day}T00:00:00Z\"><meta name=\"description\" content=\"The true story of $title.\"></head>"
            . "<main><article><h1>$title</h1>$details<p>" . str_repeat("A small cast tells it with music on $weekday. ", 8) . '</p></article></main>';
    }
    $files['events/index.html'] = "<title>Events</title><main><div class=\"list\">$cards</div></main>";
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $pages = array_column($result['source_reports']['wordpress_site_plan']['pages'], null, 'source_path');
    $markup = $pages['events/index.html']['canonical_block_markup'];
    // A looped card prints the time its own post keeps.
    $bound = str_contains($markup, '"key":"blocks_engine_listing_labels_');
    if (str_contains($markup, 'wp:post-content')) $failures[] = $variant . ': a card prints its whole post';
    foreach (array('14' => '14:00 to 14:30', '13' => '13:00 to 13:30', '12' => '12:00 to 12:30') as $day => $time) {
        $kept = $bound ? implode("\n", $pages["events/nov-$day/index.html"]['metadata']['post_meta'] ?? array()) : $markup;
        if (!str_contains($kept, $time)) $failures[] = $variant . ': a card lost its time ' . $time;
    }
}
if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));
echo "listing event card details ok\n";
