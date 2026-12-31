<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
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

// A replayed ancestor class changes the metrics of the visible label run.
// The hidden measuring run keeps the label a sequence of source elements.
$deviceClasses = '{"desktop":"frame","mobile":"frame compact"}';
$button = static fn (string $box, string $text): string => '<button class="action"><div' . $box . '><div class="caption">'
    . '<span class="measure" aria-hidden="true">' . $text . '</span><span>' . $text . '</span></div></div></button>';
$html = '<!doctype html><html><head><style>.action{display:flex;align-items:center;padding:12px;border:0;width:320px}'
    . '.frame,.caption{overflow:hidden;width:100%}.caption{font:18px/1.5 sans-serif;text-align:start}'
    . '.frame.compact .caption:where(:not([style*="font-size"])){font-size:15px!important}'
    . '.measure{display:block;height:0;visibility:hidden;width:fit-content}</style></head><body>'
    . $button(' class="frame" ' . CaptureEvidence::DEVICE_CLASS . '="' . htmlspecialchars($deviceClasses, ENT_QUOTES) . '"', 'Browse books')
    . $button(' class="frame"', 'Browse maps') . '</body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$assert('pass' === (new BlockValidityValidator())->validateBlocks($result['blocks'])['status'], 'Device label buttons must be valid native blocks.');
$markup = $result['serialized_blocks'];
$styles = implode("\n", array_column(array_filter($result['source_reports']['wordpress_site_plan']['assets'],
    static fn (array $asset): bool => 'css' === $asset['kind'] && 'editor' !== ($asset['stylesheet_target'] ?? '')), 'content'));
$xpath = new DOMXPath(HtmlSerialization::parseDocument($markup));
$control = $xpath->query('//button[contains(@class,"wp-block-button__link")][contains(.,"Browse maps")]')->item(0);
$assert($control instanceof DOMElement && !str_contains(SourceDeclarations::inline($control)['font-size'] ?? '', '15px')
    && 0 === $xpath->query('.//*[contains(concat(" ", @class, " "), " frame ")]', $control)->length, 'The static outer wrapper still folds.');

$browser = '<!doctype html><style>' . $styles . '</style>' . $markup . <<<'HTML'
<script>
const read = () => Array.from(document.querySelectorAll('button .caption'), node => {
    const style = getComputedStyle(node);
    const range = document.createRange();
    range.selectNodeContents(node.lastChild);
    const inset = range.getBoundingClientRect().left - node.closest('button').getBoundingClientRect().left;
    return [style.fontSize, style.lineHeight, inset];
});
const desktop = read();
for (const frame of document.querySelectorAll('[data-blocks-engine-capture-device-class]')) {
    const variants = JSON.parse(frame.getAttribute('data-blocks-engine-capture-device-class'));
    frame.className = variants.mobile;
}
document.body.dataset.result = JSON.stringify([desktop, read()]);
</script>
HTML;
$temp = tempnam(sys_get_temp_dir(), 'button-device-label-');
$file = $temp . '.html';
unlink($temp);
try {
    file_put_contents($file, $browser);
    $output = HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '[data-result]');
    preg_match('/data-result="([^"]+)"/', $output, $match);
    $metrics = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
    $assert(array(
        array(array('18px', '27px', 12), array('18px', '27px', 12)),
        array(array('15px', '22.5px', 12), array('18px', '27px', 12)),
    ) === $metrics, 'The changing label follows device typography without shifting the text inset: ' . json_encode($metrics));
} finally {
    unlink($file);
}

echo "Button div label box contract passed\n";
