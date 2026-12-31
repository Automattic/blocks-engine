<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;

$photo = '<img class="photo" src="wide.png" alt="Photo">';
$drawing = '<svg viewBox="0 0 24 24" width="24" height="24"><path d="M4 12h16" stroke="#222"/></svg>';
$link = static fn (string $icon): string => '<a class="item" href="#one">' . $photo . '<div><span>Small line</span><h3>First story</h3></div>' . $icon . '</a>';
$base = '*{box-sizing:border-box}body{margin:0;font:18px/1.5 Georgia,serif;color:#222}main{padding:2rem}'
    . 'img{display:block;width:100%}.slides{position:relative;height:200px}.slides img{position:absolute;inset:0;height:100%}'
    . '.item{display:flex;align-items:center;gap:14px;color:inherit;text-decoration:none}'
    . '.item img{width:24%;height:clamp(76px,6.4vw,136px)}@media(max-width:700px){.item img{width:27%;height:82px}}';
$placements = array(
    'standalone, drawing before' => array($drawing . $photo, 1),
    'standalone, drawing after' => array($photo . $drawing, 1),
    'same link' => array($link($drawing), 1),
    'figure' => array('<figure>' . $photo . '</figure>' . $drawing, 1),
    'card' => array($drawing . '<article class="card">' . $photo . '<p>Card text.</p></article>', 1),
    'link without drawing' => array($link(''), 0),
);
$crop = 'object-fit:cover;object-position:20% 30%;aspect-ratio:3/2';
$authorship = array(
    'tag' => 'img{' . $crop . '}',
    'class' => '.photo{' . $crop . '}',
    'phone only' => '@media(max-width:700px){img{' . $crop . '}}',
);
$cases = array();
foreach ($placements as $placement => [$markup, $icons]) {
    foreach ($authorship as $kind => $css) {
        $cases["$placement / $kind"] = array($markup, $css, 1, $icons, 'phone only' === $kind, array('cover', '20% 30%', '3/2'));
    }
}
$cases['universal rule with an authored position'] = array(
    $link($drawing), '*{object-position:15% 25%}img{object-fit:cover}', 1, 1, false, array('cover', '15% 25%', 'auto'),
);
$cases['reported slide and two linked stories'] = array(
    '<div class="slides">' . $photo . '</div>' . $link($drawing) . str_replace('#one', '#two', $link($drawing)),
    'img{object-fit:cover}', 3, 2, false, array('cover', '50% 50%', 'auto'),
);

$defaults = array('object-fit' => 'fill', 'object-position' => '50% 50%', 'aspect-ratio' => 'auto');
$properties = array_merge(array_keys($defaults), array('width', 'height'));
$cascade = new SourceCascade(new SourceStyleResolutionState());
$analyzer = new CssRuleAnalyzer();
$failures = array();
foreach ($cases as $name => [$markup, $css, $photos, $icons, $phoneOnly, $cropValues]) {
    $result = (new HtmlTransformer())->transform(
        '<!doctype html><html><head><title>Sample page</title><style>' . $base . $css . '</style></head>'
        . '<body><main><h1>Sample page</h1>' . $markup . '<p>Closing words.</p></main></body></html>',
        array(),
    )->toArray();
    $sheets = array_values(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']));
    $dom = new DOMDocument();
    $dom->loadHTML($result['serialized_blocks'], LIBXML_NOERROR | LIBXML_NOWARNING);
    $analysis = $analyzer->analyze($sheets, '', $properties, 100000, 1000, 1000, 5);
    if ($analysis['truncated']) {
        throw new RuntimeException("$name: emitted stylesheet analysis was truncated");
    }
    $rules = array_map(static fn (array $rule): array => array(
        'selectors' => array($rule['selector']),
        'declarations' => array_column($rule['declarations'], 'value', 'name'),
        'conditions' => null === $rule['condition'] ? array() : array('@media ' . $rule['condition']['query']),
        'layer' => $rule['layer'],
    ), $analysis['rules']);
    $atViewport = static function (DOMElement $element, int $width) use ($cascade, $properties, $rules): array {
        return $cascade->declarationsAtViewport($element, $properties, $rules, static fn (string $selector): bool =>
            CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($selector))['matches'], $width);
    };
    $photoCount = 0;
    $iconCount = 0;
    foreach ($dom->getElementsByTagName('img') as $image) {
        $isPhoto = 'wide.png' === $image->getAttribute('src');
        $photoCount += (int) $isPhoto;
        $iconCount += (int) str_contains($image->getAttribute('src'), '/inline-svg-');
        foreach (array(600, 1000) as $width) {
            $style = $atViewport($image, $width);
            if (!$isPhoto) {
                if (array('24px', '24px') !== array($style['width'] ?? '', $style['height'] ?? '')) {
                    $failures[] = "$name at {$width}px: drawing lost its 24×24 size";
                }
                continue;
            }
            $expected = $phoneOnly && $width > 700 ? array_values($defaults) : $cropValues;
            foreach (array_keys($defaults) as $index => $property) {
                $actual = $style[$property] ?? $defaults[$property];
                for ($parent = $image->parentNode; 'inherit' === $actual && $parent instanceof DOMElement; $parent = $parent->parentNode) {
                    $actual = $atViewport($parent, $width)[$property] ?? $defaults[$property];
                }
                if ($expected[$index] !== $actual) {
                    $failures[] = "$name at {$width}px: $property expected {$expected[$index]}, got $actual";
                }
            }
        }
    }
    if ($photos !== $photoCount || $icons !== $iconCount) {
        $failures[] = "$name: expected $photos photos and $icons materialized drawings, got $photoCount and $iconCount";
    }
}

if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo 'Universal rule keeps image crop: ' . count($cases) . " cases passed\n";
