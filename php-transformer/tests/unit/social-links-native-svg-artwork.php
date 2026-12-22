<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgPathCoverage;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$css = static function (array $result): string {
    return implode("\n", array_map(
        static fn(array $asset): string => (string) ($asset['content'] ?? ''),
        array_filter($result['assets'] ?? array(), static fn(array $asset): bool => 'text/css' === ($asset['mime_type'] ?? ''))
    ));
};

$source = file_get_contents(dirname(__DIR__) . '/fixtures/social-links-native-svg-artwork.html');
$result = (new HtmlTransformer())->transform($source)->toArray();
$blocks = $result['serialized_blocks'];
$styles = $css($result);

// The owner gets one Social Icons block, not a paragraph of linked images.
$assert(str_contains($blocks, 'wp:social-links'), 'A single-colour icon row must become core/social-links.');
$assert(2 === substr_count($blocks, 'wp:social-link '), 'Every icon must be one core/social-link.');
$assert(str_contains($blocks, '"service":"facebook"') && str_contains($blocks, '"service":"instagram"'), 'Services come from the link URLs.');
$assert(str_contains($blocks, 'https://www.facebook.com/example'), 'Link targets survive.');
$assert(str_contains($blocks, '"label":"Facebook"'), 'Accessible names survive.');
$assert(!preg_match('/<img|<svg|wp:paragraph[^>]*-->\s*<p[^>]*><a /', $blocks), 'No inline image or SVG links remain.');
$assert(!str_contains($blocks, 'wp:html'), 'No Custom HTML.');
$assert('pass' === $result['source_reports']['wp_block_validity']['status'], 'The blocks stay WordPress-valid.');

// Icon colour stays a block setting and drives the source artwork.
$assert(str_contains($blocks, '"iconColorValue":"#f7f7f7"'), 'Captured paint is the block icon colour.');
$assert(1 === preg_match('/:is\(\.[-a-z0-9]+>a,button\.[-a-z0-9]+\)>svg\{[^}]*background-color:currentColor/', $styles), 'Artwork follows the icon colour on the frontend and in the editor.');
$assert(1 === preg_match('/source-item-[0-9a-f]+>a\{color:inherit!important\}/', $styles), 'A link colour the source glyph overrode must not replace the icon colour.');

$assert(0 === preg_match('/source-item-[0-9a-f]+>a>svg\)[^{]*\{[^}]*(?<![-a-z])color:/', $styles), 'A copied source colour must not outrank the Icon Color setting.');

// The source artwork survives, with its filled shapes intact.
$assert(str_contains($styles, 'data:image/svg+xml'), 'Source artwork is carried as a mask.');
$assert(str_contains(rawurldecode($styles), 'M2 2h20v20H2zM8 8h8v8H8z'), 'Facebook geometry is identical.');
$assert(str_contains(rawurldecode($styles), 'fill-rule="evenodd"'), 'Fill rule survives.');
$assert(str_contains(rawurldecode($styles), 'r="10"'), 'Circle artwork survives.');
$assert(!str_contains(rawurldecode($styles), 'data-blocks-engine-capture'), 'Capture evidence must not leak.');

// width="40px" means 40 pixels, and choosing a preset size must still work.
$assert(1 === preg_match('/:not\(\.has-small-icon-size,\.has-normal-icon-size,\.has-large-icon-size,\.has-huge-icon-size\)[^{]*\{[^}]*width:40px[^}]*height:40px/', $styles), 'Source size applies until the owner picks a preset.');
$assert(!str_contains($blocks, '"size"'), 'No preset is forced over the source size.');

// Paint or shapes the mask cannot express keep the source-artwork group.
$row = static fn(string $svg, string $anchorStyle = ''): string => '<div class="social"><a href="https://facebook.com/x" aria-label="Facebook"' . $anchorStyle . '>' . $svg . '</a></div>';
$captured = 'data-blocks-engine-capture-glyph-color="#ffffff"';
$declined = array(
    'two paints' => $row('<svg viewBox="0 0 24 24" ' . $captured . '><path fill="#ff0000" d="M0 0h9v9z"/><path fill="#00ff00" d="M9 9h9v9z"/></svg>'),
    'stroke and fill paints differ' => $row('<svg viewBox="0 0 24 24" ' . $captured . '><path stroke="#ff0000" fill="#00ff00" d="M0 0h9v9z"/></svg>'),
    'stroke gradient' => $row('<svg viewBox="0 0 24 24" fill="none" ' . $captured . '><path stroke="url(#g)" d="M0 0h9v9z"/></svg>'),
    'gradient' => $row('<svg viewBox="0 0 24 24" ' . $captured . '><linearGradient id="g"/><path fill="url(#g)" d="M0 0h9v9z"/></svg>'),
    'image' => $row('<svg viewBox="0 0 24 24" ' . $captured . '><image href="x.png"/></svg>'),
    // The mask is painted on the anchor's own svg; a wrapper would take it.
    'wrapped glyph' => $row('<span><svg viewBox="0 0 24 24" ' . $captured . '><path d="M0 0h9v9z"/></svg></span>', ' style="background:#0b84c5;padding:8px"'),
    'visible text' => $row('<svg viewBox="0 0 24 24" ' . $captured . '><path d="M0 0h9v9z"/></svg>Follow'),
    'no capture evidence and two paints' => $row('<svg viewBox="0 0 24 24"><path class="a" d="M0 0h9v9z"/><path class="b" d="M9 9h9v9z"/></svg><style>.a{fill:#f00}.b{fill:#0f0}</style>'),
    'no capture evidence and no definite box' => $row('<svg width="100%" viewBox="0 0 24 24"><path d="M0 0h9v9z"/></svg>'),
);
foreach ($declined as $name => $html) {
    $declinedBlocks = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    $assert(!str_contains($declinedBlocks, 'wp:social-link '), 'Must keep source artwork group: ' . $name);
    $assert(str_contains($declinedBlocks, 'https://facebook.com/x'), 'Link survives: ' . $name);
}

// A fill="none" root with filled shapes is still visible artwork.
$noneRoot = $css((new HtmlTransformer())->transform($row('<svg viewBox="0 0 24 24" fill="none" ' . $captured . '><path fill="#ffffff" d="M0 0h9v9z"/><path style="fill:#ffffff" d="M9 9h9v9z"/></svg>'))->toArray());
$assert(str_contains(rawurldecode($noneRoot), 'd="M0 0h9v9z" fill="#000"') && str_contains(rawurldecode($noneRoot), 'd="M9 9h9v9z" fill="#000"'), 'Shape fills must survive a fill="none" root, or the mask paints nothing.');

// Issue #8371: outlined (stroke="currentColor") artwork on links that paint
// their own box (border, radius, hover background) becomes native Social
// Icons, not generated accessible-link blocks with raw inline SVG. The box and
// hover paint stay on the native anchor; the mask follows its currentColor.
$outlined = (new HtmlTransformer())->transform(<<<'HTML'
<!doctype html><html><head><style>
body{background:#222}
.social{display:flex;gap:12px}
.social a{width:40px;height:40px;border-radius:8px;border:1px solid rgba(255,255,255,.15);display:flex;align-items:center;justify-content:center;color:rgba(255,255,255,.55);text-decoration:none}
.social a:hover{color:#fff;border-color:#c00;background:#c00}
</style></head><body><footer><p>Follow us</p><div class="social">
<a href="#" aria-label="Instagram"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" data-blocks-engine-capture-glyph-color="#ffffff"><rect x="2" y="2" width="20" height="20" rx="5"></rect><line x1="17.5" y1="6.5" x2="17.51" y2="6.5"></line></svg></a>
<a href="https://wa.me/15550100" aria-label="WhatsApp"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" data-blocks-engine-capture-glyph-color="#ffffff"><path d="M21 11.5a8.5 8.5 0 0 1-12.2 7.6L3 21l1.9-5.7A8.5 8.5 0 1 1 21 11.5z"></path></svg></a>
<a href="https://example.com/portfolio" aria-label="Portfolio"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" data-blocks-engine-capture-glyph-color="#ffffff"><polyline points="4 4 20 12 4 20"></polyline></svg></a>
</div></footer></body></html>
HTML)->toArray();
$outlinedBlocks = $outlined['serialized_blocks'];
$outlinedStyles = rawurldecode($css($outlined));
$assert(!str_contains($outlinedBlocks, 'accessible-link') && !str_contains($outlinedBlocks, 'wp:html'), 'Outlined boxed icons must not become accessible-link or Custom HTML blocks.');
$assert(1 === substr_count($outlinedBlocks, '<!-- wp:social-links ') && 3 === substr_count($outlinedBlocks, 'wp:social-link '), 'Every outlined icon becomes one core/social-link.');
$assert(str_contains($outlinedBlocks, '"service":"instagram","label":"Instagram"') && str_contains($outlinedBlocks, '"service":"whatsapp","label":"WhatsApp"'), 'Services come from the label or URL and accessible names survive.');
$assert(str_contains($outlinedBlocks, '"url":"https://example.com/portfolio","service":"chain","label":"Portfolio"'), 'An unknown destination keeps core\'s generic service and its source label.');
$assert(!str_contains($outlinedBlocks, '<svg'), 'No inline SVG remains in the block markup.');
$assert('pass' === $outlined['source_reports']['wp_block_validity']['status'], 'Outlined icons stay WordPress-valid.');
$assert(str_contains($outlinedStyles, 'fill="none" stroke="#000" stroke-width="2"'), 'The mask draws the outline at its source weight.');
$assert(str_contains($outlinedStyles, '<line x1="17.5" y1="6.5" x2="17.51" y2="6.5">') && str_contains($outlinedStyles, '<polyline points="4 4 20 12 4 20">'), 'Line and polyline geometry survive in the mask.');
$assert(3 === preg_match_all('/:is\(\.[-a-z0-9]+>a,button\.[-a-z0-9]+\)>svg\{background-color:currentColor/', $outlinedStyles), 'Each outline paints the anchor colour, so hover paint stays live.');
$assert(1 === preg_match('/\.social a:hover\.wp-block-social-link-anchor[^{]*\{color:#fff;border-color:#c00;background:#c00\}/', $outlinedStyles), 'The hover colour and box paint stay on the native anchor.');
$assert(1 === preg_match('/\.social a\.wp-block-social-link-anchor[^{]*\{width:40px;height:40px;border-radius:8px;border:1px solid[^}]*color:rgba\(255,255,255,\.55\)/', $outlinedStyles), 'The source box and resting colour stay on the native anchor.');
// Core paints the native anchor with the item's icon colour above a group's
// link colour control, so the row's group must not claim the anchor colour.
$assert(str_contains($outlinedBlocks, 'blocks-engine-social-source-row') && !str_contains($outlinedBlocks, '"elements":{"link"'), 'The resting link colour is not hoisted to a link control core would override.');
$assert(!str_contains($outlinedStyles, 'color:inherit!important'), 'The anchor colour is not overridden.');

// Issue #8904: each link of a social row answers for itself. An inline SVG on
// a known service's URL is a social link with or without capture evidence, and
// the URL, not a builder's default label, names the service.
$rowCss = '<style>.fa:before{font-family:Icons}.fa-one:before{content:"\\f09a"}.fa-two:before{content:"\\f099"}.social{display:flex}.social a{color:#336699}.own svg{fill:#aa0000}</style>';
$fontOne = '<a href="https://www.facebook.com/example" aria-label="Social link Facebook"><i class="fa fa-one"></i></a>';
$fontTwo = '<a href="https://twitter.com/example" aria-label="Social link Twitter"><i class="fa fa-two"></i></a>';
$svgLink = '<a href="https://open.spotify.com/show/1" aria-label="Social link OpenTable"><svg height="20" viewBox="0 0 10 10"><circle cx="5" cy="5" r="4"/></svg></a>';
$twoPaints = '<a href="https://www.instagram.com/example" aria-label="Instagram"><svg width="20" height="20" viewBox="0 0 24 24"><path fill="#ff0000" d="M0 0h9v9z"/><path fill="#00ff00" d="M9 9h9v9z"/></svg></a>';
$noProfile = '<a href="/contact" aria-label="Contact"><i class="fa fa-two"></i></a>';
$div = static fn(string ...$links): string => $rowCss . '<div class="social">' . implode(' ', $links) . '</div>';
$rows = array(
    // name => html, services in order, native lists, companion markup
    'mixed row' => array($div($fontOne, $fontTwo, $svgLink), array('facebook', 'twitter', 'spotify'), 1),
    'mixed row with capture evidence' => array($div($fontOne, str_replace('<svg ', '<svg data-blocks-engine-capture-glyph-color="#000000" ', $svgLink)), array('facebook', 'spotify'), 1),
    'lone SVG link' => array($div($svgLink), array('spotify'), 1),
    'lone SVG link without geometry' => array('<div class="social"><a href="https://open.spotify.com/show/1"><svg><circle></circle></svg></a></div>', array('spotify'), 1),
    'multi-colour artwork between siblings' => array($div($fontOne, $twoPaints, $fontTwo), array('facebook', 'twitter'), 2),
    'link that is no profile between siblings' => array($div($fontOne, $noProfile, $fontTwo), array('facebook', 'twitter'), 2),
    'multi-colour artwork with text beside an icon' => array($div($fontOne, str_replace('</a>', '<span>Instagram</span></a>', $twoPaints)), array('facebook'), 1),
    'text link that is no profile' => array($div($fontOne, '<a href="/contact">Contact</a>'), array(), 0),
    'contact links without a profile' => array($div($noProfile, '<a href="tel:+123" aria-label="Call"><i class="fa fa-one"></i></a>'), array(), 0),
    'navigation row with a link that is no profile' => array($rowCss . '<nav><div class="social">' . $fontOne . $noProfile . '</div></nav>', array(), 0),
    'navigation row' => array($rowCss . '<nav><ul><li><a href="/a">A</a></li></ul><div class="social">' . $fontOne . $svgLink . '</div></nav>', array('facebook', 'spotify'), 1),
    'list items' => array($rowCss . '<ul class="social"><li>' . $fontOne . '</li><li>' . $twoPaints . '</li></ul>', array('facebook'), 1),
);
foreach ($rows as $name => [$html, $services, $lists]) {
    $converted = (new HtmlTransformer())->transform($html)->toArray();
    $markup = $converted['serialized_blocks'];
    preg_match_all('/<!-- wp:social-link \{.*?"service":"([a-z]+)"/', $markup, $found);
    $assert($services === $found[1], $name . ': services come from the URLs, got ' . json_encode($found[1]));
    $assert($lists === substr_count($markup, '<!-- wp:social-links '), $name . ': adjacent social links share one native list.');
    $assert(!str_contains($markup, 'accessible-link') && !str_contains($markup, 'wp:html'), $name . ': no generated or Custom HTML block.');
    $assert('pass' === $converted['source_reports']['wp_block_validity']['status'], $name . ': blocks stay WordPress-valid.');
}
$mixed = $css((new HtmlTransformer())->transform($rows['mixed row'][0])->toArray());
$assert(str_contains(rawurldecode($mixed), '<circle cx="5" cy="5" r="4">'), 'The mixed row paints the source SVG, not core\'s service glyph.');
$assert(1 === preg_match('/>svg\{background-color:#000000;-webkit-mask:/', $mixed), 'An SVG that ignores the link colour keeps its own beside font glyphs.');
$ownFill = $css((new HtmlTransformer())->transform($div($fontOne, str_replace('<a ', '<a class="own" ', $svgLink)))->toArray());
$assert(str_contains($ownFill, '>svg{background-color:#aa0000;'), 'A stylesheet fill is the glyph\'s own colour.');
$unstyled = $css((new HtmlTransformer())->transform(str_replace('.social a{color:#336699}', '', $rows['mixed row'][0]))->toArray());
$assert(str_contains($unstyled, '>svg{background-color:#000000;'), 'Without an authored link colour the glyph keeps its initial black, not core\'s service colour.');
$split = (new HtmlTransformer())->transform($rows['multi-colour artwork between siblings'][0])->toArray();
$splitBlocks = $split['serialized_blocks'];
$assert(strpos($splitBlocks, 'facebook.com') < strpos($splitBlocks, 'instagram.com') && strpos($splitBlocks, 'instagram.com') < strpos($splitBlocks, 'twitter.com'), 'Split rows keep source order.');
$artwork = implode("\n", array_column($split['assets'], 'content'));
$assert(str_contains($artwork, '#ff0000') && str_contains($artwork, '#00ff00') && str_contains($splitBlocks, '<img'), 'Multi-colour artwork survives as the link\'s image.');

// A glyph that keeps its own markup beside native siblings keeps the paint
// only capture recorded, whether the row splits or stays ordinary links.
$wrapped = '<a href="https://www.instagram.com/example" aria-label="Instagram"><span><svg width="20" height="20" viewBox="0 0 24 24" data-blocks-engine-capture-glyph-color="#abcdef"><path d="M0 0h9v9z"/></svg></span></a>';
foreach (array('split row' => $div($fontOne, $wrapped), 'ordinary row' => $div($wrapped, '<a href="/contact">Contact</a>')) as $name => $html) {
    $assets = (new HtmlTransformer())->transform($html)->toArray()['assets'];
    $assert(str_contains(implode("\n", array_column($assets, 'content')), '#abcdef'), $name . ': the captured paint survives.');
}

// Unsafe source markup never reaches the stylesheet.
$unsafe = (new HtmlTransformer())->transform($row('<svg viewBox="0 0 24 24" onload="alert(1)" ' . $captured . '><path onclick="alert(1)" d="M0 0h9v9z"/></svg>'))->toArray();
$assert(!preg_match('/onload|onclick|alert/i', rawurldecode($css($unsafe))), 'Event attributes must not be carried into the mask.');

if (in_array('--json', $argv, true)) {
    echo json_encode(array('source' => $source, 'result' => $result), JSON_THROW_ON_ERROR);
    exit;
}
$viewBox = array(0.0, 0.0, 24.0, 24.0);
$glyph = 'M2 2h20v20H2z';
$assert(0.0 === SvgPathCoverage::maxCellDifference($glyph, 'nonzero', $glyph, 'nonzero', $viewBox), 'A glyph within budget matches identical artwork.');
$manyCommands = 'M2 2' . str_repeat('h0', 256) . 'h20v20H2z';
$assert(null === SvgPathCoverage::maxCellDifference($glyph, 'nonzero', $manyCommands, 'nonzero', $viewBox), 'Artwork comparison declines at the command budget even for compact paths.');
echo "Native social SVG artwork passed.\n";
