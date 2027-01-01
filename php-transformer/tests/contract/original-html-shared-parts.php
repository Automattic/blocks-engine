<?php
declare(strict_types=1);

/** Headers, footers and menus that pages share, each page with its own marks. See docs/original-html-site.md. */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\OriginalHtml\OriginalHtmlSite;

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$compile = static function (array $tops, array $options = array()): array {
    $files = array();
    foreach ($tops as $file => $top) $files[$file] = '<!doctype html><html><head><title>' . $file . '</title></head><body>' . (is_array($top) ? $top[0] : $top) . '<main><h1>' . $file . '</h1></main>' . (is_array($top) ? $top[1] : '') . '</body></html>';

    return (new OriginalHtmlSite())->compile($files, $options + array('asset_base' => '/a/'));
};

/** What the host prints for a page: the shared part with the page's own attributes put back. */
$shown = static function (array $site, string $file): string {
    $page = array_column($site['pages'], null, 'source_path')[$file];
    $html = '';
    preg_match_all('/<!-- wp:template-part (\{.*?\}) \/-->/', $page['content'], $used);
    foreach ($used[1] as $json) {
        $slug = json_decode($json, true)['slug'];
        $part = (string) preg_replace('~<!-- /?wp:.*?-->\n?~s', '', array_column($site['template_parts'], 'content', 'slug')[$slug]);
        $part = (string) preg_replace(array('~<p class="wp-block-paragraph is-inline-text">(.*?)</p>~s', '~ class="wp-block-(?:group|list|paragraph|heading)"~', '~class="wp-block-(?:group|list|paragraph|heading) ~'), array('$1', '', 'class="'), $part);
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $part);
        $tags = iterator_to_array((new DOMXPath($document))->query('//body//*'), false);
        $links = array();
        for ($at = count($tags) - 1, $link = ''; $at >= 0; --$at) $links[$at] = $link = 'a' === $tags[$at]->nodeName && $tags[$at]->hasAttribute('href') ? $tags[$at]->getAttribute('href') : $link;
        // The part's own tag is known without its links.
        if (isset($tags[0]) && 'a' !== $tags[0]->nodeName) $links[0] = '';
        $seen = array();
        foreach ($tags as $at => $tag) {
            $nth = $seen[$tag->nodeName . '|' . $links[$at]] = ($seen[$tag->nodeName . '|' . $links[$at]] ?? -1) + 1;
            foreach ($page['frame']['part_attributes'] as $row) {
                if (array($slug, $tag->nodeName, $links[$at], $nth) !== array($row['slug'], $row['tag'], $row['link'], $row['nth'])) continue;
                foreach ($row['set'] as $name => list($from, $to)) {
                    if (($tag->hasAttribute($name) ? $tag->getAttribute($name) : null) !== $from) throw new RuntimeException('The part does not have what the row says: ' . $name);
                    null === $to ? $tag->removeAttribute($name) : $tag->setAttribute($name, $to);
                }
            }
        }
        foreach ($document->getElementsByTagName('body')->item(0)->childNodes as $node) $html .= $document->saveHTML($node);
    }

    return $html;
};
/** The same tree, whatever the order and the line ends. */
$same = static function (string $html): string {
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $read = static function (DOMNode $node) use (&$read): string {
        if (!$node instanceof DOMElement) return trim((string) $node->nodeValue);
        $attributes = array();
        foreach ($node->attributes as $attribute) $attributes[] = $attribute->name . '=' . $attribute->value;
        sort($attributes);

        return '<' . $node->nodeName . ' ' . implode(' ', $attributes) . '>' . implode('', array_map($read, iterator_to_array($node->childNodes, false))) . '</>';
    };

    return $read($document->getElementsByTagName('body')->item(0));
};
$addresses = array('"index.html' => '"/', '"about.html' => '"/about/', '"work.html' => '"/work/', '"work-one.html' => '"/work-one/');
$menu = static function (string $current, string $mark, string $header = '') : string {
    $item = static fn(string $file, string $name): string => strtr($mark, array('FILE' => $file, 'NAME' => $name, '[[' => $file === $current ? '' : '<!--', ']]' => $file === $current ? '' : '-->'));
    $items = implode('', array_map($item, array('index.html', 'about.html', 'work.html'), array('Home', 'About', 'Work')));

    return '<header' . $header . '><a class="logo" href="index.html">Mill</a><nav><ul>' . (string) preg_replace('/<!--.*?-->/', '', $items) . '</ul></nav></header>';
};
$pages = array('index.html', 'about.html', 'work.html');

foreach (array(
    'a class on the link' => '<li><a class="link[[ active]]" href="FILE">NAME</a></li>',
    'a class only the current link has' => '<li><a[[ class="here"]] href="FILE">NAME</a></li>',
    'a class on the item' => '<li[[ class="now"]]><a href="FILE">NAME</a></li>',
    'class and aria-current together' => '<li class="item[[ on]]"><a class="link[[ on]]"[[ aria-current="page"]] href="FILE">NAME</a></li>',
    'aria-current alone' => '<li><a[[ aria-current="page"]] href="FILE">NAME</a></li>',
    'the same address twice' => '<li[[ class="now"]]><a class="text[[ x]]" href="FILE">NAME</a><a class="icon[[ y]]" href="FILE">NAME</a></li>',
    'another value' => '<li><a href="FILE" class=\'[[a "b" &amp; ]]c\' aria-label="NAME[[, this page]]">NAME</a></li>',
) as $name => $mark) {
    $tops = array();
    foreach ($pages as $page) $tops[$page] = $menu($page, $mark);
    $tops['plain.html'] = $menu('', $mark);
    $site = $compile($tops);
    $check(array('header') === array_column($site['template_parts'], 'slug'), $name . ': all pages share one header: ' . implode(', ', array_column($site['template_parts'], 'slug')));
    foreach ($tops as $file => $top) $check($same(strtr($top, $addresses)) === $same($shown($site, $file)), $name . ': ' . $file . ' shows its own marks: ' . $shown($site, $file));
    $check(array() === array_column($site['pages'], null, 'source_path')['plain.html']['frame']['part_attributes'], $name . ': the shared header has no mark.');
    $check(array() === $site['diagnostics'], $name . ': nothing to report.');
}

// Whatever most pages have is what the shared one has. A menu's marks are not counted by pages: many articles may mark one link.
$mark = '<li><a class="link[[ active]]" href="FILE">NAME</a></li>';
$site = $compile(array('index.html' => $menu('index.html', $mark, ' class="top over"'), 'about.html' => $menu('about.html', $mark, ' class="top"'), 'work.html' => $menu('work.html', $mark, ' class="top"'), 'work-one.html' => $menu('work.html', $mark, ' class="top"'), 'work-two.html' => $menu('work.html', $mark, ' class="top"')));
$check(array('header') === array_column($site['template_parts'], 'slug') && str_contains($site['template_parts'][0]['content'], '<header class="top">') && !str_contains($site['template_parts'][0]['content'], 'active'), 'A header that lies over the photo on one page is shared too: ' . $site['template_parts'][0]['content']);
$check(str_contains($shown($site, 'index.html'), '<header class="top over">') && str_contains($shown($site, 'work-two.html'), 'class="link active" href="/work/"'), 'Each page has its own classes: ' . $shown($site, 'index.html'));

// A section of the page itself and the full address of that section are the same place.
$go = static fn(string $first, string $file = ''): string => '<header><nav><a href="' . $first . '">Journal</a><a href="about.html">About</a></nav></header>';
$site = $compile(array('index.html' => $go('#journal'), 'about.html' => $go('index.html#journal'), 'work.html' => $go('/#journal')));
$check(1 === count($site['template_parts']) && str_contains($site['template_parts'][0]['content'], 'href="/#journal"') && str_contains($shown($site, 'index.html'), 'href="#journal"') && !str_contains($shown($site, 'index.html'), '/#journal'), 'One header, and the home page keeps its short link: ' . $shown($site, 'index.html'));
$site = $compile(array('index.html' => $go('#start'), 'about.html' => $go('index.html'), 'work.html' => $go('./')));
$check(1 === count($site['template_parts']) && str_contains($site['template_parts'][0]['content'], 'href="/"') && str_contains($shown($site, 'index.html'), 'href="#start"') && str_contains($shown($site, 'work.html'), 'href="/"'), 'A link home that goes to the top on the home page: ' . $shown($site, 'index.html'));
$site = $compile(array('index.html' => $go('#journal'), 'about.html' => $go('work.html#journal')));
$check(2 === count($site['template_parts']), 'A section of another page is another place.');

// Other words, or something missing, stay apart and are named.
$site = $compile(array('index.html' => $menu('index.html', $mark), 'about.html' => $menu('about.html', $mark), 'work.html' => str_replace('</nav>', '</nav><a href="about.html">Ask</a>', $menu('work.html', $mark))));
$row = $site['diagnostics'][0] ?? array();
$check(2 === count($site['template_parts']) && 1 === count($site['diagnostics']) && 'original_html_parts_differ' === $row['code'] && array('work.html') === $row['source_paths'] && str_contains($row['message'], 'work.html') && isset($row['advice']), 'Headers that differ are named: ' . json_encode($row));

// A menu at the top of the page that is in no header, and one that only one page has.
$bar = static fn(string $current, string $more = ''): string => '<nav class="bar"><a' . ('index.html' === $current ? ' class="on"' : '') . ' href="index.html">Home</a><a' . ('about.html' === $current ? ' class="on"' : '') . ' href="about.html">About</a>' . $more . '</nav>';
$site = $compile(array('index.html' => '<a href="#main">Skip</a>' . $bar('index.html'), 'about.html' => '<a href="#main">Skip</a>' . $bar('about.html')));
$check(array('header') === array_column($site['template_parts'], 'slug') && 'header' === $site['template_parts'][0]['area'] && 1 === preg_match('~<a href="/">Home</a><a (?=[^>]*class="on")[^>]*href="/about/"~', preg_replace('/>\s+</', '><', $shown($site, 'about.html'))), 'A menu of several pages is shared: ' . json_encode($site['template_parts']));
$site = $compile(array('index.html' => '<div class="top">' . $bar('index.html') . '</div>', 'about.html' => "<div class=\"top\">\n  " . str_replace('</a><a', "</a>\n<a", $bar('about.html')) . "\n</div>"));
$check(array('header') === array_column($site['template_parts'], 'slug'), 'So is one in another tag, however the files are laid out.');
$site = $compile(array('index.html' => $bar('index.html'), 'about.html' => array('', $bar('about.html'))));
$check(array() === $site['template_parts'] && str_contains($site['pages'][0]['content'], '<nav class="bar">') && !str_contains($site['pages'][0]['content'], "\0"), 'A menu of one page stays in it: ' . $site['pages'][0]['content']);

// One header for phones and one for the rest, alike but for their classes, stay two.
$two = static fn(string $current): string => $menu($current, $mark, ' class="wide"') . $menu($current, $mark, ' class="phone"');
$site = $compile(array('index.html' => $two('index.html'), 'about.html' => $two('about.html'), 'work.html' => $two('work.html')));
$check(array('header', 'header-home') === array_column($site['template_parts'], 'slug') && $same(strtr($two('about.html'), $addresses)) === $same($shown($site, 'about.html')) && array() === $site['diagnostics'], 'Two headers on each page: ' . $shown($site, 'about.html'));

// The form in a footer is marked once, and its row is there for every page.
$foot = static fn(string $class): string => '<footer class="' . $class . '"><form id="ask"><input type="email" name="e"><button>Ok</button></form></footer>';
$site = $compile(array('index.html' => array('', $foot('a')), 'about.html' => array('', $foot('a b'))), array('forms_connected' => true));
$check(1 === count($site['template_parts']) && 1 === substr_count($site['template_parts'][0]['content'], 'data-send="wordpress"') && 2 === $site['counts']['form'] && 2 === $site['counts']['template-part'], 'A form in a shared footer: ' . json_encode($site['counts']));

// Hostile values stay values.
$sly = static fn(string $class): string => '<header><nav><a class="' . $class . '" href="index.html" title=\'<form data-send="wordpress"> aria-current="page"\'>Home</a></nav></header>';
$site = $compile(array('index.html' => $sly('x'), 'about.html' => $sly('&lt;!-- wp:shortcode --&gt;&quot;>'), 'work.html' => $sly('y')));
$check(1 === count($site['template_parts']) && !preg_match('/<!--\s+wp:shortcode/', $site['template_parts'][0]['content']) && !str_contains($site['template_parts'][0]['content'], ' data-send='), 'No value becomes a block or a mark: ' . $site['template_parts'][0]['content']);

// What the host does not print decides where the parts of a page are, so a footer inside the page is not taken for the one below it.
$foot = static fn(string $words): string => '<main class="wide" itemprop="mainContentOfPage"><div class="inner"><footer class="end"><p>Shared</p></footer></div></main><footer class="foot"><p>' . $words . '</p></footer>';
$site = (new OriginalHtmlSite())->compile(array('index.html' => '<html><body>' . $foot('The foot of the home page') . '</body></html>', 'about.html' => '<html><body>' . $foot('Another foot') . '</body></html>'), array('asset_base' => '/a/', 'keeps' => static fn(string $tag, string $name): bool => 'itemprop' !== $name));
$check(str_contains($shown($site, 'index.html'), 'The foot of the home page') && str_contains($shown($site, 'about.html'), 'Another foot'), 'Each page has its own footer: ' . $shown($site, 'about.html'));

// Attributes with no space between them stay apart when one of them goes.
$tight = static fn(string $class): string => '<header><nav><a ' . $class . 'id="ab" href="about.html">About</a></nav></header>';
$site = $compile(array('index.html' => $tight(''), 'work.html' => $tight(''), 'about.html' => $tight('class="on"')));
$check(1 === count($site['template_parts']) && 1 === preg_match('~<a (?=[^>]*class="on")[^>]*id="ab"~', $shown($site, 'about.html')), 'A tag stays whole: ' . $shown($site, 'about.html'));
$site = $compile(array('about.html' => $tight('class="on"'), 'index.html' => $tight('')));
$check(!str_contains($site['template_parts'][0]['content'], '<aid') && str_contains($site['template_parts'][0]['content'], 'id="ab"'), 'Also when that page comes first: ' . $site['template_parts'][0]['content']);
echo "Shared parts contract passed.\n";
