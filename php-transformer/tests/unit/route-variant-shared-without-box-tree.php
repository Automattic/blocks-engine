<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\UncompiledRouteCopy;

// Product pages built from one page template carry their own header and
// footer, the same on each. The capture recorded a box tree for one of them
// and derived the others from it, so only that one compiles its selectors and
// proves that the unstyled footer wrapper folds into its child. The source is
// the same chrome: one header, one footer and one page template serve all.
$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void { if (!$condition) $failures[] = $message; };
$css = '.site-header{background:#222;padding:12px}.offer-header{background:#eee;padding:20px;display:flex}.rc{max-width:900px;margin-left:auto;margin-right:auto;padding:20px 60px;position:relative;z-index:1}.footer-bottom{display:flex;justify-content:space-between;align-items:center}.page-wrapper{overflow:hidden}@media (max-width:600px){.rc{padding:10px 20px}}';
$files = array('style.css' => $css);
$document = static fn(string $title, string $body): string => '<!doctype html><html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><title>' . $title . '</title><link rel="stylesheet" href="/style.css" data-blocks-engine-node-id="s"></head><body data-blocks-engine-node-id="b">' . $body . '</body></html>';
foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'contact/index.html' => 'Contact', 'terms/index.html' => 'Terms', 'privacy/index.html' => 'Privacy') as $path => $title) {
    $files[$path] = $document($title, '<header class="site-header"><a href="/">Example Shop</a><a href="/about/">About</a></header><main><h1>' . $title . '</h1><p>' . $title . ' copy.</p></main><footer><p>Example Shop, Main Street 1</p></footer>');
}
foreach (array('alpha' => true, 'beta' => false, 'gamma' => false) as $slug => $captured) {
    $path = 'offers/' . $slug . '/index.html';
    $files[$path] = $document(ucfirst($slug), '<div class="page-wrapper" data-blocks-engine-node-id="pw"><header class="offer-header" data-blocks-engine-node-id="hr"><a href="/" data-blocks-engine-node-id="lg">Example Shop</a><a href="/offers/" data-blocks-engine-node-id="of">All offers</a></header>'
        . '<main data-blocks-engine-node-id="mn"><h1 data-blocks-engine-node-id="t">' . ucfirst($slug) . '</h1><p data-blocks-engine-node-id="p">' . $slug . ' copy.</p></main>'
        . '<footer class="footer" data-blocks-engine-node-id="f"><div class="rc" data-blocks-engine-node-id="rc"><div class="footer-wrap" data-blocks-engine-node-id="fw"><div class="footer-bottom" data-blocks-engine-node-id="fb"><p data-blocks-engine-node-id="f1">Example Shop offers</p><p data-blocks-engine-node-id="f2">Main Street 1</p></div></div></div></footer></div>');
    if (!$captured) continue;
    $sidecar = box_tree_fixture_sidecar($path, $files[$path], array_fill_keys(array('h', 'hd', 's', 'b', 'pw', 'hr', 'lg', 'of', 'mn', 't', 'p', 'f', 'rc', 'fw', 'fb', 'f1', 'f2'), array()));
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $rules = array(1 => array('.offer-header', 'hr'), 2 => array('.rc', 'rc'), 3 => array('.footer-bottom', 'fb'), 4 => array('.page-wrapper', 'pw'));
    $matches = array_map(static fn(array $rule): array => array(array($rule[1])), array_values($rules));
    $tree['rule_matches'] = array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array(array('owner' => 's', 'href' => '/style.css')),
        'rules' => array_map(static fn(int $position, array $rule): array => array('sheet' => 0, 'path' => array($position), 'selector' => $rule[0], 'selectors' => array(array('text' => $rule[0]))), array_keys($rules), $rules),
        'viewports' => array('desktop' => $matches, 'mobile' => $matches),
    );
    $files[$sidecar['path']] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
foreach (array('header', 'footer') as $area) {
    $variants = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => $area === $part['area'] && $area !== $part['slug']));
    $assert(1 === count($variants), "One {$area} variant serves the offer pages, got " . count($variants) . '.');
    $assert(UncompiledRouteCopy::isCompiled($variants[0]['canonical_block_markup'] ?? ''), "The {$area} variant is the compiled copy.");
    $assert(3 === count($variants[0]['provenance']['sources'] ?? array()), "The {$area} variant names all three offer pages as sources.");
}
$assigned = array();
foreach ($plan['pages'] as $page) if (str_starts_with($page['source_path'], 'offers/')) $assigned[$page['route_template'] ?? ''] = true;
$assert(1 === count($assigned) && !isset($assigned['']), 'The offer pages share one template, got ' . implode(', ', array_keys($assigned)) . '.');
$template = array_values(array_filter($plan['templates'], static fn(array $row): bool => isset($assigned[$row['slug']])))[0] ?? array();
$assert(UncompiledRouteCopy::isCompiled($template['canonical_block_markup'] ?? ''), 'The shared template is the compiled copy.');
$assert(($template['content_hash'] ?? '') === hash('sha256', $template['canonical_block_markup'] ?? ''), 'The shared template hash follows its markup.');

// Which copies pair, without a compile.
$group = static fn(string $class, string $inner): string => '<!-- wp:group {"className":"' . $class . '"} --><div class="wp-block-group ' . $class . '">' . $inner . '</div><!-- /wp:group -->';
$text = '<!-- wp:paragraph --><p>Example</p><!-- /wp:paragraph -->';
$match = BoxTree::RULE_MATCH_CLASS_PREFIX . 'aaaaaaaaaa';
$plain = $group('rc wrap', $group('bottom', $text));
$compiled = $group('rc ' . $match, $group('wrap bottom', $text));
$inventory = array('classes' => array('rc' => true, 'bottom' => true), 'class_patterns' => array(), 'markers' => array());
$assert($compiled === UncompiledRouteCopy::serving($plain, $compiled, $inventory), 'An unstyled wrapper class folded the other way is the same chrome.');
$assert($compiled === UncompiledRouteCopy::serving($compiled, $plain, $inventory), 'The order of the copies does not matter.');
$assert(null === UncompiledRouteCopy::serving($plain, $compiled, array('classes' => $inventory['classes'] + array('wrap' => true)) + $inventory), 'A styled class on another box is another design.');
$assert(null === UncompiledRouteCopy::serving($plain, $compiled, array('class_patterns' => array('wra')) + $inventory), 'A class an attribute selector can read is styled.');
$assert(null === UncompiledRouteCopy::serving($plain, str_replace('Example', 'Other', $compiled), $inventory), 'Different text stays apart.');
$assert(null === UncompiledRouteCopy::serving($plain, $group('rc ' . $match, $group('wrap bottom', $text) . $text), $inventory), 'Different structure stays apart.');
$assert(null === UncompiledRouteCopy::serving($group('rc ' . $match . ' wrap', $group('bottom', $text)), $compiled, $inventory), 'Two compiled copies stay apart.');
$subject = \Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker::subjectClassClass(BoxTree::RULE_MATCH_CLASS_PREFIX . 'bbbbbbbbbb');
$carrier = $group('rc ' . $match, $group($subject, $text));
$bare = '<!-- wp:group --><div class="wp-block-group">' . $text . '</div><!-- /wp:group -->';
$assert($carrier === UncompiledRouteCopy::serving($group('rc', $bare), $carrier, array('classes' => $inventory['classes'] + array(BoxTree::RULE_MATCH_CLASS_PREFIX . 'bbbbbbbbbb' => true)) + $inventory), 'A hashed copy of a rule-match class is compilation, not design.');
$assert(null === UncompiledRouteCopy::serving($group('rc', $bare), $carrier, $inventory), 'A hashed copy of any other class is design.');
$semantic = 'blocks-engine-semantic-0123456789ab-0';
$paint = 'blocks-engine-navigation-box-0123456789ab-0';
$styled = array('markers' => array($semantic => true, $paint => true)) + $inventory;
$served = (string) UncompiledRouteCopy::serving($group('rc ' . $semantic, $text), $group('rc ' . $match, $text), $styled);
$assert(2 === substr_count($served, $semantic) && 2 === substr_count($served, $match), 'The served copy also wears the uncompiled one\'s styled semantic marker.');
$assert(null === UncompiledRouteCopy::serving($group('rc ' . $paint, $text), $group('rc ' . $match, $text), $styled), 'A marker carrying one route\'s rules keeps the copies apart.');

if (array() !== $failures) { fwrite(STDERR, implode(PHP_EOL, array_map(static fn(string $failure): string => 'FAIL: ' . $failure, $failures)) . PHP_EOL); exit(1); }
echo "route-variant-shared-without-box-tree: ok\n";
