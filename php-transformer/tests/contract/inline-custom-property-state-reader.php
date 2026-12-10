<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An inline custom property read only by an interaction-state rule must
// survive on the element's carrier: the browser evaluates the state live, and
// the Shopify Horizon nav paints its non-active links with
// `rgb(var(--menu-top-level-font-color-rgb) / …)` under a `:has(:hover)` rule
// that is active at rest. Dropping the definition made that colour invalid at
// computed-value time, so the links inherited the dark body text (#8526).
$html = '<!doctype html><html><head><link rel="stylesheet" href="a.css"></head><body><header>'
    . '<nav class="menu-list" style="--menu-color: var(--fg-color);--menu-color-rgb: var(--fg-rgb);--unread: 4px">'
    . '<ul><li class="menu-list__list-item"><a class="menu-list__link menu-list__link--active" href="/">Home</a></li>'
    . '<li class="menu-list__list-item"><a class="menu-list__link" href="/a">Collections</a></li></ul></nav></header></body></html>';
foreach (array(
    'hover' => '.menu-list:hover .menu-list__link{color:rgb(var(--menu-color-rgb) / .8)}',
    'has-hover' => ':is(.menu-list:where(:has(.menu-list__list-item:hover)),.menu-list:where(:has(.menu-list__list-item:focus-within)),.menu-list:where(:has(.menu-list__list-item:not([aria-hidden="true"]) .menu-list__link--active))) .menu-list__link{color:rgb(var(--menu-color-rgb) / .8)}',
    'focus-within' => '.menu-list__list-item:focus-within .menu-list__link{color:rgb(var(--menu-color-rgb))}',
) as $label => $stateRule) {
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 'a.css', 'kind' => 'css', 'content' => ':root{--fg-color:#fff;--fg-rgb:255 255 255}.menu-list__link{color:var(--menu-color)}.unrelated:hover .x{margin:var(--unread)}' . $stateRule),
    )))->toArray();
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    if (!preg_match('/<!-- wp:navigation \{"className":"menu-list (be-inline-geometry-[a-f0-9]+)\b/', (string) $result['serialized_blocks'], $carrier)
        || !preg_match('/\.' . $carrier[1] . '\{([^}]*)\}/', $css, $rule)) {
        throw new RuntimeException($label . ': the nav must keep an inline custom property carrier.');
    }
    if (!str_contains($rule[1], '--menu-color:var(--fg-color)')) {
        throw new RuntimeException($label . ': the resting reader\'s custom property must stay on the carrier.');
    }
    if (!str_contains($rule[1], '--menu-color-rgb:var(--fg-rgb)')) {
        throw new RuntimeException($label . ': the custom property read only under an interaction state must stay on the carrier: ' . $rule[1]);
    }
    if (str_contains($rule[1], '--unread')) {
        throw new RuntimeException($label . ': a state rule that cannot match the element must not keep its custom property.');
    }
}
echo "Inline custom property state reader contract passed.\n";
