<?php
declare(strict_types=1);

/**
 * #8268: a client router marks the served route's header link with extra
 * utilities (`text-primary font-semibold`) plus `aria-current="page"`. With
 * the capture's `rule_matches` table, `.text-primary` and `.font-semibold`
 * matched only that route's current link. Those tokens are route state, so
 * their selectors keep their authored text: the shared menu rests every item
 * identically, one header part serves every route, and the served route's
 * current item wears the added colour and weight again.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\RuleMatchSelectorCompilation;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

$css = '.text-sm{font-size:.875rem}.text-muted{color:#6b7280}.text-primary{color:#2f5d3a}.font-semibold{font-weight:600}.flex{display:flex}';
$routes = array('index.html' => array('/index.html', 'Home'), 'menu/index.html' => array('/menu/index.html', 'Menu'), 'about/index.html' => array('/about/index.html', 'About'));
$files = array();
foreach ($routes as $path => [, $title]) {
    $ids = array();
    $node = static function () use (&$ids): string {
        $ids[] = 'n' . count($ids);
        return ' data-blocks-engine-node-id="' . end($ids) . '"';
    };
    $matches = array_fill_keys(array('.text-sm', '.text-muted', '.text-primary', '.font-semibold', '.flex'), array());
    $html = '<!doctype html><html' . $node() . '><head' . $node() . '><title' . $node() . '>' . $title . '</title><style' . $node() . '>' . $css . '</style></head><body' . $node() . '><header' . $node() . '><nav class="flex"' . $node() . '>';
    $matches['.flex'][] = end($ids);
    foreach ($routes as $target => [$href, $label]) {
        $current = $target === $path;
        $attribute = $node();
        $matches['.text-sm'][] = $matches['.text-muted'][] = end($ids);
        if ($current) $matches['.text-primary'][] = $matches['.font-semibold'][] = end($ids);
        $html .= '<a class="text-sm text-muted' . ($current ? ' text-primary font-semibold' : '') . '" href="' . $href . '"' . ($current ? ' aria-current="page" data-status="active"' : '') . $attribute . '>' . $label . '</a>';
    }
    $html .= '</nav></header><main' . $node() . '><h1' . $node() . '>' . $title . '</h1><p' . $node() . '>Body of ' . $title . '.</p></main></body></html>';
    $nodes = array();
    foreach ($ids as $id) $nodes[$id] = array('children' => array(), 'viewports' => array('desktop' => array('border_box' => array('x' => 0, 'y' => 0, 'width' => 10, 'height' => 10), 'used_styles' => array())));
    $table = array('schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => array(array('owner' => 'n3', 'inline' => 0)), 'rules' => array(), 'viewports' => array('desktop' => array()));
    foreach (array_keys($matches) as $position => $selector) {
        $table['rules'][] = array('sheet' => 0, 'path' => array($position), 'selector' => $selector, 'selectors' => array(array('text' => $selector)));
        $table['viewports']['desktop'][] = array($matches[$selector]);
    }
    $files[] = array('path' => 'website/' . $path, 'content' => $html);
    $files[] = array('path' => 'website/box-tree/' . substr($path, 0, -strlen('.html')) . '.json', 'content' => (string) json_encode(array('schema' => BoxTree::SCHEMA, 'source_path' => 'website/' . $path, 'source_hash' => hash('sha256', $html), 'viewports' => array('desktop' => array('width' => 1440, 'height' => 900)), 'nodes' => $nodes, 'rule_matches' => $table)));
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];

$class = static fn (string $selector): string => RuleMatchSelectorCompilation::CLASS_PREFIX . substr(hash('sha256', $selector), 0, 10);
$markup = implode("\n", array_column($plan['menus'], 'block_markup'));
preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/s', $markup, $links);
$classNames = array();
foreach ($links[1] as $json) {
    $link = json_decode($json, true);
    $classNames[$link['label']] = (string) ($link['className'] ?? '');
}
$assert(array('Home', 'Menu', 'About') === array_keys($classNames), 'the menu holds the three links: ' . $markup);
foreach ($classNames as $label => $className) {
    foreach (array('.text-primary', '.font-semibold') as $selector) {
        $assert(! str_contains($className, $class($selector)) && ! str_contains($className, ltrim($selector, '.')), "{$label} does not carry {$selector}, the router's current state: {$className}");
    }
}
$sorted = array_map(static function (string $className): string {
    $tokens = preg_split('/\s+/', trim($className)) ?: array();
    sort($tokens);
    return implode(' ', $tokens);
}, $classNames);
$assert(1 === count(array_unique($sorted)), 'every item rests in the same classes: ' . json_encode($classNames));

$headers = array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area']);
$assert(1 === count($headers), 'one header part serves every route, got ' . count($headers));

$css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $plan['assets']));
$assert(1 === preg_match('/\[aria-current="page"\][^{]*\{([^}]*)\}/', $css, $rule), 'a current-item rule targets the served route\'s aria-current item');
$assert(str_contains($rule[1], 'font-weight:600'), 'the current item wears the router\'s added weight: ' . $rule[1]);
$assert(str_contains($rule[1], '#2f5d3a'), 'the current item wears the router\'s added colour: ' . $rule[1]);

echo "navigation-router-current-utilities-rule-match: ok\n";
