<?php
declare(strict_types=1);

// A menu link rule that depends on the place or state of an item around the
// link reaches the same links in WordPress's menu, above the plain link rule.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificity;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$container = '\.wp-block-navigation__container';
$item = '\.wp-block-navigation-item';
$panel = '>\.wp-block-navigation__submenu-container';
$link = '>\.wp-block-navigation-item__content\)';
$cases = array(
    'last top link' => array('.nav>li:last-child>a', "/$container>$item:last-child$link/"),
    'last dropdown link' => array('.sub li:last-child a', "/$container>$item:nth-child\(2\)$panel>$item:last-child$link/"),
    'numbered dropdown link' => array('.sub li:nth-child(2) a', "/$panel>$item:nth-child\(2\)$link/"),
    'hovered item' => array('.nav>li:hover>a', "/$container>$item:hover$link/"),
    'dropdown links of a hovered item' => array('.dropdown:hover .sub a', "/$container>$item:nth-child\(2\):hover$panel>$item$link/"),
    'the dropdown\'s own link' => array('.dropdown:hover>a', "/$container>$item:nth-child\(2\):hover$link/"),
);
$failures = 0;
foreach ($cases as $name => [$selector, $expected]) {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>.nav{display:flex;list-style:none}.bar a{letter-spacing:1px;color:#fff}.dropdown{position:relative}.sub{display:none;position:absolute}.dropdown:hover .sub{display:block}' . $selector . '{letter-spacing:9px}</style></head><body><header><nav class="bar"><ul class="nav"><li><a href="/">One</a></li><li class="dropdown"><a href="/five">Five</a><ul class="sub"><li><a href="/six">Six</a></li><li><a href="/eight">Eight</a></li></ul></li><li><a href="/seven">Seven</a></li></ul></nav></header></body></html>')->toArray();
    $weights = $selectors = array();
    (new CssStylesheetTransformer())->visitStyleRules(implode("\n", array_column($result['assets'], 'content')), static function (string $rule, string $body) use (&$weights, &$selectors, $expected): void {
        foreach (array('1px' => '/__content/', '9px' => $expected) as $value => $needle) {
            if (!str_contains($body, 'letter-spacing:' . $value)) continue;
            foreach (CssStylesheetTransformer::splitSelectorList($rule) ?? array() as $arm) {
                $selectors[] = $arm;
                if (1 === preg_match($needle, $arm)) $weights[$value] = max($weights[$value] ?? array(0, 0, 0), CssSpecificity::of($arm) ?? array(0, 0, 0));
            }
        }
    });
    // The dropdown's own link takes its plain rules from the menu's root, so
    // its weight does not compare with the other links' plain rule.
    if (!isset($weights['9px'], $weights['1px']) || ("the dropdown's own link" !== $name && $weights['9px'] <= $weights['1px'])) { ++$failures; fwrite(STDERR, "FAIL: $name: " . json_encode($weights) . ' ' . implode("\n", $selectors) . "\n"); }
}
if ($failures) exit(1);
echo "Navigation link item rules passed\n";
