<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;

$core = '.wp-block-image img{vertical-align:bottom;height:auto;max-width:100%}.wp-block-image > figure > a{display:inline-block}.aligncenter{display:table;margin-left:auto;margin-right:auto}';
$image = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="500" height="226"></svg>');
$markup = '<div class="wp-block-image"><figure class="aligncenter size-large"><a href="/destination" target="_blank"><img width="500" height="226" class="wp-image-21358" src="' . $image . '" alt=""></a></figure></div>';
$fixtures = array();
foreach (array(
    'inline' => array('inline', 'bottom', 'inline-block', ''),
    'block' => array('block', 'bottom', 'inline-block', '.wp-block-image img{display:block}'),
    'baseline' => array('inline', 'baseline', 'inline', '.wp-block-image img{vertical-align:baseline}.wp-block-image > figure > a{display:inline;vertical-align:baseline}'),
) as $case => [$expected, $alignment, $linkDisplay, $rule]) {
    $source = '<style>' . $core . $rule . '</style>' . ('baseline' === $case ? str_replace('aligncenter size-large', 'size-large', $markup) : $markup);
    $out = (new HtmlTransformer())->transform($source)->toArray();
    $css = implode("\n", array_column($out['assets'], 'content'));
    $dom = new DOMDocument();
    @$dom->loadHTML($out['serialized_blocks']);
    // Load Core last: source formatting must win by specificity, not load order.
    $cascade = new StaticCssCascade($dom, $css . '.wp-block-image a{display:inline-block}.wp-block-image img{vertical-align:bottom}');
    $style = $cascade->resolve($dom->getElementsByTagName('img')->item(0), array('display', 'vertical-align'), array());
    $linkStyle = $cascade->resolve($dom->getElementsByTagName('a')->item(0), array('display'), array());
    if ($expected !== ($style['display'] ?? '') || $alignment !== ($style['vertical-align'] ?? '') || $linkDisplay !== ($linkStyle['display'] ?? '')) {
        throw new RuntimeException($case . ': linked image lost source presentation: ' . json_encode(array($style, $linkStyle)));
    }
    $fixtures[$case] = array('display' => $expected, 'alignment' => $alignment, 'linkDisplay' => $linkDisplay, 'source' => $source, 'native' => '<style>' . $css . '.wp-block-image a{display:inline-block}.wp-block-image img{vertical-align:bottom}</style>' . $out['serialized_blocks']);
}
if ($path = getenv('LINKED_INLINE_ARTIFACT')) {
    file_put_contents($path, json_encode($fixtures, JSON_THROW_ON_ERROR));
}
// A display:none under a media query hides the image's box-less figure, so a
// heavier rule that only sizes the image cannot bring it back.
$source = '<style>@media(max-width:576px){.wide-only{display:none}}#room img{max-width:100%}</style>'
    . '<main><section id="room"><p>Lead</p><img class="wide-only" src="photo.jpg" width="300" height="200" alt="Photo"></section></main>';
$out = (new HtmlTransformer())->transform($source)->toArray();
$css = str_replace('@media(max-width:576px)', '@media all', implode("\n", array_column($out['assets'], 'content')));
$dom = new DOMDocument();
@$dom->loadHTML($out['serialized_blocks']);
$figure = (new DOMXPath($dom))->query('//figure[img]')->item(0);
if ('none' !== ((new StaticCssCascade($dom, $css))->resolve($figure, array('display'), array())['display'] ?? '')) {
    throw new RuntimeException('An image hidden by a class rule under a media query must hide its box-less figure.');
}
// A class rule moves to the image's figure and an `img` rule stays on the
// leaf. The author's cascade between them decides whether the figure shows.
$shown = static function (string $css, string $markup): string {
    $out = (new HtmlTransformer())->transform('<style>' . $css . '</style><main>' . $markup . '</main>')->toArray();
    $dom = new DOMDocument();
    @$dom->loadHTML($out['serialized_blocks']);
    $cascade = new StaticCssCascade($dom, implode("\n", array_column($out['assets'], 'content')));
    $image = $dom->getElementsByTagName('img')->item(0);
    for ($node = $image; $node instanceof DOMElement && 'main' !== $node->tagName; $node = $node->parentNode) {
        if ('none' === ($cascade->resolve($node, array('display'), array())['display'] ?? '')) {
            return 'hidden by ' . $node->tagName;
        }
    }
    return $image instanceof DOMElement ? 'shown' : 'missing';
};
$plain = '<div class="slide"><img class="photo" src="photo.jpg" width="600" height="600" alt="Photo"></div>';
$linked = '<div class="slide"><a href="#"><img class="photo" src="photo.jpg" width="600" height="600" alt="Photo"></a></div>';
foreach (array(
    'linked image shown by a heavier img rule' => array('.slide img{display:block}.photo{width:100%;display:none}', $linked, true),
    'plain image shown by a heavier img rule' => array('.slide img{display:block}.photo{width:100%;display:none}', $plain, true),
    'image shown by a later lighter important rule' => array('.photo{width:100%;display:none}img{display:block!important}', $plain, true),
    'image hidden by a heavier class rule' => array('.slide img{display:block}.slide .photo{width:100%;display:none}', $plain, false),
    'image hidden by a class rule over a bare img rule' => array('img{display:block}.photo{width:100%;display:none}', $linked, false),
    'image only its class rule hides' => array('.photo{width:100%;display:none}', $linked, false),
) as $case => [$css, $markup, $visible]) {
    $actual = $shown($css, $markup);
    if ($visible !== ('shown' === $actual)) {
        throw new RuntimeException($case . ': ' . $actual);
    }
}
echo "Linked image inline display contract passed.\n";
