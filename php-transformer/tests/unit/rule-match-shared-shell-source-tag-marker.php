<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\RuleMatchSelectorCompilation;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;

// Two routes share one header, each linking the home page's sections its own
// way. The about page compiled `.site-header nav` to a
// rule-match class; the home page's capture refused it, so home keeps the
// authored selector, which reaches the converted menu through the source-nav
// marker. The one shared part must carry both, or home loses the menu's gap.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$files = array('style.css' => '.site-header nav{flex-wrap:wrap;align-items:center;justify-content:flex-end;gap:4px clamp(10px,2vw,30px)}.site-header nav{display:flex}@media(max-width:450px){.site-header nav{gap:4px 9px}}');
foreach (array('index.html' => array('Home', true), 'about/index.html' => array('About', false)) as $path => [$title, $refused]) {
    $html = '<!doctype html><html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><title>' . $title . '</title><link rel="stylesheet" href="/style.css" data-blocks-engine-node-id="s"></head>'
        . '<body data-blocks-engine-node-id="b"><header class="site-header" data-blocks-engine-node-id="hr"><a class="logo" href="/" data-blocks-engine-node-id="lg">Example Shop</a>'
        . '<nav aria-label="Main" data-blocks-engine-node-id="n"><a href="' . ($refused ? '' : '/index.html') . '#services" data-blocks-engine-node-id="a1">Services</a><a href="' . ($refused ? '' : '/index.html') . '#work" data-blocks-engine-node-id="a2">Work</a><a' . ($refused ? '' : ' aria-current="page"') . ' href="/about/index.html" data-blocks-engine-node-id="a3">About</a></nav></header>'
        . '<main data-blocks-engine-node-id="mn"><h1 data-blocks-engine-node-id="t">' . $title . '</h1><p data-blocks-engine-node-id="p">' . $title . ' copy.</p></main></body></html>';
    $files[$path] = $html;
    $sidecar = box_tree_fixture_sidecar($path, $html, array_fill_keys(array('h', 'hd', 's', 'b', 'hr', 'lg', 'n', 'a1', 'a2', 'a3', 'mn', 't', 'p'), array()));
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $rule = static fn(int ...$path): array => array('sheet' => 0, 'path' => $path, 'selector' => '.site-header nav', 'selectors' => array(array('text' => '.site-header nav') + ($refused ? array('unmatched_reason' => 'unsupported') : array())));
    $matches = array(array(array('n')));
    $tree['rule_matches'] = array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array(array('owner' => 's', 'href' => '/style.css')),
        'rules' => array($rule(0)),
        'viewports' => array('desktop' => $matches, 'mobile' => $matches),
    );
    $files[$sidecar['path']] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(1 === count($headers), 'Both routes share one header part, got ' . count($headers) . '.');
$assert(1 === preg_match('/<!-- wp:navigation (\{.*?\}) \/?-->/', $headers[0]['canonical_block_markup'], $navigation), 'The shared header holds one native navigation.');
$classes = preg_split('/\s+/', json_decode($navigation[1], true)['className'] ?? '') ?: array();
$css = implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null)), 'content'));
$assert(0 < preg_match_all('/([^{}]*)\{[^{}]*gap:4px clamp[^{}]*\}/', $css, $rules), 'The authored gap rule is emitted.');
$selectors = implode(',', $rules[1]);
$assert(array() !== array_filter($classes, static fn(string $class): bool => str_starts_with($class, RuleMatchSelectorCompilation::CLASS_PREFIX) && str_contains($selectors, '.' . $class)), 'The shared menu carries the class the compiled route selects.');
$assert(1 === preg_match('/\.site-header :where\(\.([\w-]+)\)/', $selectors, $marker), 'The refusing route keeps the authored selector: ' . $selectors);
$assert(in_array($marker[1], $classes, true), 'The shared menu carries ' . $marker[1] . ', which the refusing route selects; got ' . implode(' ', $classes) . '.');

// Block JSON and saved HTML gain the marker together, folded wrappers
// included; every other byte of either copy stays.
$marker = 'blocks-engine-source-nav-0123456789ab-0';
$copy = static fn(string $class): string => '<!-- wp:group {"tagName":"nav","metadata":{}' . ('' === $class ? '' : ',"className":"' . $class . '"') . '} --><nav class="' . trim('wp-block-group ' . $class) . '"><p>1 > 0 &amp; true</p></nav><!-- /wp:group -->'
    . '<!-- wp:example/layout-shell {"wrappers":[{"tagName":"nav","attributes":{"class":"' . trim('menu ' . $class) . '"}}]} --><nav class="' . trim('menu ' . $class) . '"></nav><!-- /wp:example/layout-shell -->';
$shared = ChromeIdentity::sharingSourceTagMarkers(array('plain' => $copy(''), 'marked' => $copy($marker), 'other' => '<p>Other</p>'));
$assert($copy($marker) === $shared['plain'], 'The plain copy gains the marker in block JSON and HTML: ' . $shared['plain']);
$assert($copy($marker) === $shared['marked'], 'The marked copy is unchanged.');
$assert('<p>Other</p>' === $shared['other'], 'A copy of another shape is unchanged.');
$control = 'blocks-engine-control-0123456789ab-0';
$assert($copy('') === ChromeIdentity::sharingSourceTagMarkers(array($copy(''), $copy($control)))[0], 'Per-element markers stay with their own copy.');
echo "rule-match-shared-shell-source-tag-marker: ok\n";
