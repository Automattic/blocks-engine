<?php
declare(strict_types=1);

/**
 * A menu list that is a flex row on desktop and a plain block on a phone stacks
 * its items there. core/navigation is a flex row at every width, so its root
 * takes the block display at the widths where the source list has it.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificity;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$display = static function (string $css, string $sheets = ''): array {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>.menu{list-style:none;margin:0;padding:8px}' . $css . '</style>' . $sheets . '</head><body><header><nav><ul class="menu"><li><a href="/">Home</a></li><li><a href="/work/">Work</a></li></ul></nav></header></body></html>')->toArray();
    preg_match('/<!-- wp:navigation (\{.*?\}) (?:\/)?-->/', $result['serialized_blocks'], $block);
    $dom = new DOMDocument();
    $dom->loadHTML('<nav class="wp-block-navigation is-layout-flex ' . (json_decode($block[1] ?? '{}', true)['className'] ?? '') . '"></nav>', LIBXML_NOERROR);
    $nav = $dom->getElementsByTagName('nav')->item(0);
    $shown = array();
    foreach (array(390, 1440) as $width) {
        // Core's `body .is-layout-flex`.
        $winner = array(array(0, 1, 1), 'flex');
        foreach ($result['assets'] as $asset) {
            if ('css' !== ($asset['kind'] ?? '')) continue;
            (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $selectors, string $body, array $conditions) use (&$winner, $nav, $width, $asset): void {
                if (! preg_match('/(?:^|;)display:([a-z-]+)/', $body, $value)) return;
                foreach (array_merge($conditions, array($asset['media'] ?? '')) as $condition) {
                    if (preg_match('/max-width:(\d+)/', $condition, $edge) && $width > (int) $edge[1]) return;
                    if (preg_match('/min-width:(\d+)/', $condition, $edge) && $width < (int) $edge[1]) return;
                }
                foreach (CssStylesheetTransformer::splitSelectorList($selectors) ?? array() as $selector) {
                    if (! (CssSelectorMatcher::matches($nav, CssSelectorMatcher::parse($selector))['matches'] ?? false)) continue;
                    $weight = CssSpecificity::of($selector);
                    if (($weight <=> $winner[0]) >= 0) $winner = array($weight, $value[1]);
                }
            });
        }
        $shown[] = $winner[1];
    }
    return $shown;
};

$failures = 0;
foreach (array(
    'reset to a block on a phone' => array('.menu{display:flex}@media (max-width:768px){.menu{display:block}}', array('block', 'flex')),
    'a row only from desktop' => array('@media (min-width:769px){.menu{display:flex}}', array('block', 'flex')),
    'always a row' => array('.menu{display:flex}', array('flex', 'flex')),
    'hidden on a phone' => array('.menu{display:flex}@media (max-width:768px){.menu{display:none}}', array('none', 'flex')),
    'floats make the block a row too' => array('.menu{display:flex}@media (max-width:768px){.menu{display:block}.menu li{float:left}}', array('flex', 'flex')),
    'inline items make the block a row too' => array('.menu li{display:inline-block}@media (min-width:769px){.menu{display:flex}}', array('flex', 'flex')),
    'breakpoint on the stylesheet itself' => array('', array('block', 'flex'), '<style media="(min-width:769px)">.menu{display:flex}</style>'),
) as $case => $row) {
    [$css, $expected] = $row;
    $actual = $display($css, $row[2] ?? '');
    if ($actual === $expected) continue;
    ++$failures;
    fwrite(STDERR, "FAIL: $case: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
}
if ($failures) exit(1);
echo "navigation-list-stacks-at-breakpoint: ok\n";
