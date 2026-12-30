<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A dropdown's parent can be a plain label instead of a link. The rule that
// styles the label reaches Core's link in that item, as a sibling link's does.
$result = (new HtmlTransformer())->transform(
    '<style>.bar nav>div{display:inline-block}.subnav{display:none}.folder:hover .subnav{display:block}@media (min-width:641px){.bar nav>div .folder-toggle{padding:9px 13px}}</style>'
    . '<header class="bar"><nav><div><a href="/">Home</a></div><div class="folder"><div class="folder-toggle">About</div><div class="subnav"><div><a href="/team/">Team</a></div><div><a href="/work/">Work</a></div></div></div><div><a href="/news/">News</a></div></nav></header>',
    array()
)->toArray();
$css = implode("\n", array_column($result['assets'], 'content'));
preg_match_all('/([^{}]+)\{padding:9px 13px\}/', $css, $rules);
$atRest = array_filter($rules[1], static fn (string $selector): bool => str_contains($selector, '.wp-block-navigation-item:nth-child(2) ')
    && str_contains($selector, 'wp-block-navigation-item__content') && ! str_contains($selector, 'is-menu-open'));
if (! str_contains((string) $result['serialized_blocks'], '<!-- wp:navigation-submenu ') || array() === $atRest) {
    fwrite(STDERR, 'FAIL: the label of a dropdown keeps its own padding: ' . json_encode($rules[1]) . PHP_EOL);
    exit(1);
}
echo "A dropdown's plain label keeps its own box.\n";
