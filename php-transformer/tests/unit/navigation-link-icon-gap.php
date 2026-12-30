<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Items of a flex box touch unless a gap or margin separates them. The icon
// redrawn beside a menu label must keep that distance and add none of its own.
$gap = static function (string $css, string $link): string {
    $result = (new HtmlTransformer())->transform(
        '<style>.link{align-items:center}' . $css . '</style><nav aria-label="Shop"><a class="link" href="/shop">' . $link . '</a></nav>'
    )->toArray();
    $styles = implode("\n", array_column($result['assets'] ?? array(), 'content'));
    return 1 === preg_match('/navigation-link-leading-icon-[^{]*::before\{[^}]*?margin-inline-end:([^;}]+)/', $styles, $match) ? $match[1] : "no icon rule\n" . $styles;
};
$icon = '<svg class="icon" viewBox="0 0 15 24" width="15" height="24"><path d="M10 6L4 12l6 6"></path></svg>';

foreach (array(
    'touching flex items' => array('.link{display:flex}', $icon . '<span>Back</span>', '0'),
    'touching inline-flex items' => array('.link{display:inline-flex}', $icon . '<span>Back</span>', '0'),
    'a flex gap' => array('.link{display:flex;gap:9px}', $icon . '<span>Back</span>', '9px'),
    'an icon margin' => array('.link{display:flex}.icon{margin-right:7px}', $icon . '<span>Back</span>', '7px'),
    'a label margin, which the label itself keeps' => array('.link{display:flex}.label{margin-left:5px}', $icon . '<span class="label">Back</span>', '0'),
    'a line of text' => array('', $icon . '<span>Back</span>', '0.375rem'),
) as $case => [$css, $link, $expected]) {
    $actual = $gap($css, $link);
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$case}: expected {$expected} between icon and label, got {$actual}\n");
        exit(1);
    }
}

echo "ok - a menu icon keeps its source distance from the label\n";
