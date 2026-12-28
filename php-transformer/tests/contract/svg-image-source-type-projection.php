<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;

// #7424: the carousel img rule never selected these five source SVG stars.
$html = '<style>.owl-carousel .owl-item img{display:block}.cc-rating-stars--inactive{display:block}'
    . '.cc-rating-stars__svg{vertical-align:middle}svg{opacity:.8}</style>'
    . '<main><div class="owl-carousel"><div class="owl-item"><img src="photo.png" alt="Product">'
    . '<span class="cc-rating-stars--inactive">'
    . str_repeat('<svg class="cc-rating-stars__svg" width="13" height="13" viewBox="0 0 13 13"><path d="M0 0h13v13H0z"/></svg>', 5)
    . '</span></div></div></main>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$document = new DOMDocument();
@$document->loadHTML('<html><body>' . $result['serialized_blocks'] . '</body></html>');
$xpath = new DOMXPath($document);
$stars = $xpath->query('//img[contains(@src,"inline-svg-")]');
if (5 !== $stars->length) throw new RuntimeException('All five stars must lower to images.');
$css = '';
foreach ($result['assets'] as $asset) {
    if ('css' === ($asset['kind'] ?? '')) $css .= $asset['content'];
}
$rules = array();
(new CssStylesheetTransformer())->transformStyleRules($css, static function (string $prelude, string $body) use (&$rules): string {
    $rules[] = array($prelude, SourceDeclarations::parse($body));
    return $prelude . '{' . $body . '}';
});
$cascaded = static function (DOMElement $element, string $property) use (&$rules): ?string {
    $winner = null;
    $weight = -1;
    foreach ($rules as [$prelude, $declarations]) {
        if (! isset($declarations[$property])) continue;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
            $parsed = CssSelectorMatcher::parse(trim($selector));
            if (! $parsed['supported'] || ! CssSelectorMatcher::matches($element, $parsed)['matches']) continue;
            $specificity = CssSelectorMatcher::specificity($parsed);
            if ($specificity >= $weight) {
                $winner = $declarations[$property];
                $weight = $specificity;
            }
        }
    }
    return $winner;
};
foreach ($stars as $star) {
    if (! in_array($cascaded($star, 'display'), array('inline', 'inline-block'), true)) {
        throw new RuntimeException('SVG stars must remain on one line, not acquire source img display:block.');
    }
    if ('middle' !== $cascaded($star, 'vertical-align') || '.8' !== $cascaded($star, 'opacity')) {
        throw new RuntimeException('SVG replacements must retain their own class and svg type rules.');
    }
}
$photo = $xpath->query('//img[@src="photo.png"]')->item(0);
if (! $photo instanceof DOMElement || 'block' !== $cascaded($photo, 'display')) {
    throw new RuntimeException('The carousel img rule must still apply to the source img.');
}

// The reverse: an svg rule sizes the icon it selected, not a source img in a
// flex or grid container, whose transparent figure takes flex item rules.
foreach (array('svg', '.row svg') as $selector) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' =>
        '<style>' . $selector . '{width:21px;height:21px;flex:none}img{width:100%}.row{display:grid;grid-template-columns:32% 1fr 1fr}</style>'
        . '<main><div class="row"><svg viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg><p>Call us</p></div>'
        . '<div class="row"><img src="portrait.png" alt="Portrait"><p>About Ada</p><p>Her work</p></div></main>',
    )))->toArray();
    @$document->loadHTML('<html><body>' . $result['serialized_blocks'] . '</body></html>');
    $xpath = new DOMXPath($document);
    $rules = array();
    foreach ($result['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? '')) continue;
        (new CssStylesheetTransformer())->transformStyleRules((string) $asset['content'], static function (string $prelude, string $body) use (&$rules): string {
            $rules[] = array($prelude, SourceDeclarations::parse($body));
            return $prelude . '{' . $body . '}';
        });
    }
    $photo = $xpath->query('//figure[contains(@class,"wp-block-image")]/img[@src="portrait.png"]')->item(0);
    $icon = $xpath->query('//figure[contains(@class,"wp-block-image")]/img[contains(@src,"inline-svg-")]')->item(0);
    if (! $photo instanceof DOMElement || ! $icon instanceof DOMElement) throw new RuntimeException('The photo and the icon must lower to core/image.');
    foreach (array($photo, $photo->parentNode) as $box) {
        foreach (array('width', 'height', 'flex') as $property) {
            if (in_array($cascaded($box, $property), array('21px', 'none'), true)) {
                throw new RuntimeException("A {$selector} rule must not set {$property} on a source img: " . $box->nodeName);
            }
        }
    }
    if ('21px' !== $cascaded($icon, 'width') || '21px' !== $cascaded($icon, 'height')) {
        throw new RuntimeException("A {$selector} rule must still size the icon.");
    }
}
echo "SVG image source type projection contract passed.\n";
