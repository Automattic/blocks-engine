<?php
declare(strict_types=1);

/**
 * A widget switches its parts off with `display: var(--show-part, inherit)` on
 * a wrapper around each. Where nothing gives the property a value, the wrapper
 * is the block its parent is, so it folds and its display goes with it. It
 * stays where the property may have a value, where the parent is or may become
 * another box, and where an important rule displays the wrapper itself.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$assert = static function (bool $condition, string $message, string $context = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n{$context}\n");
};
$compile = static function (string $css, string $style = 'display:var(--show-part, inherit)', string $script = '', string $hostDisplay = 'block', ?string $display = null): string {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main data-blocks-engine-node-id="m"><p data-blocks-engine-node-id="i">Intro</p><div class="host" data-blocks-engine-node-id="h">'
        . '<div data-blocks-engine-node-id="w" style="' . $style . '"><div class="inner" data-blocks-engine-node-id="c"><p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div></div></div></main>' . $script . '</body></html>';
    $box = array(0, 100, 1440, 200);
    return (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.host{padding:10px;background:#eee}.inner{display:flex;gap:10px}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => array('box' => array(0, 0, 1440, 400)), 'i' => array(), 'h' => array('box' => array(0, 90, 1440, 220), 'styles' => array('display' => $hostDisplay, 'background-color' => 'rgb(238, 238, 238)', 'padding-top' => '10px', 'padding-bottom' => '10px')),
            'w' => array('box' => $box, 'styles' => array('display' => $display ?? $hostDisplay)), 'c' => array('box' => $box, 'styles' => array('display' => 'flex', 'row-gap' => '10px', 'column-gap' => '10px')), 'p1' => array(), 'p2' => array(),
        )),
    )))->toArray()['serialized_blocks'];
};
// The host holds the inner box itself, or a group between them.
$folded = static fn (string $blocks): bool => 1 === preg_match('/<div class="wp-block-group[^"]*\bhost\b[^"]*"[^>]*><!-- wp:group \{[^}]*"className":"(?:[^"]* )?inner\b/', $blocks);

$plain = $compile('');
$assert($folded($plain), 'a wrapper displayed as its parent folds', $plain);
$assert(! str_contains($plain, 'be-inline-geometry'), 'its display does not move to the box inside, which lays its content out itself', $plain);
$assert($folded($compile('.host{--show-part:revert}')), 'a property only reset to what it is around the page has no value');
$assert(! $folded($compile('.host.compact{--show-part:none}@media (max-width:600px){.host{--show-part:none}}')), 'a rule that gives the property a value keeps the wrapper');
$assert(! $folded($compile('', script: '<script>document.body.style.setProperty("--show-part", "none")</script>')), 'so does a script that names it');
$assert(! $folded($compile('', 'display:var(--show-part, flex)')), 'another fallback keeps the wrapper');
$assert(! $folded($compile('@media (max-width:600px){.host{display:flex}}')), 'a parent that is another box at some width keeps it');
$assert(! $folded($compile('.phone .host{display:grid}', script: '<script>if (innerWidth < 500) document.body.classList.add("phone")</script>')), 'and one that is another box under a class the page root has on one device');
$assert(! $folded($compile('.host{display:flex}', hostDisplay: 'flex')), 'a flex parent keeps it');
$assert(! $folded($compile('.host>div{display:grid!important}', display: 'grid')), 'an important display of its own keeps it');

if (0 !== $failures) exit(1);
echo "restated-wrapper-fold-inherited-display: ok\n";
