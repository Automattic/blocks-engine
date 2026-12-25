<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ShellExtraction;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

// A page without a page heading or a main landmark cannot prove where its
// content starts. When it leads with the same shared header reference as a
// route that can, that route's frame proves the boundary for it too.
$reference = '<!-- wp:template-part {"slug":"header","area":"header","tagName":"div"} /-->';
$group = static fn(string $class, string $inner, string $tag = 'div'): string => '<!-- wp:group {"tagName":"' . $tag . '","className":"' . $class . '"} --><' . $tag . ' class="wp-block-group ' . $class . '">' . $inner . '</' . $tag . '><!-- /wp:group -->';
$paragraph = static fn(string $text): string => '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
$heading = static fn(string $text): string => '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">' . $text . '</h1><!-- /wp:heading -->';
$row = static fn(string $slug, string $markup, string $type = 'page'): array => array('source_path' => $slug . '.html', 'slug' => $slug, 'post_type' => $type, 'route' => array('path' => '/' . $slug), 'entrypoint' => 'index' === $slug, 'canonical_block_markup' => $markup, 'metadata' => array());
$parts = array(array('slug' => 'header', 'area' => 'header', 'placement' => array('kind' => 'inline_shared_shell', 'source_paths' => array()), 'canonical_block_markup' => $group('masthead', $paragraph('Harbor'), 'header')));
$hoist = static function (array $rows, array $declarations = array(), array $archives = array()) use ($parts): array {
    $result = (new ShellExtraction(new RouteLinks('', '', array(), array(), null, array(), array())))->hoistInlineShellFrames($rows, $parts, $declarations, array(), $archives);
    return array('frames' => $result['frames'], 'pages' => array_column($result['pages'], null, 'slug'));
};

$body = $group('translation', $paragraph('Plain title') . $paragraph('Plain body.'));
$trailing = $group('related', $paragraph('Trailing block.'));
$proven = array($row('index', $reference . $heading('Home') . $paragraph('Home body.')), $row('about', $reference . $group('entry', $heading('About'))));
foreach (array('page', 'post') as $type) {
    $result = $hoist(array_merge(array($row('plain', $reference . $body . $trailing, $type)), $proven));
    $assert($body . $trailing === $result['pages']['plain']['canonical_block_markup'], "{$type}: the header leaves the content and the trailing blocks stay: " . $result['pages']['plain']['canonical_block_markup']);
    $assert(WordPressSitePlan::contentHash($body . $trailing) === $result['pages']['plain']['content_hash'], "{$type}: the content hash follows the content.");
    $frame = $result['frames']['page' === $type ? 'page' : 'single'] ?? array();
    $assert($reference === ($frame['opening'] ?? null) && '' === ($frame['closing'] ?? null), "{$type}: the ordinary template carries the header.");
    $assert(!isset($result['frames']['page-plain']) && !isset($result['pages']['plain']['route_template']), "{$type}: the route needs no template of its own.");
}

// A main landmark on the other route proves the frame as a heading does.
$byMain = $hoist(array($row('about', $reference . $group('content', $paragraph('About body.'), 'main')), $row('plain', $reference . $body)));
$assert($body === $byMain['pages']['plain']['canonical_block_markup'], 'A main landmark on another route proves the frame.');

// Everything else keeps its chrome in place.
$other = '<!-- wp:template-part {"slug":"header","area":"header","tagName":"div","className":"compact"} /-->';
$plan = static fn(string $markup): array => array_merge($proven, array($row('plain', $markup)));
$binding = static fn(string $search): array => array(array('payload' => array('schema' => 'test/v1', 'entities' => array(array('bindings' => array(array('source_path' => 'plain.html', 'search_block_markup' => $search)))))));
$device = static fn(string $name): string => '<!-- wp:group {"metadata":{"data-blocks-engine-device-document":"' . $name . '"}} --><div class="wp-block-group">' . $paragraph($name) . '</div><!-- /wp:group -->';
foreach (array(
    'a different header reference' => array($plan($other . $body)),
    'a block before the header' => array($plan($paragraph('Notice') . $reference . $body)),
    'a header inside a wrapper' => array(array($row('index', $group('app', $reference . $heading('Home'))), $row('about', $group('outer', $reference . $heading('About'))), $row('plain', $group('app', $reference . $body)))),
    'a second header reference' => array($plan($reference . $body . $reference)),
    'another template part in the content' => array($plan($reference . $body . '<!-- wp:template-part {"slug":"promo"} /-->')),
    'a header with no content after it' => array($plan($reference)),
    'a runtime binding in the header reference' => array($plan($reference . $body), $binding($reference)),
    'a native archive' => array($plan($reference . $body), array(), array('plain.html')),
    'no proven route' => array(array($row('index', $reference . $paragraph('Home') . $reference), $row('plain', $reference . $body))),
    'proof only on a native archive' => array(array($row('about', $reference . $heading('About')), $row('index', $paragraph('Home')), $row('plain', $reference . $body)), array(), array('about.html')),
) as $case => $arguments) {
    $before = array_column($arguments[0], 'canonical_block_markup', 'slug')['plain'];
    $after = $hoist(...$arguments)['pages']['plain']['canonical_block_markup'];
    $assert($before === $after, "{$case}: the page keeps its chrome: {$after}");
}
$bound = $hoist($plan($reference . $body), $binding($body));
$assert($body === $bound['pages']['plain']['canonical_block_markup'], 'A runtime binding in the content does not hold the header there.');

// Compiled: a site with two header designs references each in place, bare at
// the top level of every route.
$document = static function (string $title, string $content, string $brand): string {
    $bar = 'Harbor' === $brand
        ? '<div class="utility"><a href="tel:+15550100">555-0100</a></div><div class="banner"><a href="index.html">Harbor</a><nav><a href="index.html">Home</a><a href="about.html">About</a></nav></div>'
        : '<div class="studiobar"><a href="studio.html">Harbor Studio</a><nav><a href="studio.html">Studio</a><a href="press.html">Press</a></nav></div>';
    return '<!doctype html><html><head><title>' . $title . '</title><style>.utility{background:#123}.banner,.studiobar{display:flex;padding:16px}.colophon{background:#eee}</style></head><body>' . $bar . $content . '<footer class="colophon"><p>1 Shore Road</p></footer></body></html>';
};
$entry = static fn(string $title): string => '<div class="entry"><h1>' . $title . '</h1><p>' . $title . ' body copy.</p></div>';
$plain = static fn(string $title): string => '<div class="translation"><p>' . $title . ' title</p><p>' . $title . ' body copy.</p></div><div class="related"><p>' . $title . ' trailing block.</p></div>';
$file = static fn(string $path, string $title, string $content, string $brand = 'Harbor', string $type = 'page'): array => array('path' => $path . '.html', 'content' => $document($title, $content, $brand), 'metadata' => array('post_type' => $type));
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    $file('index', 'Home', $entry('Home')), $file('about', 'About', $entry('About')), $file('visit', 'Visit', $entry('Visit')),
    $file('plain', 'Plain', $plain('Plain')), $file('note', 'Note', $plain('Note'), 'Harbor', 'post'),
    $file('studio', 'Studio', $entry('Studio'), 'Studio'), $file('press', 'Press', $entry('Press'), 'Studio'),
)))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($compiled);
$kinds = array_map(static fn(array $part): string => $part['placement']['kind'], array_filter($compiled['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(array('inline_shared_shell') === array_values(array_unique($kinds)) && 2 === count($kinds), 'Both header designs are in-place parts: ' . json_encode(array_values($kinds)));
$templates = ThemeTemplates::rendered($compiled);
$pages = array_column($compiled['pages'], 'canonical_block_markup', 'slug');
foreach (array('plain' => 'Plain', 'note' => 'Note') as $slug => $title) {
    $assert(!str_contains($pages[$slug], 'wp:template-part') && str_contains($pages[$slug], $title . ' trailing block.'), "{$slug}: the compiled content holds its own blocks and no header: " . $pages[$slug]);
}
$assert(!isset($templates['page-plain']) && 1 === substr_count($templates['page'] ?? '', '"area":"header"'), 'The compiled page uses the ordinary page template: ' . implode(', ', array_keys($templates)));

echo "leading-header-frame-proven-by-other-routes: ok\n";
