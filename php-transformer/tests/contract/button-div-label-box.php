<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};

foreach ( array(
    'absolute link' => array('a', 'href="#"', 'position', 'absolute', ''),
    'fixed role button' => array('a', 'href="#" role="button"', 'position', 'fixed', ''),
    'native fill' => array('button', 'type="button"', 'background-color', '#123456', ''),
    'media border' => array('button', 'type="button"', 'border-top', '2px solid currentcolor', 'media'),
    'device shadow' => array('a', 'href="#"', 'box-shadow', '0 0 3px currentcolor', 'device'),
    'plain label' => array('a', 'href="#"', 'color', 'red', ''),
) as $case => [$tag, $attrs, $property, $value, $scope] ) {
    $selector = 'absolute link' === $case ? '.bar .it div.nm' : '.bar .it .nm';
    $device = 'data-blocks-engine-capture-device-document="desktop"';
    $rule = ( 'device' === $scope ? ':where([' . $device . ']) ' : '' ) . $selector . '{' . $property . ':' . $value . '}';
    $media = '@media (max-width:300px)';
    $css = '.bar .it{display:inline-flex;position:relative}.ico{width:12px}'
        . ( 'media' === $scope ? $media . '{' . $rule . '}' : $rule );
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body>'
        . ( 'device' === $scope ? '<div ' . $device . ' data-blocks-engine-capture-document-scope="">' : '' )
        . '<div class="bar"><' . $tag . ' class="it cta-button" ' . $attrs . '><div class="nm">Open</div>'
        . '<span class="ico" aria-hidden="true"><svg width="12" height="8" viewBox="0 0 12 8"><path d="M0 0h12v8H0z"/></svg></span>'
        . '</' . $tag . '></div>' . ( 'device' === $scope ? '</div>' : '' ) . '</body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $assert('pass' === (new BlockValidityValidator())->validateBlocks($result['blocks'])['status'], "$case: invalid blocks");
    $markup = $result['serialized_blocks'];
    $dom = HtmlSerialization::parseDocument($markup);
    $xpath = new DOMXPath($dom);
    $control = $xpath->query('//' . $tag . '[contains(@class,"wp-block-button__link")]')->item(0);
    $assert($control instanceof DOMElement && 1 === $control->getElementsByTagName('img')->length, "$case: missing native control or icon\n$markup");
    if ( 'color' === $property ) {
        $assert($control->firstChild instanceof DOMText && 'Open' === $control->firstChild->textContent, "$case: expected bare text\n$markup");
        continue;
    }
    $label = $control->firstChild;
    $assert($label instanceof DOMElement && 'span' === $label->tagName && in_array('nm', explode(' ', $label->getAttribute('class')), true) && 'Open' === $label->textContent, "$case: missing label carrier\n$markup");

    $matched = false;
    foreach ( $result['source_reports']['wordpress_site_plan']['assets'] as $asset ) {
        if ( 'css' !== $asset['kind'] || 'editor' === ($asset['stylesheet_target'] ?? '') ) continue;
        (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body, array $conditions) use ($label, $property, $value, $scope, $media, &$matched): void {
            $declared = strtolower(SourceDeclarations::verbatim($body)[$property] ?? '');
            if ( ( $declared !== $value && ! ( str_starts_with($declared, 'var(') && str_ends_with($declared, ',' . $value . ')') ) )
                || ( 'media' === $scope && ! in_array($media, $conditions, true) ) ) return;
            foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm ) {
                $match = CssSelectorMatcher::matches($label, CssSelectorMatcher::parse(trim($arm)));
                $matched = $matched || ($match['supported'] && $match['matches']);
            }
        });
    }
    $assert($matched, "$case: no delivered author rule matches the label");
}

// The icon's box keeps its author size: a span is inline, a div was a block.
foreach ( array( 'width:100%;height:100%' => true, 'width:100%;display:inline-flex' => false, 'color:red' => false ) as $box => $stated ) {
    $html = '<!doctype html><html><head><style>.it{position:relative;display:block;width:44px;height:44px}.disc{position:relative;' . $box . '}.disc svg{position:absolute;left:50%}</style></head><body>'
        . '<a role="button" tabindex="0" class="it cta-button"><div class="disc"><svg width="12" height="8" viewBox="0 0 12 8"><path d="M0 0h12v8H0z"/></svg></div><div>Open</div></a></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $assert('pass' === (new BlockValidityValidator())->validateBlocks($result['blocks'])['status'], "icon box $box: invalid blocks");
    $disc = (new DOMXPath(HtmlSerialization::parseDocument($result['serialized_blocks'])))->query('//span[contains(@class,"disc")]')->item(0);
    $assert($disc instanceof DOMElement && $stated === str_contains($disc->getAttribute('style'), 'display:block'), "icon box $box: " . $result['serialized_blocks']);
}

echo "Button div label box contract passed\n";
