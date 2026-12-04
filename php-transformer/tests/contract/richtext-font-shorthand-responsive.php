<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssCascade;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// A class rule sets `font:32px …` on a rich-text span inside a link and a
// media rule restates only `font-size`. The carrier must not bake the resting
// `font` shorthand inline, or it outranks the breakpoint at every width.
$plan = (new ArtifactCompiler())->compile(array(
    'schema' => ArtifactCompiler::INPUT_SCHEMA,
    'entrypoint' => 'index.html',
    'files' => array(
        array('path' => 'index.html', 'content' => file_get_contents(dirname(__DIR__) . '/fixtures/richtext-font-shorthand-responsive.html')),
    ),
))->toWordPressSitePlanView()['wordpress_site_plan'];

$markup = '';
foreach ($plan['template_parts'] ?? array() as $part) $markup .= $part['canonical_block_markup'] ?? '';
foreach ($plan['pages'] ?? array() as $page) $markup .= $page['canonical_block_markup'] ?? '';
$dom = new DOMDocument();
@$dom->loadHTML(StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($markup));
$xpath = new DOMXPath($dom);
$carriers = array(
    'mark' => $xpath->query('//*[@data-blocks-engine-richtext-marker][contains(concat(" ", normalize-space(@class), " "), " mark ")]')->item(0),
    'name' => $xpath->query('//*[@data-blocks-engine-richtext-marker][contains(concat(" ", normalize-space(@class), " "), " name ")]')->item(0),
);
foreach ($carriers as $label => $carrier) {
    $assert($carrier instanceof DOMElement, 'The .' . $label . ' span is a rich-text carrier.');
    $assert(1 !== preg_match('/(?:^|;)\s*font(?:-size)?\s*:/i', $carrier->getAttribute('style')), 'The .' . $label . ' carrier leaves responsive font declarations to the stylesheet; got style="' . $carrier->getAttribute('style') . '".');
}

// StaticCssCascade does not expand shorthands; spell out the size a `font`
// shorthand sets so inline-vs-media precedence is resolved faithfully.
$expandFont = static fn (string $css): string => (string) preg_replace('/(?<![-\w])font\s*:\s*([0-9.]+(?:px|r?em))([^;}]*)/i', 'font:$1$2;font-size:$1', $css);
foreach ($xpath->query('//*[@style]') as $styled) {
    if ($styled instanceof DOMElement) $styled->setAttribute('style', $expandFont($styled->getAttribute('style')));
}

$enqueued = array();
foreach ($plan['assets'] ?? array() as $asset) {
    if ('css' !== ($asset['kind'] ?? null)) continue;
    foreach ($asset['stylesheet_instances'] ?? array() as $instance) {
        if ('index.html' === ($instance['source_path'] ?? null)) $enqueued[(int) $instance['order']] = $asset['content'];
    }
}
ksort($enqueued);
$expected = array(
    390 => array('mark' => '28px', 'name' => '17px'),
    768 => array('mark' => '32px', 'name' => '17px'),
    1280 => array('mark' => '32px', 'name' => '20px'),
);
foreach ($expected as $width => $sizes) {
    $css = '';
    // StaticCssCascade uses a fixed desktop viewport; apply media at $width.
    (new CssStylesheetTransformer())->visitStyleRules(implode("\n", $enqueued), static function (string $selector, string $body, array $conditions) use (&$css, $width, $expandFont): void {
        foreach ($conditions as $condition) {
            if (1 === preg_match('/^@media\s*(.+)$/is', $condition, $media) && !CssCascade::mediaConditionApplies($media[1], $width, 16)) return;
        }
        $css .= $selector . '{' . $expandFont($body) . '}';
    });
    $cascade = new StaticCssCascade($dom, $css);
    foreach ($sizes as $label => $size) {
        $resolved = $cascade->resolve($carriers[$label], array('font-size'), array());
        $assert($size === ($resolved['font-size'] ?? null), '.' . $label . ' at ' . $width . 'px: expected font-size ' . $size . ', got ' . json_encode($resolved));
    }
}
echo "Rich-text font shorthand responsive cascade passed.\n";
