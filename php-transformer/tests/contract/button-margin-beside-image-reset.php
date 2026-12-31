<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A button's margin spaces its outermost block. A rule that also reaches an
// image moves the image's margin to the image leaf; the button's stays where a
// page without images puts it, so both pages give the same button one class.
$transform = static function (string $css, string $content): array {
    $result = (new HtmlTransformer())->transform('<style>' . $css . '.skip{position:absolute;width:0;height:0}</style><div><button class="skip" id="skip">Skip</button>' . $content . '</div>')->toArray();
    preg_match('/blocks-engine-control-[a-f0-9]{12}-\d+/', $result['serialized_blocks'], $marker);
    if (!isset($marker[0])) throw new RuntimeException('The button carries a marker: ' . $result['serialized_blocks']);
    $margins = array();
    foreach ($result['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? '')) continue;
        (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use (&$margins, $marker): void {
            if (!str_starts_with($body, 'margin:')) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) if (str_contains($arm, $marker[0])) $margins[] = trim($arm) . '{' . $body . '}';
        });
    }
    return array('marker' => $marker[0], 'margins' => $margins, 'blocks' => $result['serialized_blocks']);
};
$photo = '<p>Text</p><img src="a.jpg" alt="A" width="200" height="100">';
foreach (array(
    'type reset'     => 'p,button,img{margin:0}',
    'scoped reset'   => 'div p,div button,div img{margin:0}',
    'class spacing'  => '.skip,img{margin:12px}',
) as $name => $css) {
    $without = $transform($css, '<p>Text</p>');
    $with = $transform($css, $photo);
    if (!str_contains($with['blocks'], 'wp:image')) throw new RuntimeException($name . ': the page has an image.');
    if (array() === $with['margins'] || array() !== preg_grep('/wp-block-button__link/', $with['margins'])) {
        throw new RuntimeException($name . ': the margin belongs on the button wrapper: ' . json_encode($with['margins']));
    }
    if ($without['marker'] !== $with['marker']) {
        throw new RuntimeException($name . ': an image elsewhere on the page renamed the button: ' . json_encode(array($without['margins'], $with['margins'])));
    }
}
echo "button-margin-beside-image-reset: ok\n";
