<?php
declare(strict_types=1);

/** Which pages of a site are articles, and what WordPress is told about each page. See docs/original-html-site.md. */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\OriginalHtml\OriginalHtmlSite;

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$text = static fn(string $about): string => str_repeat('<p>We walked along the river with ' . $about . ' for most of the morning and came home with wet boots, two apples and a long story about a heron.</p>', 5);
$html = static fn(string $title, string $main, string $head = '', string $lang = 'en'): string => '<!doctype html><html lang="' . $lang . '"><head><title>' . $title . ' | Low Meadow</title>' . $head . '</head><body><header><nav><a href="/index.html">Home</a></nav></header><main>' . $main . '</main></body></html>';
/** A site whose home page lists pages with their dates, and those pages. */
$site = static function (string $heading, array $rows, callable $page, string $suffix = '.html') use ($html): array {
    $list = '';
    $files = array();
    foreach ($rows as $name => [$title, $date]) {
        $list .= '<li><a href="/' . $name . $suffix . '"><h3>' . $title . '</h3></a><span>' . $date . '</span></li>';
        $files[$name . $suffix] = $html($title, $page($title, $date));
    }

    return array('index.html' => $html('Home', '<h1>Hello</h1><section><h2>' . $heading . '</h2><ul>' . $list . '</ul></section>')) + $files;
};
$compile = static fn(array $files, ?callable $article = null): array => (new OriginalHtmlSite())->compile(array_diff_key($files, array('feed.xml' => 1, 'atom.xml' => 1)), array('asset_base' => '/assets/', 'feeds' => array_intersect_key($files, array('feed.xml' => 1, 'atom.xml' => 1)), 'article' => $article ?? static fn(array $found): string => $found['slug']));
$articles = static function (array $files) use ($compile): array {
    $pages = array_filter($compile($files)['pages'], static fn(array $page): bool => null !== $page['article']);

    return array_column($pages, 'article', 'source_path');
};
$reasons = static fn(array $files): array => array_column(array_filter($compile($files)['diagnostics'], static fn(array $row): bool => 'original_html_article_unclear' === $row['code']), 'reason', 'source_path');
$two = static fn(string $a, string $b): array => array('otters' => array('Otters at dusk', $a), 'bridge' => array('The old bridge', $b));
$dated = static fn(string $title, string $date): string => '<article><p>' . $date . '</p><h1>' . $title . '</h1>' . $text('the dog') . '</article>';

// A dated text in a list that gives the same dates, newest first. What the site calls the list does not matter.
$found = $articles($site('Lately', $two('4 March 2026', '11 February 2026'), $dated));
$check(array('bridge.html', 'otters.html') === array_keys($found) && '2026-03-04' === $found['otters.html']['date'], 'Two dated texts in a list are articles: ' . json_encode($found));
$check(2 === count($articles($site('Récemment', $two('4 mars 2026', '11 février 2026'), $dated))) && 2 === count($articles($site('Zuletzt', $two('04.03.2026', '11. Februar 2026'), $dated))), 'So they are in other languages.');
$check(array() === $articles(array_diff_key($site('Journal', $two('4 March 2026', '11 February 2026'), $dated), array('bridge.html' => ''))), 'One dated text alone is not clear, also in a journal.');
$check(array_keys($compile($site('Journal', $two('4 March 2026', '11 February 2026'), $dated))['pages'][0]) === array_keys($compile($site('Trips', $two('1', '2'), $dated))['pages'][0]), 'Every page has the same fields.');
$time = static fn(string $title, string $date): string => '<p><time datetime="' . date('Y-m-d', (int) strtotime($date)) . '">' . $date . '</time></p><h1>' . $title . '</h1>' . $text('a lamp');
$check(2 === count($articles($site('Lately', $two('4 March 2026', '11 February 2026'), $time))), 'A date marked as one will do for a text without an article element.');
$files = $site('Lately', $two('4 March 2026', '11 February 2026'), $dated) + array('tags.html' => $html('Subjects', '<h1>Subjects</h1>'));
$files['index.html'] = preg_replace('~<li><a (.*?)</a>(.*?)</li>~', '<li><a $1</a><div>$2 <a href="/tags.html">Wet</a></div></li>', $files['index.html']);
$check(2 === count($articles($files)), 'An entry of the list may link to its subjects too.');

// The report names what its place in a list made an article, and what to do about it or about one that is not clear.
$advice = static fn(array $files): array => array_column(array_filter($compile($files)['diagnostics'], static fn(array $row): bool => isset($row['advice'])), null, 'code');
$files = $site('Lately', $two('4 March 2026', '11 February 2026'), $dated);
$seen = $advice($files)['original_html_articles_by_structure'] ?? array();
$check(array('bridge.html', 'otters.html') === ($seen['source_paths'] ?? null), 'Found by structure: ' . json_encode($seen));
$event = array_merge($files, array('otters.html' => str_replace('</article>', '</article><script type="application/ld+json">{"@type":"Event"}</script>', $files['otters.html'])));
$check(!isset($articles($event)['otters.html']), 'What the advice says works: it is no article then.');
$priced = $site('Lately', $two('4 March 2026', '11 February 2026'), static fn(string $title, string $date): string => $dated($title, $date) . '<span>$45</span>');
$check(array() === $articles($priced) && str_contains($advice($priced)['original_html_article_unclear']['advice'] ?? '', 'BlogPosting'), 'Not clear: ' . json_encode($advice($priced)));
$priced['otters.html'] = str_replace('</article>', '</article><script type="application/ld+json">{"@type":"BlogPosting","datePublished":"2026-03-04"}</script>', $priced['otters.html']);
$check(array('otters.html') === array_keys($articles($priced)), 'What the advice says works: it is an article then.');
$short = $site('Lately', $two('4 March 2026', '11 February 2026'), static fn(string $title, string $date): string => '<article><p>' . $date . '</p><h1>' . $title . '</h1><p>Closed.</p></article>');
$check(array() === array_filter($advice($short), static fn(array $row): bool => str_contains($row['advice'], 'BlogPosting')), 'Structured data is not advised where it would not help.');

// The design's lists stay as it wrote them, and the report says where they are.
$files = $site('Lately', $two('4 March 2026', '11 February 2026'), $dated);
$files['otters.html'] = str_replace('</article>', '</article><aside><a href="bridge.html">The old bridge</a></aside>', $files['otters.html']);
$lists = array_values(array_filter($compile($files)['diagnostics'], static fn(array $row): bool => 'original_html_article_lists_fixed' === $row['code']));
$check(1 === count($lists) && array('index.html', 'otters.html') === $lists[0]['source_paths'] && str_ends_with($lists[0]['message'], 'They are on: index.html (2), the pages of the articles themselves.'), 'The report says where the lists are: ' . json_encode($lists));

// Things that stand in lists with dates and are not articles, or not clearly.
$as = static fn(string $top, string $end = ''): callable => static fn(string $title, string $date): string => '<article>' . str_replace('DATE', $date, $top) . '<h1>' . $title . '</h1>' . $text('a guide') . $end . '</article>';
$not = array(
    'trips that say what the date is' => array($as('<p>Departs DATE</p>'), ''),
    'the same label beside every date' => array($as('<p><b>Departs</b> <span>DATE</span></p>'), 'the same words'),
    'shows with a time' => array($as('<p>DATE</p><p>19:30</p>'), 'time of day'),
    'products' => array($as('<p>DATE</p><span>$45</span>'), 'a price'),
    'rooms to book' => array($as('<p>DATE</p>', '<form><input name="name"><input name="email"><input name="nights"><button>Book</button></form>'), 'a form'),
    'runs from one day to another' => array($as('<p><span>DATE</span> <span>28 December 2026</span></p>'), 'several dates'),
    'projects with nothing that marks a text' => array(static fn(string $title, string $date): string => '<p>' . $date . '</p><h1>' . $title . '</h1>' . $text('the client'), 'marked as'),
    'notices' => array(static fn(string $title, string $date): string => '<article><p>' . $date . '</p><h1>' . $title . '</h1><p>We are closed today.</p></article>', 'little text'),
);
foreach ($not as $what => [$page, $reason]) {
    $files = $site('News', $two('4 March 2026', '11 February 2026'), $page);
    $check(array() === $articles($files), 'Not articles: ' . $what . '.');
    $check('' === $reason || str_contains($reasons($files)['otters.html'] ?? '', $reason), 'The report says why: ' . $what . ': ' . json_encode($reasons($files)));
}
$check(str_contains($reasons($site('News', $two('11 February 2026', '4 March 2026'), $dated))['otters.html'] ?? '', 'newest'), 'What is still to come stands with the nearest first.');
$news = $html('News', '<h1>News</h1><article><h2>Gate</h2><p>4 March 2026</p>' . $text('a gate') . '</article><article><h2>Fence</h2><p>4 March 2026</p>' . $text('a fence') . '</article>');
$check(array() === $articles(array('news.html' => $news) + $site('News', $two('4 March 2026', '11 February 2026'), $not['notices'][0])), 'A page with the news in full is not an article.');

// Structured data says so itself, or says it is something else.
$data = static fn(array $row): string => '<script type="application/ld+json">' . json_encode(array('@context' => 'https://schema.org') + $row) . '</script>';
$home = $html('Home', '<h1>Hello</h1><a href="one.html">One</a>');
$one = static fn(array $row): array => array('index.html' => $home, 'one.html' => $html('One', '<h1>One</h1>' . $text('a friend'), $data($row)));
$found = $articles($one(array('@graph' => array(array('@type' => 'WebSite'), array('@type' => 'BlogPosting', 'datePublished' => '2026-03-04T23:30:00-05:00', 'author' => array('@type' => 'Person', 'name' => 'Sam Reed'), 'articleSection' => 'Walks', 'keywords' => 'river, birds')))));
$check(array('date' => '2026-03-05T04:30:00Z', 'author' => 'Sam Reed', 'categories' => array('Walks'), 'tags' => array('river', 'birds')) === ($found['one.html'] ?? null), 'Structured data gives the date, author, category and tags: ' . json_encode($found));
$check(array() === $articles($one(array('@type' => 'Event', 'startDate' => '2026-03-04'))) && array() === $articles($one(array('@type' => 'Article'))), 'An event is none, and neither is what only a mark for any page calls an article, with no date and in no list.');

// What its author clearly marks is one, however short and without a date, and the host learns the order of the list.
$trips = static function (string $head, string $more = '') use ($html): array {
    $files = array('index.html' => $html('Home', '<h1>Hello</h1><a href="otters.html"><h3>Otters</h3></a><a href="bridge.html"><h3>Bridge</h3></a><a href="kites.html"><h3>Kites</h3></a>'));
    foreach (array('otters', 'bridge', 'kites') as $name) $files[$name . '.html'] = $html($name, '<h1>' . $name . '</h1><article><p>Wet boots on <time datetime="2026-05-06">6 May</time>.</p></article>' . $more, $head);

    return $files;
};
$order = array();
$made = $compile($trips($data(array('@type' => 'BlogPosting'))), static function (array $found) use (&$order): string {
    $order[$found['slug']] = $found['order'];

    return $found['slug'];
});
$check(array(null, null, null) === array_column(array_filter(array_column($made['pages'], 'article')), 'date'), 'Three marked pages are articles, and a day in their text is not that of their publication.');
$check(array('bridge' => 1, 'kites' => 0, 'otters' => 2) === $order, 'The host learns the order of the list: ' . json_encode($order));
foreach (array('og:type' => '<meta property="og:type" content="article">', 'Article' => $data(array('@type' => 'Article'))) as $what => $head) $check(array() === $articles($trips($head)), 'A short page is none for having ' . $what . ', which tools write on every page.');
$check(array() === $articles($trips($data(array('@type' => 'BlogPosting')), '<article><h2>A</h2>' . $text('a') . '</article><article><h2>B</h2>' . $text('b') . '</article>')), 'Several on one page are none, also when it is marked.');
$check('2026-03-04' === ($articles(array('index.html' => $home, 'one.html' => $html('One', '<h1>One</h1><p>4 March 2026</p>' . $text('a friend'), $data(array('@type' => 'BlogPosting')))))['one.html']['date'] ?? null), 'A marked page with enough text keeps the date below its title.');

$found = $articles(array('index.html' => $home, 'one.html' => $html('One', '<p><time itemprop="datePublished" datetime="2026-03-04">4 March</time> <time datetime="2026-06-09">9 June</time></p><h1>One</h1><div>It cost $45</div>' . $text('a friend'), '<meta property="og:type" content="article">')));
$check('2026-03-04' === ($found['one.html']['date'] ?? null), 'The day of publication counts, not that of a change, and what says it is an article may name a price: ' . json_encode($found));
$lead = $site('Arts', $two('4 March 2026', '11 February 2026'), static fn(string $title, string $date): string => '<section><h1>Arts</h1></section><section><h2>' . $title . '</h2><p><time>' . $date . '</time></p>' . $text('a painter') . '</section>');
$check(array() === $articles($lead), 'A section of a magazine is not the article it opens with.');

// A feed names the articles, at the address the site had.
$rss = static fn(string $items, string $more = ''): string => '<?xml version="1.0"?><rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/" ' . $more . '><channel><title>Low Meadow</title><link>https://example.com/farm/</link>' . $items . '</channel></rss>';
$plain = static fn(string $title, string $date): string => '<h1>' . $title . '</h1>' . $text('a kite');
$files = $site('Lately', array('posts/otters' => array('Otters', ''), 'posts/bridge' => array('Bridge', ''), 'posts/map' => array('Map', '')), $plain);
$found = $articles($files + array('feed.xml' => $rss('<item><link>https://example.com/farm/posts/otters.html?from=feed</link><pubDate>Wed, 04 Mar 2026 23:30:00 -0500</pubDate><dc:creator>Sam Reed</dc:creator><category>Walks</category></item><item><link>https://example.com/farm/</link></item><item><link>https://example.org/farm/posts/map.html</link></item>')));
$check(array('posts/otters.html' => array('date' => '2026-03-05T04:30:00Z', 'author' => 'Sam Reed', 'categories' => array('Walks'), 'tags' => array())) === $found, 'A feed gives the article, its date, author and category: ' . json_encode($found));
$found = $articles($files + array('atom.xml' => '<feed xmlns="http://www.w3.org/2005/Atom"><link rel="self" href="https://example.com/atom.xml"/><link href="https://example.com/"/><entry><link href="https://example.com/posts/bridge.html"/><published>2026-02-11T09:00:00Z</published><author><name>Kim Ode</name></author><category term="walks" label="Walks"/></entry></feed>'));
$check(array('posts/bridge.html' => array('date' => '2026-02-11T09:00:00Z', 'author' => 'Kim Ode', 'categories' => array('Walks'), 'tags' => array())) === $found, 'So does an Atom feed: ' . json_encode($found));
$found = $articles(array('index.html' => str_replace('Otters', 'Low Meadow', $files['posts/otters.html']), 'feed.xml' => $rss('<item><link>https://example.com/farm/</link><pubDate>Thu, 05 Mar 2026 10:00:00 +0000</pubDate></item>')) + $files);
$check(array() === $found, 'The home page is no article, also when a feed lists it: ' . json_encode($found));
$item = '<item><link>https://example.com/farm/posts/otters.html</link></item>';
foreach (array('a shop' => $rss($item . '<item xmlns:g="http://base.google.com/ns/1.0"><g:price>45 USD</g:price></item>'), 'a broken one' => $rss($item) . '<', 'a sitemap' => '<urlset><url><loc>https://example.com/farm/posts/otters.html</loc></url></urlset>', 'one with its own entities' => '<!DOCTYPE rss [<!ENTITY a "b">]>' . $rss($item)) as $what => $feed) $check(array() === $articles($files + array('feed.xml' => $feed)), 'No articles from the feed of ' . $what . '.');
$check(array() === $articles($files), 'The name of a folder says nothing.');
$files = $site('Journal', $two('4 March 2026', '11 February 2026'), $dated) + array('otters/map.html' => $html('Map', '<h1>Map</h1>'));
$check(array('bridge.html') === array_keys($articles($files)), 'A page with pages below it stays a page.');

// Categories: a label beside the date, or the buttons the list is filtered by.
$rows = array('otters' => array('Otters at dusk', '4 March 2026'), 'bridge' => array('The old bridge', '11 February 2026'), 'kites' => array('Kites', '2 January 2026'));
$beside = static fn(array $labels): array => array_column($articles($site('Journal', $rows, static fn(string $title, string $date): string => '<article><div><b>' . $labels[$title[0]] . '</b><span>' . $date . '</span></div><h1>' . $title . '</h1>' . $text('a map') . '</article>')), 'categories');
$check(array(array('Walks'), array('Walks'), array('Birds')) === $beside(array('T' => 'Walks', 'K' => 'Walks', 'O' => 'Birds')), 'Labels beside the dates that group the articles are categories.');
$check(array(array(), array(), array()) === $beside(array('T' => 'Sam Reed', 'K' => 'Kim Ode', 'O' => 'Lou May')), 'Labels that group nothing are none.');
$check(array(array(), array(), array()) === $beside(array('T' => 'By Sam Reed', 'K' => 'By Sam Reed', 'O' => 'By Kim')), 'Neither are the names of writers.');
$files = $site('Journal', $two('4 March 2026', '11 February 2026'), $dated);
$files['index.html'] = str_replace(array('<ul>', '<li><a href="/otters', '<li><a href="/bridge'), array('<button value="wet">By water</button><button value="dry">On land</button><ul>', '<li data-kind="wet"><a href="/otters', '<li data-kind="dry"><a href="/bridge'), $files['index.html']);
$found = $articles($files);
$check(array('By water') === $found['otters.html']['categories'] && array('On land') === $found['bridge.html']['categories'], 'The buttons of a list name its categories.');

// The host decides the address; links, also those in scripts, follow.
$files = $site('Journal', $two('4 March 2026', '11 February 2026'), $dated) + array('site.js' => 'const next = "otters.html";');
$made = $compile($files, static fn(array $found): ?string => 'bridge' === $found['slug'] ? null : str_replace('-', '/', (string) $found['date']) . '/' . $found['slug']);
$pages = array_column($made['pages'], null, 'source_path');
$check('2026/03/04/otters' === $pages['otters.html']['path'] && 'otters' === $pages['otters.html']['slug'] && str_contains($pages['index.html']['content'], 'href="/2026/03/04/otters/"') && 'const next = "/2026/03/04/otters/";' === $made['files']['site.js'], 'Every link goes to the address the host gave.');
$check(null === $pages['bridge.html']['article'] && 'bridge' === $pages['bridge.html']['path'], 'The host can keep a page a page.');
$files = $site('Lately', array('a/otters' => array('Otters', '4 March 2026'), 'b/otters' => array('Otters again', '3 March 2026'), 'a/bridge' => array('Bridge', '2 March 2026'), 'b/kites' => array('Kites', '1 March 2026')), $dated) + array('kites.html' => $html('Kites', '<h1>Kites</h1>'));
$paths = array_column($compile($files)['pages'], 'path', 'source_path');
$check('otters' === $paths['a/otters.html'] && 'otters-2' === $paths['b/otters.html'] && 'kites' === $paths['kites.html'] && 'kites-2' === $paths['b/kites.html'], 'Two pages never share an address: ' . json_encode($paths));
$files = $site('Journal', $two('4 March 2026', '11 February 2026'), $dated);
$same = (new OriginalHtmlSite())->compile($files, array('asset_base' => '/assets/'));
$check(array() === array_filter(array_column($same['pages'], 'article')) && 'otters' === array_column($same['pages'], null, 'source_path')['otters.html']['path'], 'A host that does not ask gets pages only.');

// Names without the site's, descriptions, icons, and what photos show.
$names = static function (string $home, array $titles): array {
    $files = array('index.html' => '<title>' . $home . '</title><h1>Hi</h1>');
    foreach ($titles as $number => $title) $files['p' . $number . '.html'] = '<title>' . $title . '</title><h1>Hi</h1>';

    return array_slice(array_column((new OriginalHtmlSite())->compile($files, array('asset_base' => '/a/'))['pages'], 'name'), 1);
};
$check(array('About us', 'A key for No. 7', 'Rye, oat and spelt') === $names('Notes · No. 7', array('About us · No. 7', 'A key for No. 7 · No. 7', 'Rye, oat and spelt · No. 7')), 'The site\'s name is taken off once.');
$check(array('About', 'Rooms at the Mill, Bath') === $names('The Mill, a small hotel in Bath', array('About: The Mill', 'Rooms at the Mill, Bath')), 'A place at the end of a title is no site\'s name.');
$check(array('Team', 'Prices') === $names('Welcome', array('Team — Low Meadow', 'Prices — Low Meadow')), 'A home page need not give the name.');
$check(array('Kites', 'Visit') === $names('Low Meadow | Farm', array('Low Meadow | Kites', 'Visit | Low Meadow, Kent')), 'The name may stand first or go on.');
$check(array('', 'A walk – part two') === $names('Low Meadow', array('Low Meadow', 'A walk – part two')), 'A title that is only the site\'s name gives none, and other dashes stay.');
$made = $compile(array(
    'index.html' => '<head><title>Mill</title><meta name="description" content="Bread &amp; cake"><link rel="shortcut icon" href="i/a.png"><link rel="mask-icon" href="i/b.svg"><link rel="apple-touch-icon" href="i/c.png"><link rel="icon" href="https://example.com/x.png"></head><body><img src="i/loaf.jpg" alt="A loaf"><img src="i/two.jpg" alt="One"></body>',
    'about.html' => '<body><img src="i/loaf.jpg" alt=""><img src="/i/loaf.jpg" alt="A  loaf"><img src="i/two.jpg" alt="Another"></body>',
    'i/a.png' => null, 'i/b.svg' => null, 'i/c.png' => null, 'i/loaf.jpg' => null, 'i/two.jpg' => null,
));
$check('Bread & cake' === $made['pages'][0]['description'] && '' === $made['pages'][1]['description'], 'Each page has its own description.');
$check(array('i/a.png', 'i/c.png') === $made['icons'], 'The site\'s own icons are named.');
$check(array('i/loaf.jpg' => 'A loaf') === $made['photo_alts'], 'A photo described in one way only has that description.');

echo "Original HTML articles contract passed.\n";
