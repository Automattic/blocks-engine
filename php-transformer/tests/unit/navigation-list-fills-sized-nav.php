<?php
declare(strict_types=1);

/**
 * One core/navigation root stands for a source nav and its list. A list with
 * `width:100%` is as wide as the nav, so on the root it takes the nav's own
 * width; a list that does not fill its nav, or a nav without a single width,
 * keeps the authored value (#5461).
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

foreach (array(
    array('nav{width:424px}', '100%', '424px'),
    array('nav{width:30%}', '100%', '30%'),
    array('nav{width:424px}', '80%', '80%'),
    array('nav{width:auto}', '100%', '100%'),
    array('nav{width:424px}@media(max-width:600px){nav{width:200px}}', '100%', '100%'),
) as [$nav, $list, $expected]) {
    $result = (new HtmlTransformer())->transform('<style>header{display:flex}nav{display:flex}' . $nav . '.menu{display:flex;list-style:none;margin:0;padding:0;width:' . $list . '}</style>'
        . '<header><b>Site</b><nav><ul class="menu"><li><a href="/">Home</a></li><li><a href="/about/">About</a></li><li><a href="/contact/">Contact</a></li></ul></nav></header><main><p>Text</p></main>')->toArray();
    $css = implode('', array_column($result['assets'], 'content'));
    if (1 !== preg_match('/blocks-engine-navigation-list-box-[^{}]*\{[^}]*(?<![\w-])width:\s*([^;}]+)/', $css, $match) || $expected !== trim($match[1])) {
        throw new RuntimeException("{$nav} with a {$list} list must render {$expected}, got " . ($match[1] ?? 'no width'));
    }
}
echo "Navigation list fills sized nav passed\n";
