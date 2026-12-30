<?php
declare(strict_types=1);

/**
 * Pages are named the way the site names them. When most document titles
 * repeat one site-name segment ("About | Example"), the remaining segment is
 * the page's own name; the first content heading is only a fallback. Joined
 * block spans in a hero heading otherwise produce names like "TOMMERRITT".
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};
$titles = static function (array $files, string $entry = 'index.html'): array {
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => $entry, 'files' => $files ))->toArray();
    return array_column($result['source_reports']['wordpress_site_plan']['pages'] ?? array(), 'title', 'source_path');
};
$page = static fn (string $title, string $h1): string => '<!doctype html><html><head><title>' . $title . '</title></head><body><main><h1>' . $h1 . '</h1><p>Body</p></main></body></html>';

$named = $titles(array(
    'index.html' => $page('Home | Example Studio', '<span class="block">EXAMPLE</span><span class="block">STUDIO</span>'),
    'about.html' => $page('About | Example Studio', 'Meet the team'),
    'contact.html' => $page('Contact — Example Studio', 'Get in touch'),
));
$assert('Home' === ($named['index.html'] ?? null), 'the entry page takes its own title segment', json_encode($named));
$assert('About' === ($named['about.html'] ?? null), 'a page takes its own title segment, not its heading', json_encode($named));
$assert('Contact' === ($named['contact.html'] ?? null), 'any common separator splits the site name', json_encode($named));

$longBrand = implode(' | ', array_fill(0, 160, 'Example Studio'));
$oversized = $titles(array(
    'index.html' => $page('Home | ' . $longBrand, 'Welcome'),
    'about.html' => $page('About | ' . $longBrand, 'Meet the team'),
));
$assert('About' !== ($oversized['about.html'] ?? null), 'oversized titles do not vote for a shared brand run');

$branded = $titles(array(
    'index.html' => $page('A | Site | Tagline', 'Welcome'),
    'about.html' => $page('B | Site | Tagline', 'Meet the team'),
    'contact.html' => $page('C | Site | Tagline', 'Get in touch'),
));
$assert('A' === ($branded['index.html'] ?? null), 'a multi-segment shared site-name run is stripped whole on the entry page', json_encode($branded));
$assert('B' === ($branded['about.html'] ?? null), 'a multi-segment shared site-name run is stripped whole', json_encode($branded));
$assert('C' === ($branded['contact.html'] ?? null), 'each page keeps only its own segment', json_encode($branded));

// A blog: bare post titles outnumber the "Page | Site" pages but do not vote.
$blog = array('index.html' => $page('Home | Example Studio', 'Welcome'), 'about.html' => $page('About | Example Studio', 'Meet the team'), 'contact.html' => $page('Contact | Example Studio', 'Get in touch'));
foreach (range(1, 4) as $post) $blog['post-' . $post . '.html'] = $page('Story number ' . $post, 'Story number ' . $post);
$blog['post-5.html'] = $page('Lent - The Similarities', 'Lent');
$blog = $titles($blog);
$assert(array('About', 'Contact', 'Story number 1') === array($blog['about.html'] ?? null, $blog['contact.html'] ?? null, $blog['post-1.html'] ?? null), 'bare post titles do not outvote the pages\' shared site name', json_encode($blog));

$spa = $titles(array(
    'index.html' => $page('Example Studio', 'Welcome'),
    'about.html' => $page('Example Studio', 'Meet the team'),
));
$assert('Meet the team' === ($spa['about.html'] ?? null), 'identical titles (an app that never updates its title) keep heading names', json_encode($spa));

$plain = $titles(array(
    'index.html' => $page('Welcome home', 'Welcome'),
    'about.html' => $page('Our story', 'Meet the team'),
));
$assert('Meet the team' === ($plain['about.html'] ?? null), 'titles without a shared site-name segment keep heading names', json_encode($plain));

$sharedHero = $titles(array(
    'index.html' => $page('Creative Studio', 'Artistry Unleashed'),
    'f/finding-your-voice/index.html' => $page('Finding Your Voice at Creative Studio', 'Artistry Unleashed'),
));
$assert('Finding Your Voice at Creative Studio' === ($sharedHero['f/finding-your-voice/index.html'] ?? null), 'a repeated homepage hero must not replace a distinct article document title', json_encode($sharedHero));

$unchangedTitle = $titles(array(
    'index.html' => $page('Creative Studio', 'Artistry Unleashed'),
    'about.html' => $page('Creative Studio', 'Artistry Unleashed'),
));
$assert('Artistry Unleashed' === ($unchangedTitle['about.html'] ?? null), 'a generic shared document title does not replace the author heading', json_encode($unchangedTitle));

// The reduced site from #3424, including both site-name edges and every
// supported separator. Repeated home titles must not outvote the site name.
foreach ( array('|', '-', '–', '—', '·') as $separator ) {
    foreach ( array('leading', 'trailing') as $edge ) {
        $documentTitle = static fn (string $name): string => 'leading' === $edge
            ? 'Jane Doe ' . $separator . ' ' . $name
            : $name . ' ' . $separator . ' Jane Doe';
        $homeTitle = $documentTitle('Home ' . $separator . ' Welcome');
        $files = array(
            'index.html' => $page($homeTitle, 'Welcome'),
            'about/index.html' => $page($documentTitle('About ' . $separator . ' My story'), 'About'),
            'blog/index.html' => '<title>' . $documentTitle('Blog ' . $separator . ' News') . '</title><main><h2>Blog</h2><h3><a href="../index.php/index-query-1.html">Opening night</a></h3><h3><a href="../index.php/index-query-2.html">Bronze casting</a></h3></main>',
            'index.php/index-query-1.html' => '<title>' . $homeTitle . '</title><header><h1>Jane Doe</h1></header><main><h3>Opening night</h3><h1>Later heading</h1></main>',
            'index.php/index-query-2.html' => '<title>' . $homeTitle . '</title><main><h3>Bronze casting</h3></main>',
        );
        $expected = array(
            'index.html' => 'Home ' . $separator . ' Welcome', // The entry owns its title; copies do not.
            'about/index.html' => 'About ' . $separator . ' My story',
            'blog/index.html' => 'Blog ' . $separator . ' News',
            'index.php/index-query-1.html' => 'Opening night',
            'index.php/index-query-2.html' => 'Bronze casting',
        );
        foreach ( array(false, true) as $withoutHeading ) {
            if ( $withoutHeading ) {
                $files['index.php/index-query-2.html'] = '<title>' . $homeTitle . '</title><header><h1>Jane Doe</h1></header><main><p>Body</p></main>';
            }
            $named = $titles($files);
            foreach ( $expected as $path => $expectedTitle ) {
                $assert($expectedTitle === ($named[$path] ?? null), "$edge $separator $path (heading absent: " . (int) $withoutHeading . ')', json_encode($named));
            }
        }
    }
}

foreach ( range(1, 6) as $level ) {
    $named = $titles(array(
        'index.html' => $page('Home', 'Welcome'),
        'first.html' => '<title>Shared article title</title><main><h' . $level . '>First article</h' . $level . '><h1>Later heading</h1></main>',
        'second.html' => '<title>Shared article title</title><main><h' . $level . '>Second article</h' . $level . '></main>',
    ));
    $assert('First article' === ($named['first.html'] ?? null), "a non-home shared title uses the first main heading at level $level", json_encode($named));
    $assert('Second article' === ($named['second.html'] ?? null), "each route owns its level $level heading", json_encode($named));
}

// Without a <main> landmark, the route's heading still names it ahead of
// generic inbound link text such as "Read more".
$named = $titles(array(
    'index.html' => '<title>Jane Doe - Home</title><body><header><h1>Jane Doe</h1></header><a href="post-1.html">Read more</a><a href="post-2.html">Read more</a></body>',
    'post-1.html' => '<title>Jane Doe - Home</title><body><header><h1>Jane Doe</h1><nav><h2>Menu</h2></nav></header><div class="content"><h3>Opening night</h3><p>Body</p></div><footer><h4>Contact</h4></footer></body>',
    'post-2.html' => '<title>Jane Doe - Home</title><body><header><h1>Jane Doe</h1></header><div><h3>Bronze casting</h3></div></body>',
));
$assert('Opening night' === ($named['post-1.html'] ?? null), 'a landmark-less route is named by its own heading, not chrome or inbound text', json_encode($named));
$assert('Bronze casting' === ($named['post-2.html'] ?? null), 'each landmark-less route owns its heading', json_encode($named));

// #2363: some routes spell the site name in another case, or carry only its
// first segment, beside the majority "Page | Site Name | Tagline" form.
$named = $titles(array(
    'index.html' => $page('Home | Andrea Salas | Social Designer', 'Welcome'),
    'heat.html' => $page('Extreme Heat | Andrea Salas | Social Designer', 'Heat'),
    'two.html' => $page('Project Two | Andrea Salas | Social Designer', 'Two'),
    'collection.html' => $page('Architectural Collection | andrea salas', 'Box 01'),
    'about.html' => $page('ABOUT my practice  | andrea salas', 'About'),
));
$assert('Architectural Collection' === ($named['collection.html'] ?? null), 'a lower-case partial site name is still cut, not replaced by the first heading', json_encode($named));
$assert('ABOUT my practice' === ($named['about.html'] ?? null), 'the variant site-name suffix is stripped', json_encode($named));

// #5237: a route whose title names the site without the shared separator
// ("About Acme") is still named by its page words, not its marketing heading.
$nav = '<nav><a href="/about/index.html">About</a><a href="/trade/index.html">Trade Information</a><a href="/collections/index.html">Collections</a></nav>';
$navPage = static fn (string $title, string $h1): string => '<!doctype html><html><head><title>' . $title . '</title></head><body><header>' . $nav . '</header><main><h1>' . $h1 . '</h1><p>Body</p></main></body></html>';
$named = $titles(array(
    'index.html' => $navPage('Acme — Porcelain', 'Tableware for hospitality'),
    'trade/index.html' => $navPage('Trade Information — Acme', 'Working with trade partners'),
    'collections/index.html' => $navPage('Collections — Acme', 'Our ranges'),
    'about/index.html' => $navPage('About Acme', 'Ceramic character, thoughtfully chosen.'),
));
foreach ( array(
    'trade/index.html' => 'Trade Information',
    'collections/index.html' => 'Collections',
    'about/index.html' => 'About',
) as $path => $expected ) {
    $assert($expected === ($named[$path] ?? null), $path . ' is named by its page words, not its heading', json_encode($named));
}

// #5270: repeated adjacent site-name segments must all be removed.
$issuePage = static fn (string $title, string $heading): string => '<!doctype html><html><head><title>' . $title . '</title><meta property="og:title" content="' . $heading . ' | Acme"></head><body><main><h1>' . $heading . '</h1><p>Body.</p></main></body></html>';
$issue = $titles(array(
    'index.html' => $issuePage('Acme | Codes and Tools for the Trades', 'Home'),
    'electrical/index.html' => $issuePage('Electrical | Acme | Acme', 'Electrical'),
    'plumbing/index.html' => $issuePage('Plumbing | Acme | Acme', 'Plumbing'),
    'about/index.html' => $issuePage('About Acme | Acme', 'About Acme'),
));
foreach ( array('electrical/index.html' => 'Electrical', 'plumbing/index.html' => 'Plumbing', 'about/index.html' => 'About Acme') as $path => $expected ) {
    $assert($expected === ($issue[$path] ?? null), "#5270 $path", json_encode($issue));
}

// #5394: section branding is corroborated by member titles and the index h1.
$sectionPage = static fn (string $title, string $heading): string => '<!doctype html><html><head><title>' . $title . '</title></head><body><header><a href="/">Acme</a></header><main><h1>' . $heading . '</h1><p>Body.</p></main></body></html>';
$sectionCases = array(
    'index.html' => array('Acme | Tools for builders', 'Tools for builders'),
    'tools/index.html' => array('Acme Tools | Field calculators | Acme', 'Acme Tools'),
    'tools/callback/index.html' => array('Callback Calculator | Acme Tools | Acme', 'Callback Calculator'),
    'tools/margin/index.html' => array('Margin Calculator | Acme Tools | Acme', 'Margin Calculator'),
    'guides/index.html' => array('Field Guides | Acme | Acme', 'Field Guides'),
    'about/index.html' => array('About | Acme', 'About'),
);
$files = array();
foreach ( $sectionCases as $path => [$title, $heading] ) {
    $files[$path] = $sectionPage($title, $heading);
}
$named = $titles($files);
foreach ( $sectionCases as $path => [$title, $expected] ) {
    $assert($expected === ($named[$path] ?? null), "#5394 $path", json_encode($named));
}

// Either corroboration signal suffices, but unrelated sections do not vote.
foreach ( array('members', 'index') as $signal ) {
    $files = array(
        'index.html' => $sectionPage('Home | Example', 'Home'),
        'about.html' => $sectionPage('About | Example', 'About'),
        'contact.html' => $sectionPage('Contact | Example', 'Contact'),
        'news.html' => $sectionPage('News | Example', 'News'),
        'tools/one/index.html' => $sectionPage('One | Workshop | Example', 'One'),
        'other/three/index.html' => $sectionPage('Three | Workshop | Example', 'Three'),
    );
    if ( 'members' === $signal ) {
        $files['tools/two/index.html'] = $sectionPage('Two | Workshop | Example', 'Two');
    } else {
        $files['tools/index.html'] = $sectionPage('Workshop | Calculators | Example', 'Workshop');
    }
    $named = $titles($files);
    $assert('One' === ($named['tools/one/index.html'] ?? null), "$signal alone corroborates section branding", json_encode($named));
    $assert('Three | Workshop' === ($named['other/three/index.html'] ?? null), 'another section does not corroborate branding', json_encode($named));
}

// Bare document titles ("About", no site-name segment) that the site's own
// links use as labels name their pages ahead of a marketing heading. The
// home twin and the linked page keep the label, invisible characters never
// reach a title, and a page-footer region (a `footer` class) is chrome.
$shell = static fn (string $main): string => '<div class="header"><a href="/home.html">Example Org</a><ul><li><a href="/home.html">Home</a></li><li><a href="/about.html">About</a></li><li><a href="/awards.html">Awards</a></li><li><a href="/contact.html">Contact</a></li></ul></div>'
    . '<div class="content">' . $main . '</div><div id="page-footer" class="page-footer footer"><h6>Copyright Example Org. All rights reserved.</h6></div>';
$bare = static fn (string $title, string $main): string => '<!doctype html><html><head><title>' . $title . '</title></head><body>' . $shell($main) . '</body></html>';
$named = $titles(array(
    'index.html' => $bare('Home', "<h5>Grounded in experience</h5><h1>\u{200B}Building stronger teams.</h1>"),
    'home.html' => $bare('Home', "<h5>Grounded in experience</h5><h1>\u{200B}Building stronger teams.</h1>"),
    'about.html' => $bare('About', '<h1>about our founder</h1><p>Body.</p>'),
    'contact.html' => $bare('Contact', "<h1>LET'S CONNECT</h1><p>Body.</p>"),
    'awards.html' => $bare('Awards', '<h2>What others are saying</h2><h1>AWARDS &amp; IMPACT</h1>'),
    'awards-2.html' => $bare('Awards', '<p>Body.</p>'),
    'story.html' => $bare('Our story', '<h1>Meet the team</h1>'),
));
foreach ( array(
    'index.html' => 'Home',
    'home.html' => 'Home',
    'about.html' => 'About',
    'contact.html' => 'Contact',
    'awards.html' => 'Awards',
    'awards-2.html' => 'Awards 2',
    'story.html' => 'Meet the team',
) as $path => $expected ) {
    $assert($expected === ($named[$path] ?? null), "link-label document title $path", json_encode($named, JSON_UNESCAPED_UNICODE));
}
$assert(!preg_match('/\x{200B}/u', implode('', $named)), 'titles carry no zero-width characters', json_encode($named));

// One inner page cannot form a majority, but a front page titled with the
// site name alone identifies that name at either edge of the inner title.
$headless = static fn (string $title): string => '<!doctype html><html><head><title>' . $title . '</title></head><body><main><h3>Lead in</h3><p>Body</p></main></body></html>';
foreach ( array('Example Studio - Pricing Plans', 'Pricing Plans | Example Studio') as $innerTitle ) {
    $named = $titles(array('index.html' => $headless('Example Studio'), 'services/pricing/index.html' => $headless($innerTitle)));
    $assert('Example Studio' === ($named['index.html'] ?? null), "the front page keeps the bare site name beside \"$innerTitle\"", json_encode($named));
    $assert('Pricing Plans' === ($named['services/pricing/index.html'] ?? null), "the front page's bare title is the site name in \"$innerTitle\"", json_encode($named));
}
$named = $titles(array('index.html' => $headless('Example Studio'), 'services/pricing/index.html' => $headless('Other Brand - Pricing Plans')));
$assert('Other Brand - Pricing Plans' === ($named['services/pricing/index.html'] ?? null), 'a leading segment other than the site name stays', json_encode($named));

// Routes titled like the front page carry only the site name, so the site's
// own menu names them ahead of a marketing heading. A route no menu links to
// keeps its heading, and a section link does not name the route.
$menu = static fn (string $title, string $h1): string => str_replace('<main>', '<header><nav><a href="/">Home</a><a href="/contact/#map">Find us</a><a href="/contact/">Contact</a><a href="gallery/">Gallery &amp; Press</a><a href="/caf%C3%A9/">Our Café</a></nav></header><main>', $page($title, $h1));
foreach ( array('', 'website/') as $root ) {
    $named = $titles(array(
        $root . 'index.html' => $menu('Example Studio', 'Welcome'),
        $root . 'contact/index.html' => $menu('Example Studio', 'Get in touch'),
        $root . 'gallery/index.html' => $page('Example Studio', 'Our best work'),
        $root . 'caf%C3%A9/index.html' => $page('Example Studio', 'Fresh coffee'),
        $root . 'thanks/index.html' => $page('Example Studio', 'Message sent'),
    ), $root . 'index.html');
    foreach ( array('contact/index.html' => 'Contact', 'gallery/index.html' => 'Gallery & Press', 'caf%C3%A9/index.html' => 'Our Café', 'thanks/index.html' => 'Message sent') as $path => $expected ) {
        $assert($expected === ($named[$root . $path] ?? null), "site-name title $root$path", json_encode($named, JSON_UNESCAPED_UNICODE));
    }
}

// Routes that share one title keep the page part of it when the site's links
// call the route that, or when the route has no heading of its own. A heading
// in the sidebar is not the route's own.
$albumPage = static fn (string $title, string $main): string => '<!doctype html><html><head><title>' . $title . ' - www.example.com</title></head><body>'
    . '<div class="top"><ul><li><a href="/index.html">Home</a></li><li><a href="/album.html">Garden Pictures</a></li><li><a href="/about.html">About</a></li></ul></div>'
    . '<div class="row"><div class="span9">' . $main . '</div><div class="span3"><div class="sidebar"><h4>Follow us</h4></div></div></div></body></html>';
$named = $titles(array(
    'index.html' => $albumPage('Home', '<h3>Welcome</h3>'),
    'home.html' => $albumPage('Home', '<p>Copy of the front page.</p>'),
    'about.html' => $albumPage('About', '<p>Body.</p>'),
    'album.html' => $albumPage('Garden Pictures', '<h3>A long line that describes the pictures below.</h3><a href="/album_1.html"><img src="1.jpg" alt=""></a>'),
    'album_1.html' => $albumPage('Garden Pictures', '<img src="1.jpg" alt="">'),
    'album_2.html' => $albumPage('Garden Pictures', '<img src="2.jpg" alt="">'),
    'album_3.html' => $albumPage('Garden Pictures', '<h2>Roses in June</h2><img src="3.jpg" alt="">'),
));
foreach ( array(
    'album.html' => 'Garden Pictures',
    'album_1.html' => 'Garden Pictures',
    'album_2.html' => 'Garden Pictures',
    'album_3.html' => 'Roses in June',
    'home.html' => 'Home',
) as $path => $expected ) {
    $assert($expected === ($named[$path] ?? null), "shared title with a site name $path", json_encode($named));
}

if ( $failures > 0 ) {
    fwrite(STDERR, "document title page names: {$failures} failed, {$passes} passed\n");
    exit(1);
}
echo "document title page names: {$passes} passed\n";
