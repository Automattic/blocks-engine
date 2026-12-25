<?php
declare(strict_types=1);

/**
 * A menu shared by every route leaves the source's current class off its
 * items. A rule pairing that class with a position (`li:first-child.is-active`)
 * must select through Core's current-item marker alone and keep the position.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$routes = array('' => 'Home', 'about/' => 'About', 'contact/' => 'Contact');
$files = array();
foreach ($routes as $served => $title) {
    $items = '';
    foreach ($routes as $route => $label) $items .= '<li class="menu-entry' . ($route === $served ? ' menu-is-active"><a aria-current="page"' : '"><a') . ' href="/' . $route . '">' . $label . '</a></li>';
    $files[$served . 'index.html'] = '<!doctype html><html><head><title>' . $title . '</title><style>.menu{display:flex;list-style:none}.menu .menu-entry{margin-left:10px}.menu .menu-entry:first-child.menu-is-active{margin-left:22px}</style></head><body><header><nav><ul class="menu">'
        . $items . '</ul></nav></header><main><h1>' . $title . '</h1></main></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
preg_match_all('/"className":"([^"]*\bmenu-entry\b[^"]*)"/', stripslashes((string) json_encode($plan)), $items);
if (3 !== count($items[1]) || str_contains(implode($items[1]), 'menu-is-active')) throw new RuntimeException('The shared menu keeps item classes and drops the current one.');
$css = implode('', array_column($plan['assets'], 'content'));
preg_match_all('/[^{}]*wp-block-navigation-item[^{}]*\{margin-left:22px\}/', $css, $rules);
$live = array_filter($rules[0], static fn (string $rule): bool => str_contains($rule, '[aria-current="page"]') && str_contains($rule, ':first-child') && !str_contains($rule, 'menu-is-active'));
if (array() === $live) throw new RuntimeException('The first item takes its current margin through the runtime marker: ' . implode('', $rules[0]));
echo "Shared menu current item condition passed\n";
