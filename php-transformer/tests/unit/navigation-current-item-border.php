<?php
declare(strict_types=1);

/**
 * The current link's own border (a tab or underline drawn by the state class)
 * is part of what the current state adds to the resting link. The state class
 * is not carried to the shared menu, so the border has to reach Core's current
 * link through the current-item rule, side by side: only what differs from
 * rest is restated, and a side that paints in neither state is left alone.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

$routes = array('index.html' => array('/index.html', 'Home'), 'team/index.html' => array('/team/index.html', 'Team'), 'work/index.html' => array('/work/index.html', 'Work'));

/** @return array{border: array<string, string>, item: array<string, string>, links: list<string>} Border declarations of the current link and of its item, and the menu's items. */
$compile = static function (string $css, string $class = '') use ($routes): array {
    $files = array();
    foreach ($routes as $path => [, $title]) {
        $html = '<!doctype html><html><head><title>' . $title . '</title><style>' . $css . '</style></head><body><header><nav>';
        foreach ($routes as $target => [$href, $label]) {
            $html .= '<a class="' . trim($class . ($target === $path ? ' active" aria-current="page' : '')) . '" href="' . $href . '">' . $label . '</a>';
        }
        $files[] = array('path' => 'website/' . $path, 'content' => $html . '</nav></header><main><h1>' . $title . '</h1><p>Body of ' . $title . '.</p></main></body></html>');
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    $output = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $plan['assets']));
    $borders = static function (string $subject) use ($output): array {
        $border = array();
        preg_match_all('/\[aria-current="page"\]' . $subject . '\{([^}]*)\}/', $output, $rules);
        foreach ($rules[1] as $body) {
            preg_match_all('/(border[a-z-]*):([^;]+)/', $body, $declarations, PREG_SET_ORDER);
            foreach ($declarations as [, $property, $value]) $border[$property] = $value;
        }
        return $border;
    };
    preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/s', implode("\n", array_column($plan['menus'], 'block_markup')), $links);
    $classes = array_map(static fn (string $json): string => (string) (json_decode($json, true)['className'] ?? ''), $links[1]);
    return array('border' => $borders(''), 'item' => $borders('\)'), 'links' => $classes);
};
$is = static function (array $expected, array $actual, string $message) use ($assert): void {
    $matches = array_keys($expected) === array_keys($actual);
    foreach ($expected as $property => $value) $matches = $matches && str_contains($actual[$property], $value);
    $assert($matches, $message . ': ' . json_encode($actual));
};

$recoloured = $compile('nav{display:flex;gap:20px}nav a{padding:10px 0;color:#142e43;border-bottom:2px solid transparent}nav a.active{border-color:#be9054}');
$is(array('border-bottom-color' => '#be9054'), $recoloured['border'], 'the current link repaints the side its resting border reserves, and no other');
$assert(3 === count($recoloured['links']) && 1 === count(array_unique($recoloured['links'])), 'every item stays a native link resting in the same classes: ' . json_encode($recoloured['links']));

$added = $compile('nav{display:flex}nav a{color:#142e43}nav a.active{border-bottom:3px solid #be9054}');
$is(array('border-bottom-width' => '3px', 'border-bottom-style' => 'solid', 'border-bottom-color' => '#be9054'), $added['border'], 'a border only the current link has is carried whole');

$removed = $compile('nav{display:flex}nav a{color:#142e43;border-bottom:2px solid #ccc}nav a.active{border-bottom:none}');
$assert('none' === ($removed['border']['border-bottom-style'] ?? ''), 'a border the current link drops is dropped: ' . json_encode($removed['border']));

// Core renders a link's own class on its item, so that is the box that draws
// a resting border the class states.
$classed = $compile('nav{display:flex}.tab{color:#142e43;border-bottom:2px solid transparent}.tab.active{border-color:#be9054}', 'tab');
$is(array('border-bottom-color' => '#be9054'), $classed['item'], 'a class-owned resting border is recoloured on the item that draws it');
$redrawn = $compile('nav{display:flex}.tab{color:#142e43;border-bottom:2px solid #ccc}.tab.active{border-bottom:4px solid #be9054}', 'tab');
$is(array('border-bottom-width' => '4px', 'border-bottom-style' => 'solid', 'border-bottom-color' => '#be9054'), $redrawn['border'], 'a redrawn border is stated whole on the link');
$is(array('border-bottom-style' => 'none'), $redrawn['item'], 'the item stops drawing the resting border the link redraws');

$same = $compile('nav{display:flex}nav a{color:#142e43;border-bottom:2px solid #ccc}nav a.active{color:#990000}');
$is(array(), $same['border'], 'a border both states share is not restated');

echo "navigation-current-item-border: ok\n";
