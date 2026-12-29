<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Automattic/blocks-engine#10492: Core puts a menu link's classes on its list
// item and leads its address home, so `a:not(.btn)` reached the .btn link too.
foreach (array(
    'class' => array('nav a:not(.btn)', 'btn'),
    'class, menu named by class' => array('.menu a:not(.btn)', 'btn'),
    'address' => array('nav a:not([href="#call"])', 'route-href-[a-f0-9]+'),
) as $case => [$selector, $class]) {
    $html = '<!doctype html><html lang="en"><head><title>Menu</title><style>nav{display:flex;gap:30px}@media(max-width:780px){' . $selector . '{display:none}}</style></head><body><header><nav class="menu">'
        . '<a href="#one">Services</a><a href="#two">Areas</a><a class="btn" href="#call">Call</a></nav></header><main><p>Text</p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $css = implode("\n", array_filter(array_column($result['assets'], 'content'), 'is_string'));
    preg_match_all('/[^{}]*:not\((?:\.btn|\.route-href-|\[href)[^{}]*(?=\{display:none)/', $css, $rules);
    if (array() === $rules[0]) throw new RuntimeException($case . ': the rule must be carried.');
    foreach ($rules[0] as $rule) {
        foreach (explode(',', $rule) as $arm) {
            if (!preg_match('/\.wp-block-navigation-item\)?(?::not\(\.be-c-0\))*:not\(\.' . $class . '\)/', $arm)) throw new RuntimeException($case . ': the negation must ask the menu item, got ' . trim($arm));
        }
    }
}

fwrite(STDOUT, "Negated menu link rules passed\n");
