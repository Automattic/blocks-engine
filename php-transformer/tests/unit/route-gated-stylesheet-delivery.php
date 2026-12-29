<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// Route-variant projection gates a shared sheet's rules on root route
// classes. Every route links the sheet, so a route must not download the
// arms gated on other routes' classes (issue #6145, theme_css_weight): each
// route loads only arms its root can match, and matches what the source
// sheet matches there.
// A `calc()` a browser might drop overrides no earlier rule, so all 80 ship.
$css = 'p{--sample-text:1}';
$rules = array();
for ($i = 0; $i < 80; ++$i) {
    foreach (array('listing', 'detail') as $variant) {
        $rules[$variant][] = $rule = '--sample-' . $variant . '-' . $i . ':' . $i . ';padding-bottom:calc(' . ($i + 1) . 'px)';
        $css .= 'body.tweak-' . $variant . ' .foo{' . $rule . '}';
    }
}
$files = array('site.css' => $css);
for ($i = 0; $i < 6; ++$i) {
    $files['page-' . $i . '.html'] = '<html><head><title>Page ' . $i . '</title><link rel="stylesheet" href="/site.css"></head><body class="tweak-' . ($i % 2 ? 'detail' : 'listing') . '"><main><nav><ul><li class="foo"><a href="/page-0.html">Page ' . $i . '</a></li></ul></nav><p>Text of page ' . $i . '</p></main></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'page-0.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$byTarget = array_column($plan['assets'], null, 'target_path');
$shared = array_values(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind'] && str_contains($asset['source_path'], 'site') && str_contains((string) ($asset['content'] ?? ''), '--sample-') && !empty($asset['stylesheet_instances'])));
$assert(1 === count($shared), 'Fixture keeps one shared author sheet');
$shared = $shared[0];
$assert(6 === count(array_diff_key($shared['stylesheet_deliveries'] ?? array(), array(RouteStylesheetDeliveries::UNOWNED_VIEW => true))), 'Fixture delivers every route its own copy');

$armsMatching = static function (string $stylesheet, DOMElement $element): array {
    $matched = array();
    (new CssStylesheetTransformer())->visitStyleRules($stylesheet, static function (string $selector, string $body) use (&$matched, $element): void {
        foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
            $parsed = CssSelectorMatcher::parse(trim($arm));
            if ($parsed['supported'] && CssSelectorMatcher::matches($element, $parsed)['matches']) $matched[] = $body;
        }
    });
    sort($matched);
    return array_values(array_unique($matched));
};

foreach ($plan['pages'] as $page) {
    if (!preg_match('/^page-\d+\.html$/', $page['source_path'])) continue;
    $roots = preg_split('/\s+/', trim($page['document_metadata']['root_attributes']['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
    $loaded = '';
    foreach (ThemeBootstrap::documentStylesheets($plan, $page['source_path']) as $sheet) {
        $asset = $byTarget[$sheet['target_path']] ?? null;
        if (null !== $asset && str_contains((string) ($asset['content'] ?? ''), '--sample-')) $loaded .= $asset['content'];
    }
    $assert('' !== $loaded, $page['source_path'] . ': the route loads the author sheet');
    preg_match_all('/(?<![\w-])(be-rs?-[0-9a-f]+)/', $loaded, $named);
    $foreign = array_diff(array_unique($named[1]), $roots);
    $assert(array() === $foreign, $page['source_path'] . ': the route loads no arm gated on another route: ' . implode(' ', $foreign));

    // Same cascade on this route: every declaration the source sheet applies
    // to the route's item is applied by what the route loads, and no other.
    $dom = new DOMDocument();
    $dom->loadHTML('<html><body><nav><ul><li class="foo"></li></ul></nav></body></html>');
    foreach (array('html' => 'root_attributes', 'body' => 'body_attributes') as $tag => $key) {
        foreach ($page['document_metadata'][$key] as $name => $value) $dom->getElementsByTagName($tag)->item(0)->setAttribute($name, $value);
    }
    preg_match('/wp:navigation (\{.*?\}) \/-->/', $page['canonical_block_markup'], $block);
    $nav = $dom->getElementsByTagName('nav')->item(0);
    $attributes = json_decode($block[1], true);
    $nav->setAttribute('class', 'wp-block-navigation ' . $attributes['className']);
    preg_match('/wp:navigation-link (\{.*?\}) \/-->/', array_column($plan['menus'], 'block_markup', 'token')[preg_replace('/^.*:|\}\}$/', '', $attributes['ref'])], $link);
    $dom->getElementsByTagName('ul')->item(0)->setAttribute('class', 'wp-block-navigation__container');
    $item = $dom->getElementsByTagName('li')->item(0);
    $item->setAttribute('class', 'wp-block-navigation-item foo ' . json_decode($link[1], true)['className']);
    $expected = $rules[str_contains($page['document_metadata']['body_attributes']['class'], 'detail') ? 'detail' : 'listing'];
    sort($expected);
    $assert($expected === $armsMatching($loaded, $item), $page['source_path'] . ': the route matches what the source sheet matches');
}

// A view no captured route owns (a page made after the import, a plugin's
// page) loads the shared sheet itself. It carries no route's own class, so
// it must not download the arms gated on one, only the rest of the sheet.
preg_match_all('/(?<![\w-])be-rs?-[0-9a-f]+/', $shared['content'], $gates);
$assert(array() === $gates[0], 'A view no route owns downloads no arm gated on a route: ' . implode(' ', array_unique($gates[0])));
$assert(str_contains($shared['content'], '--sample-text'), 'A view no route owns keeps the styles of its text');
echo "Route-gated stylesheet delivery passed\n";
