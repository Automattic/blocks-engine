<?php
declare(strict_types=1);

// A hovered look the source writes with a script class (`.entry--isHovered`)
// answers to the pointer after import, on the menu's own links too.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$styles = static function (string $css, string $state = ''): string {
    $entry = static fn (string $label, string $href, string $sub = ''): string => '<li class="wrap"><div class="line"><a href="' . $href . '" class="entry' . $state . '"><span class="label">' . $label . '</span></a></div>' . $sub . '</li>';
    $html = '<!doctype html><html><head><title>Page</title><style>ul{list-style:none;margin:0;padding:0}.menu{display:flex}.wrap{position:relative}.entry{display:block;padding:10px}.sub{display:none;position:absolute}.wrap:hover>.sub{display:block}' . $css . '</style></head><body><header><nav><ul class="menu">'
        . $entry('One', '/index.html') . $entry('Two', '/two.html', '<ul class="sub"><li><a href="/three.html">Three</a></li></ul>') . '</ul></nav></header><main><h1>Page</h1></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html))))->toArray();
    return implode("\n", array_column($result['assets'], 'content'));
};
$failures = 0;
$check = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) { ++$failures; fwrite(STDERR, "FAIL: $message\n"); }
};

$css = $styles('.entry.entry--isHovered{background:#c40}.entry.entry--isHovered .label{color:#fea}');
$check(1 === preg_match('/\.wp-block-navigation-item__content[^{},]*:hover(?:,[^{}]*)?\{background:#c40\}/', $css), "the hovered fill reaches the menu's links");
$check(1 === preg_match('/:root [^{},]*\.wp-block-navigation-item\.[\w-]+:hover [^{}]*\.wp-block-navigation-item__label \.label[^{}]*\{color:#fea\}/', $css), 'a parent keeps the look while the pointer is in its submenu');
$check(1 === preg_match('/:root [^{}]*\.wp-block-navigation-item__content[^{}]*:hover \.wp-block-navigation-item__label \.label[^{}]*\{color:#c04\}/', $styles('.entry .label{color:#40362f}.entry:hover .label{color:#c04}')), "an author's own hovered label outweighs its resting rule");
$check(!str_contains($css, 'isHovered'), 'no rule waits for the script class');
$check(!str_contains($styles('.is-hovered .label{color:#fea}'), ':hover .label'), 'a class alone in its compound names no element to hover');
$check(!str_contains($styles('.entry.entry--isHovered{background:#c40}', ' entry--isHovered'), ':hover{background:#c40}'), 'a class an element wears at rest is not a hover state');

if ($failures) exit(1);
echo "Script hover class passed\n";
