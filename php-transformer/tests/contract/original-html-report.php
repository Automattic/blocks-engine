<?php
declare(strict_types=1);

/** What the report says about things that stay as the design made them. See docs/original-html-site.md. */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\OriginalHtml\OriginalHtmlSite;

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$rows = static function (array $files, array $options = array()): array {
    return array_values((new OriginalHtmlSite())->compile($files, $options + array('asset_base' => '/a/'))['diagnostics']);
};
$page = static fn(string $body): string => '<!doctype html><html><head><title>x</title></head><body>' . $body . '</body></html>';

// A page its script draws.
foreach (array(
    'an empty root' => array('<div id="root"></div><script type="module" src="https://cdn.example/app.js"></script>', true),
    'words while it loads' => array('<div id="app"><p>Loading…</p><div class="dots"></div></div><noscript>You need to enable JavaScript to run this app on your computer.</noscript><script>draw()</script>', true),
    'no script' => array('<div id="root"></div>', false),
    'only data' => array('<div id="root"></div><script type="application/ld+json">{}</script>', false),
    'a short page' => array('<main><h1>Not found</h1><div class="line"></div></main><script>a()</script>', false),
    'a photo' => array('<div class="bg"></div><img src="https://x.example/a.jpg" alt=""><script>a()</script>', false),
    'a page that goes on' => array('<p>One moment</p><script>location.replace("b.html")</script>', false),
) as $name => list($body, $expected)) {
    $found = $rows(array('index.html' => $page($body)));
    $check($expected === in_array('original_html_page_drawn_by_script', array_column($found, 'code'), true), 'Drawn by its script: ' . $name . ' ' . json_encode($found));
    if ($expected) $check(array('index.html') === $found[0]['source_paths'] && isset($found[0]['advice']), 'It says what to do.');
}

// Articles whose date cannot be read.
$text = '<p>' . str_repeat('There is a good deal to say about how the otters came back to the river. ', 6) . '</p>';
$article = static fn(string $title, string $date): string => $page('<main><article><h1>' . $title . '</h1><p class="date">' . $date . '</p>' . $text . $text . '</article></main>');
$site = static function (array $dates) use ($page, $article): array {
    $list = '';
    $files = array();
    foreach ($dates as $file => $date) {
        $list .= '<article><h2><a href="' . $file . '">' . $file . '</a></h2><p>' . $date . '</p></article>';
        $files[$file] = $article($file, $date);
    }

    return array('index.html' => $page('<main><h1>News</h1><section>' . $list . '</section></main>')) + $files;
};
$posts = array('article' => static fn(array $article): string => $article['slug']);
foreach (array(
    'numbers' => array(array('a.html' => '04/03/2026', 'b.html' => '02/01/2026'), true),
    'numbers with dots, always the day first' => array(array('a.html' => '04.03.2026', 'b.html' => '02.01.2026'), false),
    'numbers and a short year' => array(array('a.html' => '04/03/26', 'b.html' => '02/01/26'), true),
    'no year' => array(array('a.html' => 'March 4', 'b.html' => 'January 12'), true),
    'no year, in Spanish' => array(array('a.html' => '4 de marzo', 'b.html' => '12 de enero'), true),
    'no date' => array(array('a.html' => 'Room 4', 'b.html' => 'Room 12'), false),
    'a readable date' => array(array('a.html' => 'March 4, 2026', 'b.html' => 'January 12, 2026'), false),
) as $name => list($dates, $expected)) {
    $found = array_values(array_filter($rows($site($dates), $posts), static fn(array $row): bool => 'original_html_articles_undated' === $row['code']));
    $check($expected === (1 === count($found)), 'Date not read: ' . $name . ' ' . json_encode($rows($site($dates), $posts)));
    if ($expected) $check(array('a.html', 'b.html') === $found[0]['source_paths'] && str_contains($found[0]['message'], $dates['a.html']) && isset($found[0]['advice']) && str_contains($found[0]['message'], 'numbers') === str_starts_with($name, 'numbers'), 'It names the pages and why: ' . json_encode($found[0]));
}

// Fields that look like a message but are not sent.
$left = static fn(string $markup): array => array_values(array_filter($rows(array('index.html' => $page('<main><h1>x</h1><section>' . $markup . '</section></main>'))), static fn(array $row): bool => in_array($row['reason'] ?? '', array('no_send_button', 'no_form'), true)));
foreach (array(
    'a form whose button only runs a script' => array('<form id="ask"><input type="email" name="e"><textarea name="t"></textarea><button type="button">Send</button></form>', 'no_send_button', 'form#ask'),
    'an input as its button' => array('<form class="a b"><input type="tel" name="t"><input type="button" value="Call me"></form>', 'no_send_button', 'form.a.b'),
    'fields in no form' => array('<div class="ask"><div><label>Mail <input type="email"></label></div><textarea></textarea><button>Send</button></div>', 'no_form', 'div.ask'),
    'a name and room to write' => array('<form><input autocomplete="name"><textarea name="t"></textarea><button type="button">Send</button></form>', 'no_send_button', 'form'),
    'a phone number by what a browser fills in' => array('<div class="call"><input autocomplete="tel"><button>Call me</button></div>', 'no_form', 'div.call'),
    'a word counter in a form' => array('<form><input name="goal"><textarea name="t"></textarea><button type="button">Count</button></form>', null, ''),
    'a word counter in no form' => array('<div><textarea></textarea><button>Count</button></div>', null, ''),
    'a calculator in a form' => array('<form><input type="number" name="a"><button type="button">Add</button></form>', null, ''),
    'a filter in no form' => array('<div><input name="q"><select><option>All</option></select><button>Find</button></div>', null, ''),
    'a form that sends' => array('<form><input type="email" name="e"><button type="button">Back</button><button>Send</button></form>', null, ''),
    'a sign-in in no form' => array('<div><input type="email"><input type="password"><button>Go</button></div>', null, ''),
    'a text to copy' => array('<div><textarea readonly>Words</textarea><button>Copy</button></div>', null, ''),
    'a field of a form elsewhere' => array('<div><form id="f"></form><input type="email" form="f"><button>Ok</button></div>', null, ''),
    'a field without a button' => array('<div><textarea></textarea></div>', null, ''),
    'another service' => array('<form action="https://forms.example/x"><input type="email" name="e"><button type="button">Send</button></form>', null, ''),
) as $name => list($markup, $reason, $selector)) {
    $found = $left($markup);
    $check(null === $reason ? array() === $found : 1 === count($found) && $reason === $found[0]['reason'] && $selector === $found[0]['selector'] && isset($found[0]['advice']), 'Not sent: ' . $name . ' ' . json_encode($found));
}
// A box in a footer that pages share is one line, and two alike on a page are two.
$box = '<div class="news"><input type="email"><button>Join</button></div><div class="news"><input type="email"><button>Join</button></div>';
$files = array();
foreach (array('index.html', 'a.html', 'b.html') as $file) $files[$file] = $page('<main><h1>' . $file . '</h1>' . ('b.html' === $file ? '<section><div class="ask"><input type="tel"><button>Call</button></div><div class="ask"><input type="tel"><button>Call</button></div></section>' : '') . '</main><footer>' . $box . '</footer>');
$found = array_values(array_filter($rows($files), static fn(array $row): bool => 'original_html_fields_without_form' === $row['code']));
$check(array(array('index.html', 'a.html', 'b.html'), array('index.html', 'a.html', 'b.html'), array('b.html'), array('b.html')) === array_column($found, 'source_paths') && str_contains($found[0]['message'], 'index.html, a.html, b.html') && !str_contains($found[2]['message'], 'b.html'), 'One line for a shared box: ' . json_encode($found));
echo "Report contract passed.\n";
