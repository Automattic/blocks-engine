<?php
declare(strict_types=1);

/**
 * A current-link rule that repeats the colour every link already inherits adds
 * no paint, but restating it on Core's current link stops the text colour of
 * the menu or of a group around it from reaching that one link. A current
 * colour that differs from the inherited one, at rest or under a condition or
 * state of what is inherited, is real and stays.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

$routes = array('index.html' => array('/index.html', 'Home'), 'team/index.html' => array('/team/index.html', 'Team'), 'work/index.html' => array('/work/index.html', 'Work'));

/**
 * @param array<string, string> $routeCss Extra stylesheet text by route.
 * @param bool $list Whether the menu is a list whose item carries the state.
 * @return array{color: list<string>, border: bool} Colours other than `inherit` stated for the current link, and whether its border is.
 */
$compile = static function (string $css, array $routeCss = array(), bool $list = false) use ($routes): array {
    $files = array();
    foreach ($routes as $path => [, $title]) {
        $html = '<!doctype html><html><head><title>' . $title . '</title><style>' . $css . ($routeCss[$path] ?? '') . '</style></head><body><header><nav>';
        foreach ($routes as $target => [$href, $label]) {
            $state = $target === $path ? ' class="active"' : '';
            $current = $target === $path ? ' aria-current="page"' : '';
            $html .= $list ? '<li' . $state . '><a' . $current . ' href="' . $href . '">' . $label . '</a></li>' : '<a' . $state . $current . ' href="' . $href . '">' . $label . '</a>';
        }
        if ($list) $html = str_replace('<nav>', '<nav><ul>', $html) . '</ul>';
        $files[] = array('path' => 'website/' . $path, 'content' => $html . '</nav></header><main><h1>' . $title . '</h1><p>Body of ' . $title . '.</p></main></body></html>');
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    $output = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $plan['assets']));
    preg_match_all('/\[aria-current(?:="page")?\][^{},]*\{([^}]*)\}/', $output, $rules);
    $bodies = implode(';', $rules[1]);
    preg_match_all('/(?:^|;)color:([^;]+)/', $bodies, $colors);
    return array('color' => array_values(array_diff(array_unique($colors[1]), array('inherit'))), 'border' => str_contains($bodies, 'border-bottom-color:'));
};
$menu = ':root{--ink:#142e43}body{color:var(--ink)}a{color:inherit;text-decoration:none}nav{display:flex;gap:20px}nav a{padding:10px 0;border-bottom:2px solid transparent}';

foreach (array(
    'the token the page text uses' => 'nav a.active{color:var(--ink);border-color:#be9054}',
    'the same colour in another notation' => 'nav a.active{color:rgb(20,46,67);border-color:#be9054}',
    'the same colour beside a hover colour' => 'nav a:hover{color:#986b33}nav a.active{color:var(--ink);border-color:#be9054}',
) as $case => $rule) {
    $current = $compile($menu . $rule);
    $assert(array() === $current['color'], $case . ' is inherited, not restated: ' . json_encode($current));
    $assert($current['border'], $case . ' leaves the rest of the current state in place');
}

foreach (array(
    'a different colour' => array('nav a.active{color:#990000}', '#990000'),
    'a header that recolours its links' => array('header{color:#667788}nav a.active{color:var(--ink)}', '#142e43'),
    'a header a breakpoint recolours' => array('@media(max-width:600px){header{color:#ffffff}}nav a.active{color:var(--ink)}', '#142e43'),
    'a header its hover recolours' => array('header:hover{color:#ffffff}nav a.active{color:var(--ink)}', '#142e43'),
    'a token a breakpoint redefines' => array('@media(max-width:600px){:root{--ink:#ffffff}}nav a.active{color:#142e43}', '#142e43'),
) as $case => [$rule, $expected]) {
    $current = $compile($menu . $rule);
    $assert(str_contains(implode(' ', $current['color']), $expected), $case . ' keeps the current colour: ' . json_encode($current));
}

// What the current item itself passes down is part of its state, not what a
// resting link inherits.
$current = $compile($menu . 'nav ul{display:flex;list-style:none}nav li.active{color:#990000}nav li.active a{color:#990000}', array(), true);
$assert(str_contains(implode(' ', $current['color']), '#990000'), 'a colour the current item passes to its link is kept: ' . json_encode($current));

// The menu is shared, so one route whose header is another colour still needs it.
$current = $compile($menu . 'nav a.active{color:var(--ink)}', array('team/index.html' => 'header{color:#667788}'));
$assert(str_contains(implode(' ', $current['color']), '#142e43'), 'a route with another header colour keeps the current colour: ' . json_encode($current));

echo "navigation-current-item-inherited-colour: ok\n";
