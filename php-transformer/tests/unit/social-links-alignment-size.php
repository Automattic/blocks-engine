<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$links = '<li><a href="https://facebook.com/example" aria-label="Facebook"><svg width="16" height="16"></svg></a></li>'
    . '<li><a href="https://instagram.com/example" aria-label="Instagram"><svg width="16" height="16"></svg></a></li>';
$cases = array(
    array('.social{display:flex;justify-content:center}.social li{width:44px;height:49px}', 'center', 'huge'),
    array('.social{display:flex;justify-content:flex-end}.social a{width:36px;height:36px}', 'right', 'large'),
    array('.social{display:flex;justify-content:flex-start}.social svg{width:24px;height:24px}', 'left', 'normal'),
    array('.social{display:flex;justify-content:center}', 'center', 'small'),
);
foreach ($cases as [$css, $alignment, $size]) {
    $result = (new HtmlTransformer())->transform('<style>' . $css . '</style><ul class="social">' . $links . '</ul>')->toArray();
    $block = $result['blocks'][0] ?? array();
    $assert('core/social-links' === ($block['blockName'] ?? ''), 'Social row remains a native social-links block');
    $assert($alignment === ($block['attrs']['layout']['justifyContent'] ?? ''), 'Resolved row alignment uses native layout justification: ' . json_encode($block['attrs'] ?? null));
    $assert('has-' . $size . '-icon-size' === ($block['attrs']['size'] ?? ''), 'Resolved item/glyph geometry selects the nearest icon preset: ' . json_encode($block['attrs'] ?? null));
    $assert(str_contains($result['serialized_blocks'] ?? '', 'has-' . $size . '-icon-size'), 'Saved list carries the selected size');
    $assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? ''), 'Social row remains WordPress-valid');
}

$result = (new HtmlTransformer())->transform('<div style="text-align:center"><ul class="social">' . $links . '</ul></div>')->toArray();
$block = $result['blocks'][0] ?? array();
while ('core/social-links' !== ($block['blockName'] ?? '') && !empty($block['innerBlocks'])) {
    $block = $block['innerBlocks'][0];
}
$assert('center' === ($block['attrs']['layout']['justifyContent'] ?? ''), 'Inherited inline alignment uses native layout justification');
// Image icons drawn at a size no preset has keep that size until the owner
// chooses a preset. Icons at a preset's size take that preset, and icons a
// media query resizes take the nearest one.
$images = '<li><a href="https://facebook.com/example"><img src="f.png" alt="Facebook" width="64" height="64" data-blocks-engine-capture-glyph-color="#ffffff"></a></li>'
    . '<li><a href="https://instagram.com/example"><img src="i.png" alt="Instagram" width="64" height="64" data-blocks-engine-capture-glyph-color="#ffffff"></a></li>';
$fill = '.social li{width:var(--icon);height:var(--icon)}.social img{width:100%;height:100%}';
foreach (array(
    'attributes' => array('', '64px'),
    'between presets' => array('.social{--icon:20px}' . $fill, '20px'),
    'filled item' => array('.social{--icon:51px}' . $fill, '51px'),
    'link box' => array('.social a{display:block;width:60px;height:60px}.social img{width:24px;height:24px}', null),
    'capped' => array('.social a{display:block;width:40px;height:40px}.social img{max-width:100%}', '40px'),
    'preset' => array('.social img{width:48px;height:48px}', null),
    'media query' => array('.social img{width:64px;height:64px}@media(max-width:600px){.social img{width:32px;height:32px}}', null),
    'media query property' => array('.social{--icon:64px}@media(max-width:600px){.social{--icon:32px}}' . $fill, null),
) as $case => [$css, $exact]) {
    $result = (new HtmlTransformer())->transform('<style>' . $css . '</style><ul class="social">' . $images . '</ul>')->toArray();
    $markup = $result['serialized_blocks'] ?? '';
    $styles = implode("\n", array_column($result['assets'] ?? array(), 'content'));
    $assert(2 === substr_count($markup, '<!-- wp:social-link '), $case . ': image icons are native social links: ' . $markup);
    $assert((null === $exact) === str_contains($markup, '"size":"has-'), $case . ': only icons at a preset\'s size, or resized by a media query, take one: ' . $markup);
    preg_match_all('/:not\(\.has-small-icon-size,[^{}]*>svg\{width:([\d.]+px);height:\1\}/', $styles, $match);
    // Both icons are drawn alike, so one rule sizes them.
    $assert((null === $exact ? array() : array($exact)) === $match[1], $case . ': icons keep the size they were drawn at: ' . json_encode($match[1]) . $styles);
}
echo "social-links-alignment-size: ok\n";
