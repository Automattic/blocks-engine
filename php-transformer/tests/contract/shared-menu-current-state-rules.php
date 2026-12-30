<?php
declare(strict_types=1);

/**
 * Pages that mark different menu items as current share one header. The rules
 * that style the menu's other items carry a "not the current item" guard, and
 * every page that shows the header needs them, whichever page wrote them.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

$css = '@media print{a:not(.button){text-decoration:underline}}.toggle:after{content:"v"}';
$pages = array('' => 'Home', 'team' => 'Team', 'prices' => 'Prices', 'contact' => 'Contact');
$files = array(array('path' => 'website/style.css', 'content' => $css));
foreach ($pages as $slug => $title) {
    $item = static fn (string $target, string $label, string $class = 'link'): string => '<li' . ($target === $slug ? ' class="entry active"' : '') . '><a class="' . $class . '" href="/' . $target . '/index.html">' . $label . '</a></li>';
    $files[] = array('path' => 'website/' . ltrim($slug . '/index.html', '/'), 'content' => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<nav class="bar"><div><div><ul><li><a class="link toggle" href="/work/index.html">Work</a></li>'
        . '<li><a class="link toggle" href="/talks/index.html">Talks</a></li>' . $item('prices', 'Prices') . $item('contact', 'Contact', 'link phone') . '</ul></div></div></nav>'
        . '<main><h1>' . $title . '</h1><p>Text of ' . $title . '.</p></main></body></html>');
}
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'] ?? array();
$header = '';
foreach ($plan['template_parts'] ?? array() as $part) {
    if ('header' === ($part['slug'] ?? '')) $header = (string) json_encode($part);
}
$css = implode('', array_column(array_filter($plan['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$failures = array();
if (1 !== preg_match('/blocks-engine-navigation-instance-[a-f0-9]+-\d+/', $header, $instance)) $failures[] = 'the pages must share one header with a native menu';
$arms = array();
preg_match_all('/([^{}]+)\{content:"v"/', $css, $rules);
foreach ($rules[1] as $list) $arms = array_merge($arms, CssStylesheetTransformer::splitSelectorList($list) ?? array());
$arms = array_filter($arms, static fn (string $arm): bool => str_contains($arm, $instance[0] ?? '!'));
foreach ($plan['pages'] ?? array() as $page) {
    $root = explode(' ', (string) ($page['document_metadata']['root_attributes']['class'] ?? ''));
    $reached = array_filter($arms, static function (string $arm) use ($root): bool {
        // The route gate the compiler writes before the menu's own selector.
        if (1 !== preg_match('/:root(:not|:is)?\(?((?:,?\.be-rs?-[a-f0-9]+)+)\)/', $arm, $gate)) return true;
        $member = array() !== array_intersect(explode(',', str_replace('.', '', $gate[2])), $root);
        return ':not' === $gate[1] ? !$member : $member;
    });
    if (array() === $reached) $failures[] = 'the shared menu loses its dropdown arrow on ' . $page['source_path'];
}
if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Shared menu current-state rules passed\n";
