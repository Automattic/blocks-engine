<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Automattic/blocks-engine#10492: Core puts a menu link's classes on its list
// item and leads its address home, so `a:not(.btn)` reached the .btn link too, and `a.btn` reached none.
foreach (array(
    'class' => array('nav a:not(.btn)', 'btn'),
    'class, menu named by class' => array('.menu a:not(.btn)', 'btn'),
    'one link by class' => array('nav a.btn', 'btn', true),
    'address' => array('nav a:not([href="#call"])', 'route-href-[a-f0-9]+'),
) as $case => $row) {
    [$selector, $class] = $row;
    $asked = isset($row[2]) ? '\.' . $class : ':not\(\.' . $class . '\)';
    $html = '<!doctype html><html lang="en"><head><title>Menu</title><style>nav{display:flex;gap:30px}@media(max-width:780px){' . $selector . '{display:none}}</style></head><body><header><nav class="menu">'
        . '<a href="#one">Services</a><a href="#two">Areas</a><a class="btn" href="#call">Call</a></nav></header><main><p>Text</p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $css = implode("\n", array_filter(array_column($result['assets'], 'content'), 'is_string'));
    preg_match_all('/[^{}]*(?:\.btn|\.route-href-|\[href)[^{}]*(?=\{display:none)/', $css, $rules);
    if (array() === $rules[0]) throw new RuntimeException($case . ': the rule must be carried.');
    foreach ($rules[0] as $rule) {
        foreach (explode(',', $rule) as $arm) {
            if (!preg_match('/\.wp-block-navigation-item\)?(?::not\(\.be-c-0\))*' . $asked . '/', $arm)) throw new RuntimeException($case . ': the rule must ask the menu item for the class, got ' . trim($arm));
        }
    }
}

fwrite(STDOUT, "Menu link class rules passed\n");
