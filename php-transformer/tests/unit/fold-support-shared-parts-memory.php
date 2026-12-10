<?php
declare(strict_types=1);

/**
 * StylesheetScopes::foldSupport() proves each route with every template
 * part's markup appended, so a site's chrome is on every route. Parsing a
 * copy of that markup per route held one native DOM of it, and one list of
 * its tag, id and class keys, per route for the whole fold: on a real
 * 71-route import, about 1.7 GB. The fold must hold the shared markup once
 * and still match every route exactly as its whole document.
 *
 * Generated site: 40 routes, one deep header and footer with long class
 * lists. Measures the process's peak resident memory over one fold whose
 * support sheets need the match index.
 *
 * @blocks-engine-test own-process: it reads the process's peak resident memory.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\RouteSelectorMatchIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\StylesheetScopes;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
};
// ru_maxrss is bytes on macOS and kilobytes elsewhere.
$peak = static fn(): int => getrusage()['ru_maxrss'] * ('Darwin' === PHP_OS_FAMILY ? 1 : 1024);

// Captured chrome carries block comments and long inline styles, which a
// parsed copy holds but no selector key reads.
$classes = static fn(string $role, int $i): string => sprintf('chrome-%s-%d site-chrome-region', $role, $i);
$style = implode(';', array_map(static fn(int $n): string => sprintf('--site-chrome-layout-token-%02d:calc(1rem + %dpx)', $n, $n), range(1, 12)));
$nest = static function (string $role, int $depth, string $leaf) use ($classes, $style): string {
    $open = $close = '';
    for ($i = 0; $i < $depth; ++$i) {
        $open .= '<!-- wp:group {"className":"' . $classes($role, $i) . '"} --><div class="' . $classes($role, $i) . '" style="' . $style . '">';
        $close = '</div>' . $close;
    }
    return $open . $leaf . $close;
};
$links = '';
for ($i = 0; $i < 400; ++$i) $links .= '<!-- wp:navigation-link {"label":"Sample Page ' . $i . '","url":"/sample-page-' . $i . '/"} --><li class="' . $classes('item', $i) . '" style="' . $style . '"><a class="menu-link" href="/sample-page-' . $i . '/">Sample Page ' . $i . '</a></li><!-- /wp:navigation-link -->';
$parts = '<!-- wp:group {"tagName":"header"} -->' . $nest('header', 24, '<nav class="site-nav"><ul class="menu">' . $links . '</ul></nav>') . '<!-- /wp:group -->'
    . '<!-- wp:group {"tagName":"footer"} -->' . $nest('footer', 24, '<ul class="menu">' . $links . '</ul><p class="note">Sample footer</p>') . '<!-- /wp:group -->';

$routes = $documents = array();
for ($route = 0; $route < 40; ++$route) {
    $source = 'sample-' . $route . '/index.html';
    $routes[] = $source;
    $body = '';
    for ($i = 0; $i < 10; ++$i) $body .= '<section class="card card-' . $route . '-' . $i . '"><h2 class="card-title">Sample Post ' . $i . '</h2><p class="card-text">Sample text.</p></section>';
    $documents[$source] = array('source_path' => $source, 'canonical_block_markup' => '<main class="page">' . $body . '</main>', 'document_metadata' => array('body_attributes' => array('class' => 'page-' . $route)));
}
$sheet = static function (string $content, string $source = 'engine-support') {
    $target = 'assets/assets/css/' . ('engine-support' === $source ? 'engine-support-after-author-' : 'author-') . substr(hash('sha256', $content), 0, 16) . '.css';
    return array('source' => $source, 'kind' => 'css', 'content' => $content, 'scopes' => array(array('kind' => 'global')), 'stylesheet_placement' => 'after-author', 'source_path' => substr($target, 7), 'target_path' => $target);
};
// The second support sheet joins the first one's bundle only by moving
// ahead of the author sheet between them, which needs every route's
// footprints.
$input = array($sheet('.card-title{color:navy}'), $sheet('.menu-link{color:teal}', 'files'), $sheet('.note{margin:0}'));

gc_collect_cycles();
$before = $peak();
$output = StylesheetScopes::foldSupport($input, $documents, $routes, $parts);
$grown = ($peak() - $before) / 1048576;

$assert(array('.card-title{color:navy}.note{margin:0}', '.menu-link{color:teal}') === array_column($output, 'content'), 'Support that sets no common property with the author sheet on any route folds ahead of it: ' . json_encode(array_column($output, 'content')));
// One parsed copy of the parts per route measured about 155 MB here (PHP
// 8.6, macOS); one shared copy about 33 MB.
$budget = 80;
$assert($grown <= $budget, sprintf('Folding support over 40 routes that share their parts grew peak memory %.0f MB, over the %d MB budget', $grown, $budget));

// The shared tail is composed with each route, and every route still
// matches as its whole document: context that reaches across the seam,
// route attributes, and a route whose open element the parser closes
// around the shared markup.
$tail = "\n" . '<header class="bar"><p class="lead"></p><a class="link">Home</a></header><footer class="foot"><span class="x">Sample</span></footer>';
$cases = array(
    'plain.html' => array('markup' => '<main class="page"><p class="card">Sample</p></main>', 'body' => array('class' => 'home')),
    'open.html' => array('markup' => '<div class="wrap"><p class="card">Sample</p>', 'body' => array('class' => 'post')),
    'twin.html' => array('markup' => '<main class="page"><p class="card">Sample</p></main>', 'body' => array('class' => 'home')),
    'bare.html' => array('markup' => '<aside class="side"></aside>', 'html' => array('lang' => 'en')),
);
$whole = array();
foreach ($cases as $owner => $case) {
    $whole[$owner] = HtmlSerialization::parseDocument('<html><body>' . $case['markup'] . $tail . '</body></html>');
    foreach (array('html', 'body') as $tag) foreach ($case[$tag] ?? array() as $name => $value) $whole[$owner]->getElementsByTagName($tag)->item(0)->setAttribute($name, $value);
}
$composed = RouteSelectorMatchIndex::withSharedTail($cases, $tail);
$expected = new RouteSelectorMatchIndex($whole);
$arms = array('.x', '.home .x', 'body.post .bar', '.wrap .foot', 'main + header', 'aside ~ footer .x', '.page ~ .bar a', 'header:first-child', 'header:nth-child(2)', 'p:empty', '.lead:empty', 'body:has(.wrap) .x', '.card:last-child', ':root[lang] .link', 'main:has(+ header)', '.side:only-child', '*');
foreach (array('plain.html', 'open.html', 'bare.html', 'plain.html', 'twin.html', 'open.html') as $owner) {
    foreach ($arms as $arm) {
        $assert($expected->matchedElements($arm, $owner) === $composed->matchedElements($arm, $owner), sprintf('A route composed with the shared tail matches %s as its whole document on %s: %s', $arm, $owner, json_encode($composed->matchedElements($arm, $owner))));
        $assert($expected->inertOutside($arm, array($owner => true)) === $composed->inertOutside($arm, array($owner => true)), sprintf('A composed route proves %s inert as its whole document on %s', $arm, $owner));
    }
}

fwrite(STDOUT, sprintf("Fold support shared parts passed: peak memory grew %.0f MB over 40 routes\n", $grown));
