<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;

// A static data predicate keys an image's presentation. The native image does
// not carry the attribute; its marker moves to the figure, and the image's own
// declarations must reach the img through that marker, whether the selector
// names the img type or only the attribute.
$image = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="100" height="84"></svg>');
$cases = array(
    'type and attribute subject' => array(
        '<style>.fill{position:relative;overflow:hidden;aspect-ratio:16/9}'
        . '.fill > img[data-fill="width"]{width:100%!important;height:auto!important;top:50%!important;transform:translateY(-50%)!important}</style>'
        . '<div class="fill"><img data-fill="width" src="' . $image . '" alt=""></div>',
        'transform',
        'translateY(-50%)',
    ),
    // A banner image whose height the source sizes past its natural ratio,
    // per viewport, through an attribute-only selector: the figure is the
    // banner's box, the height belongs to the img inside it.
    'attribute-only subject' => array(
        '<style>.banner{position:relative;overflow:hidden;min-height:320px}'
        . '.banner figure{position:absolute;top:0;right:0;bottom:0;left:0;margin:0}'
        . '@media (max-width:766px){[data-fit="banner"]{height:545px !important}}'
        . '@media (min-width:767px){[data-fit="banner"]{height:max(648px,66.64vw) !important}}</style>'
        . '<div class="banner"><figure style="overflow:hidden"><img data-fit="banner" src="' . $image . '" alt="" style="position:relative;width:100%"></figure><p>Headline</p></div>',
        'height',
        'max(648px,66.64vw)',
    ),
);
foreach ($cases as $name => [$source, $property, $expected]) {
    $out = (new HtmlTransformer())->transform($source)->toArray();
    $css = implode("\n", array_column($out['assets'], 'content'));
    $dom = new DOMDocument();
    @$dom->loadHTML($out['serialized_blocks']);
    $cascade = new StaticCssCascade($dom, '.wp-block-image img{height:auto;max-width:100%}' . $css);
    $style = $cascade->resolve($dom->getElementsByTagName('img')->item(0), array($property), array());
    if ($expected !== preg_replace('/\s*!important$/', '', (string) ($style[$property] ?? ''))) {
        throw new RuntimeException("{$name}: attribute-keyed image declarations did not reach the native image: " . json_encode($style));
    }
    $figure = $cascade->resolve($dom->getElementsByTagName('figure')->item(0), array($property), array());
    if ($expected === preg_replace('/\s*!important$/', '', (string) ($figure[$property] ?? ''))) {
        throw new RuntimeException("{$name}: attribute-keyed image declarations also painted the image's figure: " . json_encode($figure));
    }
}
echo "Attribute-keyed image leaf contract passed.\n";
