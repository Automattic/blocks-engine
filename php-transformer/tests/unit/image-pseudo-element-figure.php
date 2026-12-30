<?php
declare(strict_types=1);

/**
 * An <img> renders no ::before/::after, but the figure core/image wraps around
 * it wears its classes and does. An author pseudo-element rule must reach its
 * other subjects and never that figure, with or without a device gate.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\DeviceGateRender;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;

$gate = 'data-blocks-engine-capture-device-document';

/** @return array{reached: list<string>, selectors: list<string>} Classes and tag of each element the emitted pseudo-element rules match. */
$import = static function (string $selector, bool $gated, int $images) use ($gate): array {
    $body = '<main><div class="wrap">'
        . str_repeat('<img class="photo" src="https://example.test/a.jpg" width="40" height="30" alt="">', $images)
        . '<div class="photo">Text</div></div>'
        . '<picture class="host"><img class="inner" src="https://example.test/b.jpg" width="40" height="30" alt=""></picture>'
        . '<figure class="frame"><img class="inner" src="https://example.test/c.jpg" width="40" height="30" alt=""></figure></main>';
    $html = '<!doctype html><html><head><style>' . ($gated ? ':where([' . $gate . '="desktop"]) ' : '') . $selector
        . '{content:"";letter-spacing:7px}</style></head><body>';
    foreach ($gated ? array('desktop', 'mobile') : array('') as $device) {
        $html .= $gated ? '<div ' . $gate . '="' . $device . '" data-blocks-engine-capture-document-scope="">' . $body . '</div>' : $body;
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html . '</body></html>')))->toArray()['source_reports']['wordpress_site_plan'];
    $css = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) $asset['content'] : '', $plan['assets']));
    // The cascade helper resolves elements only, so read each rule as one on
    // the element its pseudo-element originates from.
    $selectors = array();
    $originating = '';
    (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body) use (&$selectors, &$originating): void {
        if (!str_contains($body, 'letter-spacing:7px')) return;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
            $selectors[] = trim($arm);
            $originating .= preg_replace('/::?(?:before|after)\s*$/', '', trim($arm)) . '{letter-spacing:7px}';
        }
    });
    $document = new DOMDocument();
    @$document->loadHTML('<html><body>' . DeviceGateRender::markup((string) $plan['pages'][0]['canonical_block_markup']) . '</body></html>');
    $cascade = new StaticCssCascade($document, $originating);
    $reached = array();
    foreach ((new DOMXPath($document))->query('//body//*[not(self::img)]') as $element) {
        if ('7px' !== ($cascade->resolve($element, array('letter-spacing'), array())['letter-spacing'] ?? '')) continue;
        $authored = array_intersect(preg_split('/\s+/', $element->getAttribute('class')) ?: array(), array('photo', 'host', 'frame'));
        $reached[] = ('figure' === $element->tagName ? 'figure' : 'text') . '.' . implode('.', $authored);
    }
    return array('reached' => $reached, 'selectors' => $selectors);
};

$failures = 0;
foreach (array(
    'class subject' => array('.photo::before', array('text.photo')),
    'legacy syntax' => array('.photo:after', array('text.photo')),
    'descendant subject' => array('.wrap .photo::before', array('text.photo')),
    'universal subject' => array('.wrap > *::before', array('text.photo')),
    'typed image subject' => array('img.photo::before', array()),
    'picture that owns its figure' => array('.host::before', array('figure.host')),
    'source figure' => array('.frame::before', array('figure.frame')),
    'image inside a wrapper that owns the figure' => array('.inner::before', array()),
    'image and wrapper subjects' => array(':is(.photo,.host,.frame)::before', array('text.photo', 'figure.host', 'figure.frame')),
) as $label => [$selector, $expected]) {
    foreach (array('ungated' => false, 'gated' => true) as $scope => $gated) {
        $few = $import($selector, $gated, 2);
        $many = $import($selector, $gated, 12);
        if ($expected !== $few['reached'] || $expected !== $many['reached']) {
            fwrite(STDERR, "FAIL: {$scope} {$label} reaches " . json_encode($few['reached']) . ' through ' . json_encode($few['selectors']) . "\n");
            ++$failures;
        }
        if (array() === $few['selectors'] || $few['selectors'] !== $many['selectors']) {
            fwrite(STDERR, "FAIL: {$scope} {$label} selectors depend on the number of images: " . json_encode(array($few['selectors'], $many['selectors'])) . "\n");
            ++$failures;
        }
    }
}
if (0 === $failures) echo "image-pseudo-element-figure: ok\n";
exit($failures ? 1 : 0);
