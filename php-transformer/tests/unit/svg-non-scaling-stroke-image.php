<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A stretched drawing keeps an even outline only while its shapes do not scale
// their strokes. The page rule saying so cannot reach an SVG image document.
$asset = static function (string $css, string $attribute = ''): string {
    $result = (new HtmlTransformer())->transform(
        '<html><head><style>.panel{width:490px;height:190px}.panel svg{width:100%;height:100%;stroke:#000;stroke-width:3px;fill:#a6bffe}' . $css . '</style></head><body><main><h1>Services</h1>'
        . '<div class="panel"><svg viewBox="0 0 165 64" preserveAspectRatio="none"><g><path d="M2 2H163V62H2Z"' . $attribute . '/></g></svg></div></main></body></html>'
    )->toArray();
    foreach ($result['assets'] ?? array() as $row) {
        if ('inline-svg' === ($row['source'] ?? '')) return (string) $row['content'];
    }
    return '';
};
$path = static fn (string $svg): string => preg_match('/<path\b[^>]*>/', $svg, $match) ? $match[0] : '';

$cases = array(
    'rule on every shape' => array('.panel *{vector-effect:non-scaling-stroke}', '', 'vector-effect:non-scaling-stroke', true),
    'rule on the group only is not inherited' => array('.panel g{vector-effect:non-scaling-stroke}', '', 'vector-effect', false),
    'no rule' => array('', '', 'vector-effect', false),
    'attribute alone stays as it is' => array('', ' vector-effect="non-scaling-stroke"', 'vector-effect="non-scaling-stroke"', true),
    'rule overrides the attribute' => array('.panel path{vector-effect:none}', ' vector-effect="non-scaling-stroke"', 'vector-effect:none', true),
);
foreach ($cases as $label => [$css, $attribute, $needle, $present]) {
    $found = $path($asset($css, $attribute));
    if ('' === $found || $present !== str_contains($found, $needle)) {
        fwrite(STDERR, "FAIL: $label\n$found\n");
        exit(1);
    }
}

// Half of an outline drawn on the box edge lies outside the box. An image
// cannot show it, so the front end renders such a drawing in the page.
$inPage = static function (string $css, string $d = 'M0 0H165V64H0Z'): bool {
    $result = (new HtmlTransformer())->transform(
        '<html><head><style>.panel{width:490px;height:190px}.panel svg{width:calc(100% - 3px);height:calc(100% - 3px);stroke:#000;stroke-width:3px}.panel *{vector-effect:non-scaling-stroke}' . $css . '</style></head><body><main><h1>Services</h1>'
        . '<div class="panel"><svg viewBox="0 0 165 64" preserveAspectRatio="none"><path d="' . $d . '"/></svg></div></main></body></html>'
    )->toArray();
    if (!str_contains($result['serialized_blocks'] ?? '', '<!-- wp:image')) {
        fwrite(STDERR, "FAIL: the drawing is no image block\n");
        exit(1);
    }
    return str_contains($result['serialized_blocks'], 'blocksEngineInlineSvg');
};
$visible = '.panel svg{overflow:visible}';
$cases = array(
    'outline on the edge, overflow shown' => array($inPage($visible), true),
    'overflow not shown' => array($inPage(''), false),
    'outline inside the box' => array($inPage($visible, 'M9 9H150V50H9Z'), false),
    'no outline' => array($inPage($visible . '.panel svg{stroke:none}'), false),
    'zero-width outline' => array($inPage($visible . '.panel svg{stroke-width:0}'), false),
    'outline scales with the drawing' => array($inPage($visible . '.panel path{vector-effect:none}'), false),
);
foreach ($cases as $label => [$actual, $expected]) {
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
}
echo "SVG non-scaling stroke image cases passed.\n";
