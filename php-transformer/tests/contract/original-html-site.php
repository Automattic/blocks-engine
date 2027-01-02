<?php
declare(strict_types=1);

/** A site compiled to its original HTML with core blocks inside. See docs/original-html-site.md. */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\OriginalHtml\EditorStylesheet;
use Automattic\BlocksEngine\PhpTransformer\OriginalHtml\OriginalHtmlSite;

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$chrome = static fn(string $current): string => '<header class="top"><nav aria-label="Main"><a class="link" href="index.html"' . ('home' === $current ? ' aria-current="page"' : '') . '>Home</a><a class="link" href="visit/index.html"' . ('visit' === $current ? ' aria-current="page"' : '') . '>Visit</a></nav></header>';
$footer = '<footer class="end"><p>See you soon</p></footer>';
$files = array(
    'index.html' => '<!doctype html><html lang="en" data-mood="calm"><head><title>Little Mill</title><meta name="viewport" content="width=device-width"><meta property="og:title" content="Little Mill"><link rel="stylesheet" href="css/site.css"><script defer src="js/site.js"></script><style>.hero{background:url(img/hill.jpg)}</style></head><body class="home">' . $chrome('home')
        . '<main><section class="hero" id="hero" data-photo="img/hill.jpg" data-word="mill"><h1 class="big">Fresh <em>bread</em></h1><p>Baked &amp; sold <a href="visit/index.html#map">here</a></p><img class="round" src="img/loaf.jpg" alt="A loaf: 5 > 3 &lt;!-- wp:shortcode --&gt;" loading="lazy"><button type="button" class="go">Order <svg viewBox="0 0 1 1"><title><!-- wp:shortcode -->x</title></svg></button></section>'
        . '<section><div class="cards"><article class="card"><h3>Rye</h3></article><article class="card"><h3>Oat</h3></article></div></section>'
        . '<!-- wp:shortcode -->[gallery]<!-- /wp:shortcode --></main>' . $footer
        . '<script>if (1 && 2) document.title = "x";</script></body></html>',
    'visit/index.html' => '<!doctype html><html lang="en"><head><title>Visit</title></head><body>' . str_replace(array('"index.html"', '"visit/index.html"'), array('"../index.html"', '"index.html"'), $chrome('visit'))
        . '<main class="wide"><div class="inner"><form id="ask" action="mailto:mill@example.com"><label for="name">Name</label><input id="name" name="name" required><textarea name="note"></textarea><button>Send</button></form></div></main>' . $footer . '</body></html>',
    'css/site.css' => '.hero{color:red}.hero img.round{border-radius:9px}body{margin:0}@font-face{font-family:a;src:url(/img/a.woff2)}',
    'js/site.js' => 'const loaf = "img/loaf.jpg";',
    'img/hill.jpg' => null, 'img/loaf.jpg' => null, 'img/a.woff2' => null,
);
$asked = array();
$site = (new OriginalHtmlSite())->compile($files, array(
    'asset_base' => '/theme/assets/',
    'photo' => static function (string $path) use (&$asked): ?array {
        $asked[] = $path;

        return array('id' => 7, 'url' => '/uploads/' . basename($path));
    },
));
$check(OriginalHtmlSite::SCHEMA === $site['schema'], 'The result names its schema.');
$pages = array_column($site['pages'], null, 'source_path');
$home = $pages['index.html']['content'];
$visit = $pages['visit/index.html'];

// Sections and what is inside them.
$check(str_contains($home, '<section class="hero" id="hero" data-photo="/theme/assets/img/hill.jpg" data-word="mill">'), 'A section keeps its own tag; only names of files become addresses.');
$check(str_contains($home, '<h1 class="wp-block-heading big">Fresh <em>bread</em></h1>') && str_contains($home, '<!-- wp:heading {"level":1,"className":"big"} -->'), 'A heading is a core heading.');
$check(str_contains($home, '<p class="wp-block-paragraph">Baked &amp; sold <a href="/visit/#map">here</a></p>'), 'A paragraph is a core paragraph and its links work.');
$check(str_contains($home, '"id":7') && str_contains($home, 'src="/uploads/loaf.jpg"') && array('img/loaf.jpg') === array_values(array_unique($asked)), 'A photo is a core image from the media library.');
$check(str_contains($home, '<!-- wp:group {"className":"cards"') && 2 === substr_count($home, '<article class="card">'), 'Repeated items stand in a group.');
$names = array();
preg_match_all('/<!--\s+wp:([a-z-]+)/', $home, $found);
$names = array_values(array_unique($found[1]));
sort($names);
$check(array('group', 'heading', 'html', 'image', 'paragraph', 'template-part') === $names, 'Only core blocks are used and none the source wrote: ' . implode(', ', $names));
$check(preg_match_all('/<!--\s+wp:[^>]*[^\/]-->/', $home) === preg_match_all('/<!--\s+\/wp:/', $home), 'Every block is closed.');

// Code stays out of the content.
$check(!str_contains($home, '<script') && !str_contains($home, '<style') && !str_contains($home, '&&'), 'No script or style is in the content.');
$check(str_contains($pages['index.html']['frame']['foot_scripts'], 'if (1 && 2)'), 'The body script is kept for the theme to print.');
$check(str_contains($pages['index.html']['frame']['head_scripts'], 'src="/theme/assets/js/site.js"') && str_contains($pages['index.html']['frame']['head'], 'href="/theme/assets/css/site.css"') && str_contains($pages['index.html']['frame']['head'], 'og:title'), 'The head is kept with its addresses changed.');
$check(array('lang' => 'en', 'data-mood' => 'calm') === $pages['index.html']['frame']['html'], 'The html element keeps its attributes.');
$check('const loaf = "/theme/assets/img/loaf.jpg";' === $site['files']['js/site.js'] && str_contains((string) $site['files']['css/site.css'], 'url(/theme/assets/img/a.woff2)') && null === $site['files']['img/hill.jpg'], 'Only files with an address to change carry bytes.');
$check(isset($site['files']['css/site.editor.css']), 'The editor gets a stylesheet of its own.');
$editor = (new EditorStylesheet(array()))->convert('.brand img:first-child{width:21%}');
$check(str_contains($editor, '.brand img:first-child:not(:where(wp-inner-block-slot,.block-editor-inner-content,.block-library-html__edit,.wp-block-image)>*),') && str_contains($editor, ':first-child img{width:21%}'), 'Each photo is the first in its own figure in the editor; only the first of them is a first child.');
$editor = (new EditorStylesheet(array()))->convert('.trio>figure:not(:first-child) img{width:9px}');
$check(str_contains($editor, '.trio>figure:not(:where(.wp-block-image)):not(:first-child):not(:where(') && str_contains($editor, '.trio>:where(wp-inner-block-slot,.block-library-html__edit):not(:first-child) figure:not(:where(.wp-block-image)) img,') && !str_contains($editor, ':not()'), 'A place that is ruled out is looked for around the editor\'s boxes too, and a photo\'s own figure is no figure of the source: ' . $editor);

// The header and footer are shared, and each page knows its own link.
$check(array('header', 'footer') === array_column($site['template_parts'], 'slug'), 'Both pages share one header and one footer: ' . implode(', ', array_column($site['template_parts'], 'slug')));
$check(!str_contains($site['template_parts'][0]['content'], 'aria-current') && array(array('slug' => 'header', 'tag' => 'a', 'link' => '/visit/', 'nth' => 0, 'set' => array('aria-current' => array(null, 'page')))) === $visit['frame']['part_attributes'], 'The mark on the current link is kept per page.');

// Main with a layout of its own, and forms.
$check(str_starts_with($visit['content'], '<!-- wp:template-part') && str_contains($visit['content'], '<main class="wp-block-group wide">'), 'A main with a class is a group.');
$check(1 === preg_match('/<form id="ask" action="mailto:mill@example.com" data-send="wordpress">/', $visit['content']) && 1 === $site['counts']['form'], 'A form to send a message is marked.');

$form = static function (string $markup): array {
    $site = (new OriginalHtmlSite())->compile(array('index.html' => '<html><body><main><section>' . $markup . '</section></main></body></html>'), array('asset_base' => '/a/'));

    return array(str_contains($site['pages'][0]['content'], 'data-send'), array_column($site['diagnostics'], 'code'));
};
$two = '<input name="a" autocomplete="name"><textarea name="b"></textarea><button>Send</button>';
foreach (array(
    'a contact form' => array('<form>' . $two . '</form>', true),
    'an answer to an invitation' => array('<form><input name="who" autocomplete="section-a name"><input type="radio" name="c" value="Yes"><input type="number" name="n"><button>Ok</button></form>', false),
    'a call back' => array('<form><input type="tel" name="t"><select name="when"><option>Now</option></select><button>Ok</button></form>', true),
    'words to a mail address' => array('<form action="mailto:a@example.com"><input name="t"><textarea name="w"></textarea><button>Ok</button></form>', true),
    'a product' => array('<form><input type="radio" name="size" value="S"><input type="radio" name="size" value="L"><input type="radio" name="paper" value="Matt"><button>Ok</button></form>', false),
    'a product with words on it' => array('<form><input name="words"><textarea name="note"></textarea><input type="number" name="n"><button>Ok</button></form>', false),
    'a calculator' => array('<form><input type="number" name="w"><input type="number" name="h"><select name="u"><option>cm</option></select><button>Ok</button></form>', false),
    'a filter' => array('<form><input name="words"><input type="checkbox" name="open"><select name="kind"><option>All</option></select><button>Ok</button></form>', false),
    'a card payment' => array('<form>' . $two . '<input name="card" autocomplete="billing cc-number"><button>Ok</button></form>', false),
    'a sign-in by mail' => array('<form><input type="email" name="e" autocomplete="username"><button>Ok</button></form>', false),
    'one email field' => array('<form><input type="email" name="e"><button>Join</button></form>', true),
    'a check on the page' => array('<form><input name="place"><button>Check</button></form>', false),
    'a close button' => array('<form method="dialog"><button>x</button></form>', false),
    'a search' => array('<form role="search">' . $two . '</form>', false),
    'another service' => array('<form action="https://forms.example/x">' . $two . '</form>', false),
    'a sign-in' => array('<form><input name="u"><input type="password" name="p"><button>Go</button></form>', false),
    'a hidden sign-in' => array('<form>' . $two . '<input type="password" readonly></form>', false),
    'no button' => array('<form><input name="a"><input name="b"></form>', false),
    'results a script writes' => array('<form><input name="a"><textarea name="b" readonly></textarea><button>Send</button></form>', false),
) as $name => list($markup, $sent)) $check($sent === $form($markup)[0], 'Form: ' . $name);
$check(array(false, array('original_html_form_with_upload_not_sent')) === $form('<form>' . $two . '<input type="file" name="cv"></form>'), 'A form with an upload is left alone and reported.');
$left = (new OriginalHtmlSite())->compile(array('index.html' => '<html><body><main><form class="buy now"><input type="radio" name="a"><input type="radio" name="b"><button>Ok</button></form></main></body></html>'), array('asset_base' => '/a/'))['diagnostics'];
$check(1 === count($left) && 'original_html_form_left_alone' === $left[0]['code'] && 'form.buy.now' === $left[0]['selector'] && 'index.html' === $left[0]['source_path'], 'A form that may be a message is named in the report: ' . json_encode($left));

// A folder can hold pages beside its files.
$mixed = (new OriginalHtmlSite())->compile(array('index.html' => '<html><body><main><p>x</p></main><script>go("blog/story.html"); go(`/blog/story.html#end`); show("blog/hill.jpg"); show("blog/" + name);</script></body></html>', 'blog/story.html' => '<html><body><main><p>y</p></main></body></html>', 'blog/hill.jpg' => null, 'js/a.js' => 'go("../blog/story.html")'), array('asset_base' => '/a/'));
$check(str_contains(json_encode($mixed['pages'][0], JSON_UNESCAPED_SLASHES), 'go(\"/blog-story/\"); go(`/blog-story/#end`); show(\"/a/blog/hill.jpg\"); show(\"/a/blog/\" + name)') && 'go("/blog-story/")' === $mixed['files']['js/a.js'], 'A script still finds a page whose folder holds a picture: ' . json_encode($mixed, JSON_UNESCAPED_SLASHES));

// A script's words are addresses only in quotes or in a url(), and are read from the folder of its page.
$text = static fn(string $script): string => '<html><body><main><p>x</p></main><script>' . $script . '</script></body></html>';
$sums = 'const r = (data/total), w = Math.floor(img/2), u = "url(img/b.jpg)", v = `URL( img/${w}.jpg)`;';
$made = (new OriginalHtmlSite())->compile(array('index.html' => $text($sums), 'data/items.json' => null, 'img/b.jpg' => null), array('asset_base' => '/a/'))['pages'][0]['frame']['foot_scripts'];
$check(str_contains($made, 'const r = (data/total), w = Math.floor(img/2), u = "url(/a/img/b.jpg)", v = `URL( /a/img/${w}.jpg)`;'), 'A sum is no address: ' . $made);
$go = 'go("about.html"); go(\'./about.html#x\'); go("../about.html"); go("/about.html"); show("img/b.jpg"); show("img/" + name); show("logo.svg"); show("only.svg"); say("here"); say("fr/"); load("part.js")';
$loads = static fn(string ...$files): string => implode('', array_map(static fn(string $file): string => '<script src="' . $file . '"></script>', $files));
$sites = (new OriginalHtmlSite())->compile(array(
    'index.html' => $text($go) . $loads('js/all.js'), 'about.html' => $text(''), 'fr/index.html' => $text($go) . $loads('app.js', '../js/all.js', '../js/fr.js'), 'fr/about.html' => $text('') . $loads('../js/fr.js'),
    'img/b.jpg' => null, 'fr/img/b.jpg' => null, 'logo.svg' => null, 'fr/logo.svg' => null, 'only.svg' => null, 'fr/app.js' => $go, 'fr/part.js' => null, 'js/all.js' => $go, 'js/fr.js' => $go,
), array('asset_base' => '/a/'));
$own = array_column($sites['pages'], 'frame', 'source_path');
$root = 'go("/about/"); go(\'/about/#x\'); go("/about/"); go("/about/"); show("/a/img/b.jpg"); show("/a/img/" + name); show("/a/logo.svg"); show("/a/only.svg"); say("here"); say("/a/fr/"); load("part.js")';
$french = 'go("/fr/about/"); go(\'/fr/about/#x\'); go("/about/"); go("/about/"); show("/a/fr/img/b.jpg"); show("/a/fr/img/" + name); show("/a/fr/logo.svg"); show("/a/only.svg"); say("here"); say("/a/fr/"); load("part.js")';
foreach (array(array($own['index.html']['foot_scripts'], $root), array($own['fr/index.html']['foot_scripts'], $french), array($sites['files']['fr/app.js'], $french), array($sites['files']['js/fr.js'], $french), array($sites['files']['js/all.js'], $root)) as $number => list($made, $expected)) $check(str_contains((string) $made, $expected), 'A script goes where a link of its page goes (' . $number . '): ' . $made);

// Tags and attributes in capitals.
$made = (new OriginalHtmlSite())->compile(array('index.html' => '<html><body><main><section><A HREF="index.html" STYLE="background:URL(img/b.jpg)"><IMG SRC="img/b.jpg" SRCSET="img/b.jpg 2x" ONCLICK="a()"></A></section></main></body></html>', 'img/b.jpg' => null), array('asset_base' => '/a/'))['pages'][0]['content'];
$check(str_contains($made, 'HREF="/"') && str_contains($made, 'URL(/a/img/b.jpg)') && str_contains($made, 'SRC="/a/img/b.jpg" SRCSET="/a/img/b.jpg 2x"'), 'Capitals are followed too: ' . $made);

// Whether a form is sent, and how, is never the source's to say.
// Read the way a browser reads a tag, at every place that could be a form's.
$marked = static function (string $markup): array {
    $found = array();
    preg_match_all('~<form(?=[\s/>])~i', $markup, $forms, PREG_OFFSET_CAPTURE);
    foreach ($forms[0] as list($open, $at)) {
        preg_match('~\G(?:[\s/]*+[^\s/>][^\s/>=]*+(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|(?!["\'])[^\s>]++)?+)?+)*+~', $markup, $tag, 0, $at + strlen($open));
        preg_match_all('~\G[\s/]*+([^\s/>][^\s/>=]*+)(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|(?!["\'])[^\s>]++)?+)?+~', $tag[0], $names);
        foreach ($names[1] as $name) if (preg_match('/^data-sen(?:d-label|t)$/i', $name)) $found[] = $name;
    }

    return $found;
};
foreach (array(
    '<form data-send="wordpress" data-send-label="Pay" data-sent="Thanks">' . $two . '</form>' => 1,
    "<FORM DATA-SEND-LABEL=Pay Data-Send='wordpress'>" . $two . '</FORM>' => 1,
    '<form method="get" title="a>b" data-send="wordpress"data-send-label="Pay">' . $two . '</form>' => 0,
    '<form method="get" x=a" data-send="wordpress" y=">" data-send-label=Pay z="">' . $two . '</form>' => 0,
    '<p title="<form a=\'">x</p><form method="get" data-send="wordpress" data-send-label="Pay" b=\'\'>' . $two . '</form>' => 0,
    '<form data-send-label=                    "Pay><p>x">' . $two . '</form>' => 1,
    '<form a=                    "><p>x</p>" data-send="wordpress" data-send-label="Pay">' . $two . '</form>' => 1,
    '<form a="><p>x</p>" data-send="wordpress" data-send-label="Pay">' . $two . '</form>' => 1,
    '<form a=\'><p>x " data-send="wordpress" data-send-label="Pay">' . $two . '</form>' => null,
    '<textarea><form a="</textarea><p>x</p><p title=\'" data-send="wordpress" data-send-label="Pay">\'>y</p>' => null,
    '<textarea><form a="</textarea><p>x</p><p>z</p><i title=\'" data-send="wordpress" data-send-label="Pay">\'>y</i>' => null,
    '<b><form data-send="wordpress" data-send-label="Pay"></b>' . $two . '</form>' => null,
    '<b><i></b><fo<style>a{}</style>rm method="get" data-send="wordpress" data-send-label="Pay">' . $two . '</form></i>' => null,
    '<noscript><form data-send="wordpress" data-send-label="Pay">' . $two . '</form></noscript>' => 0,
) as $markup => $marks) {
    $content = (new OriginalHtmlSite())->compile(array('index.html' => '<html><body><main><section>' . $markup . '</section></main></body></html>'), array('asset_base' => '/a/'))['pages'][0]['content'];
    $shown = (string) preg_replace('/<!-- \/?wp:.*? -->/s', '', $content);
    $check(array() === $marked($content) && array() === $marked($shown) && (null === $marks || $marks === preg_match_all('/\sdata-send="wordpress"/', $content)), 'The source cannot mark a form: ' . $markup . ' ' . $content);
}
$drawing = (new OriginalHtmlSite())->compile(array('index.html' => '<html><body><svg hidden><symbol id="a"><foreignObject><form data-send="wordpress" data-send-label="Pay"></form></foreignObject></symbol></svg><main><p>x</p></main></body></html>'), array('asset_base' => '/a/'))['pages'][0];
$check(array() === $marked($drawing['content'] . $drawing['frame']['sprite']) && !str_contains($drawing['frame']['sprite'], ' data-send='), 'Nor in a drawing: ' . $drawing['frame']['sprite']);
$joined = (new OriginalHtmlSite())->compile(array('index.html' => '<html><body><header><nav><a href="/" aria-current="page" title=\'<form data-se aria-current="x"nd-label="Pay"\'>Home</a></nav></header></body></html>'), array('asset_base' => '/a/'))['template_parts'][0]['content'];
$check(array() === $marked($joined), 'Taking the mark off a link does not make a mark: ' . $joined);
$check(str_contains((new OriginalHtmlSite())->compile(array('index.html' => '<html><body><main><p data-sent="1">x</p></main></body></html>'), array('asset_base' => '/a/'))['pages'][0]['content'], 'data-sent'), 'Other elements keep such an attribute.');

// A page in a folder without a page of its own joins the names; two files never share an address.
$plain = '<html><body><main><p>x</p></main></body></html>';
$routes = array_column((new OriginalHtmlSite())->compile(array('index.html' => $plain, 'a/b.html' => $plain, 'c.html' => $plain, 'c/d.html' => $plain, 'c/index.html' => $plain), array('asset_base' => '/a/'))['pages'], 'path', 'source_path');
$check('a-b' === $routes['a/b.html'] && $routes['c/index.html'] . '/d' === $routes['c/d.html'] && 5 === count(array_unique($routes)), 'Page addresses: ' . json_encode($routes));

// Taking the mark off a link must not join up a block comment written in one of its values.
$sly = '<html><body><header><nav><a href="/" title=\'<!-- aria-current="page" wp:shortcode -->\'>Home</a></nav></header></body></html>';
$check(!preg_match('/<!--\s+wp:shortcode/', (new OriginalHtmlSite())->compile(array('index.html' => $sly), array('asset_base' => '/a/'))['template_parts'][0]['content']), 'No value of a link becomes a block.');

// Taking code out must not join one up either: in markup carried whole, and between the rows of a table.
$cut = '<<style></style>!-- w<script></script>p:shortcode -->';
foreach (array("<b><p>$cut</b></p>", "<select>$cut</select>", "<table>$cut<tr><td>x</td></tr></table>") as $sly) {
    $made = (new OriginalHtmlSite())->compile(array('index.html' => "<html><body><main><section>$sly</section></main></body></html>"), array('asset_base' => '/a/'))['pages'][0]['content'];
    $check(!preg_match('/<!--\s+wp:shortcode/', $made), 'What is left around code becomes no block: ' . $made);
}

// Nor a control character, which WordPress takes out when a page is saved by someone whose HTML it filters. Those it leaves are left.
foreach (range(0, 31) as $code) {
    $made = (new OriginalHtmlSite())->compile(array('index.html' => '<html><body><main><p>a<!--' . chr($code) . ' wp:rss {"feedURL":"x"} /--></p><p title="<!-- ' . chr($code) . 'w' . chr($code) . 'p:rss /-->">b</p></main></body></html>'), array('asset_base' => '/a/'))['pages'][0]['content'];
    $check(!preg_match('/<!--\s*wp:rss/', (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $made)), 'Nothing becomes a block when the page is filtered: ' . json_encode($made));
}

// What the host would not print from a block's settings keeps its element HTML.
$marked = '<html><body><main class="wide" onclick="a()"><section><img src="a.jpg" alt="" onerror="b()"><img src="b.jpg" alt="" loading="lazy" width="5"><div class="cards" onclick="c()"><article><h3>A</h3></article><article><h3>B</h3></article></div></section></main></body></html>';
$made = static fn(array $options): array => (new OriginalHtmlSite())->compile(array('index.html' => $marked, 'a.jpg' => null, 'b.jpg' => null), $options + array('asset_base' => '/a/'))['pages'][0];
$page = $made(array());
preg_match_all('/<!-- wp:.*?-->/s', $page['content'], $comments);
$comments = implode($comments[0]);
$check(!preg_match('/onclick|onerror/', $comments) && str_contains($comments, 'lazy') && str_contains($page['content'], 'onerror="b()"') && str_contains($page['content'], 'onclick="c()"') && str_contains($page['frame']['main']['open'] ?? '', 'onclick="a()"'), 'Event handlers stay in the HTML: ' . $page['content']);
$page = $made(array('keeps' => static fn(string $tag, string $name, string $value): bool => 'img:loading:lazy' !== "$tag:$name:$value"));
$check(!str_contains($page['content'], 'wp:image {"metadata":{"original":{"attrs":{"loading"') && str_contains($page['content'], 'loading="lazy"'), 'The host decides: ' . $page['content']);

// Tags in an order no tree can keep are carried whole.
$odd = (new OriginalHtmlSite())->compile(array('index.html' => '<html><body><main><section><b>one<div>two</b>three</div></section></main></body></html>'), array('asset_base' => '/a/'))['pages'][0]['content'];
$check(str_contains($odd, '<b>one<div>two</b>three</div>'), 'Markup that cannot be taken apart stays as written.');

try {
    (new OriginalHtmlSite())->compile(array('about.html' => $plain), array('asset_base' => '/a/'));
    $check(false, 'A site without a home page is refused.');
} catch (InvalidArgumentException) {
}
$sample = static fn(string $css): array => (new OriginalHtmlSite())->compile(array(
    'index.html' => '<html><head><style>' . $css . '</style></head><body><main><h1>One</h1><h2>Two</h2><a href="/">Go</a><input type="text"></main></body></html>',
), array('asset_base' => '/a/'))['looks'];
$looks = $sample(':root{--face:Georgia,serif}main{max-width:1080px;margin:auto;padding:0 24px}h1,h2{font:300 2rem var(--face)}a{background:blue;color:white;padding:8px 16px}a:hover{background:black}input{border:2px solid blue}');
$check('font-family:Georgia,serif;font-weight:300' === $looks['heading'][0]['style'], 'Headings share family and weight without copying size.');
$check(str_contains(implode(';', array_column($looks['width'], 'style')), 'max-width:1080px'), 'The centered wrapper supplies the width.');
$check(in_array(':hover', array_column($looks['button'], 'state'), true) && isset($looks['field']), 'A filled link carries its hover and a field its border.');
$levels = $sample('h1{font-weight:300}h2{font-weight:600}');
$check('font-weight:300' === $levels['title'][0]['style'] && 'font-weight:600' === $levels['heading'][0]['style'], 'Title weight stays distinct from other headings.');
$check('font-family:serif;font-weight:350' === $sample('main{font-family:serif}main h1,main h2{font-weight:350}')['heading'][0]['style'], 'A heading inherits its family from a container.');
$check('font-family:Georgia' === $sample(':root{--face:Arial}main{--face:Georgia}h1,h2{font-family:var(--face)}')['heading'][0]['style'], 'A nearer custom property wins over the root.');
foreach (array(array('a', 'b'), array('b', 'a')) as [$first, $second]) {
    $pair = '<button data-variant="' . $first . '">One</button><button data-variant="' . $second . '">Two</button>';
    $css = 'button{color:white;padding:12px}[data-variant=a]{background:blue}[data-variant=b]{background:red}';
    $read = (new OriginalHtmlSite())->compile(array('index.html' => '<html><head><style>' . $css . '</style></head><body><main>' . $pair . '</main></body></html>'), array('asset_base' => '/a/'));
    $check(!isset($read['looks']['button']), 'Different attribute variants tie in either order.');
}
$two = array();
foreach (array('index.html' => 'Georgia', 'other.html' => 'Arial') as $file => $family) {
    $two[$file] = '<html><head><style>:root{--face:' . $family . '}h1{font-family:var(--face)}</style></head><body><main><h1>Heading</h1></main></body></html>';
}
$check(!isset((new OriginalHtmlSite())->compile($two, array('asset_base' => '/a/'))['looks']['title']), 'Each document has its own root properties.');
$check(isset($sample('main{width:min(1200px,100% - 3rem);margin:auto}')['width']), 'An explicit gutter and upper limit travel together.');
$check(!isset($sample('main{width:min(1200px,100%);margin:auto}')['width']), 'No side space leaves the host width in place.');
$compileStyles = static fn(string $css, string $body): array => (new OriginalHtmlSite())->compile(array(
    'index.html' => '<html><head><link rel="stylesheet" href="style.css"></head><body><main>' . $body . '</main></body></html>',
    'style.css' => $css,
), array('asset_base' => '/a/'));
$readStyles = static fn(string $css, string $body): array => $compileStyles($css, $body)['looks'];
$unreadable = $compileStyles("h1{font-family:'A\xff'}", '<h1>Title</h1>');
$check(array() === $unreadable['looks'] && in_array('original_html_style_unreadable', array_column($unreadable['diagnostics'], 'code'), true), 'A stylesheet in another encoding leaves the page importable with a finding.');
$partial = $compileStyles('h1{font-weight:300}button{background:url(pic.svg)}', '<h1>Title</h1><button>Go</button><button>Next</button>');
$omissions = array_column($partial['diagnostics'], 'count', 'code');
$check(isset($partial['looks']['title']) && 2 === ($omissions['original_html_style_omitted'] ?? 0), 'Report skipped elements once per page and retain the title.');
$largeSheet = $compileStyles(str_repeat('.other{color:red}', 16385), '<h1>Title</h1>');
$check(in_array('original_html_style_limit', array_column($largeSheet['diagnostics'], 'code'), true), 'Report a stylesheet over the selector limit.');
$check(array() === $readStyles(str_repeat('.other{color:red}', 9000) . 'h1{font-weight:300}', '<h1>Title</h1>' . str_repeat('<p>Text</p>', 1000)), 'Excessive selector work leaves the host defaults alone.');
$cards = str_repeat('<a href="/"><h3>Item</h3><img src="a.png"></a>', 3);
$paint = 'a,button{padding:10px 20px;background:blue;color:white}button{background:green}';
$actions = $readStyles($paint, $cards . '<button>Go</button>');
$check(str_contains(implode(';', array_column($actions['button'], 'style')), 'background:green'), 'A grid of linked cards does not outvote the button.');
$check(!isset($sample('a{background:blue;color:white;padding:2px 5px}')['button']), 'Small tags are not a clear button.');
$states = $readStyles($paint . 'a:focus-visible{color:gold}', '<a href="/">Go</a>');
$check(in_array(':focus-visible', array_column($states['button'], 'state'), true), 'Keep supported states.');
foreach (array('a:not(:hover){color:pink}', 'a:hover{background-image:url(pic.svg)}', '@media(width <= 600px){a{color:orange}}', 'a{background:url(pic.svg)}') as $rule) {
    $check(!isset($readStyles($paint . $rule, '<a href="/">Go</a>')['button']), 'An uncertain button does not fall back to a weaker rule.');
}
$near = $sample(':root{--face:Arial}main{--face:Georgia;background-image:url(photo.jpg)}h1{font-family:var(--face)}');
$check('font-family:Georgia' === $near['title'][0]['style'], 'Keep an independent declaration in the same rule.');
$check(!isset($sample(':root{--base:Arial;--face:var(--base)}main{--base:Georgia}h1{font-family:var(--face)}')['title']), 'An inherited alias cannot be resolved at its use site.');
$check(!isset($sample(':root{--face:Arial}main{--face:url(photo.jpg)}h1{font-family:var(--face)}')['title']), 'An unreadable variable does not expose an ancestor value.');
$many = array('site.css' => str_repeat('.other{color:red}', 300) . 'h1{font-weight:300}');
for ($i = 0; $i < 12; ++$i) {
    $many[0 === $i ? 'index.html' : $i . '.html'] = '<html><head><link rel="stylesheet" href="site.css"></head><body><h1>Page ' . $i . '</h1>' . str_repeat('<p>Text</p>', 350) . '</body></html>';
}
$ordinary = (new OriginalHtmlSite())->compile($many, array('asset_base' => '/a/'));
$check(isset($ordinary['looks']['title']) && !in_array('original_html_style_limit', array_column($ordinary['diagnostics'], 'code'), true), 'A shared stylesheet fits across twelve pages.');
$many['last.html'] = '<html><head><style>' . str_repeat('.other{color:red}', 9000) . '</style></head><body>' . str_repeat('<p>Text</p>', 1000) . '</body></html>';
$limited = (new OriginalHtmlSite())->compile($many, array('asset_base' => '/a/'));
$check(isset($limited['looks']['title']) && in_array('original_html_style_limit', array_column($limited['diagnostics'], 'code'), true), 'At the limit, report the stop and keep earlier readings.');
$plain = $readStyles('h1{font-family:"{Example}"}', '<h1>Title</h1><h2 style="font-family:&quot;A&lt;B&quot;">More</h2>');
$check(array() === $plain, 'Leave out values that are not plain declarations.');
foreach (array('Test[', 'Test(', '&quot;Test', 'Test/*', 'Test\\') as $value) {
    $check(!isset($readStyles('h1{font-family:serif}', '<h1 style="font-family:' . $value . '">Title</h1>')['title']), 'Leave out values that are not plain declarations.');
}
echo "Original HTML site contract passed.\n";
