<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;

/**
 * A device-gated rule places a link button that has a source id.
 *
 * Device captures scope every author rule to
 * `:where([data-blocks-engine-capture-device-document="desktop"])`. Here the
 * rule places a grid item, `<a id="cta" class="cta">`, at the far end of its
 * row with `justify-self` and `margin-left`. The link becomes core/button.
 * Its outer box spacing belongs to the generated core/buttons wrapper, the
 * layout item.
 *
 * core/button keeps the source id as its `anchor`, so the id ends up on the
 * inner `.wp-block-button`, not on `.wp-block-buttons`. A wrapper arm written
 * as `#cta.wp-block-buttons` matches no element, and the button falls back to
 * the start of the row.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$gate = ':where([data-blocks-engine-capture-device-document="desktop"]) ';
$css = $gate . '#main :where(.row){display:grid;grid-template-columns:1fr;width:1000px}'
    . $gate . '#main :where(.cta){justify-self:start;margin-left:80%;grid-area:1/1/2/2;'
    . 'display:flex;padding:8px 16px;border:1px solid #fff;border-radius:999px;color:#fff;background:#525a2a;text-decoration:none}';
$html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Header</title><style>' . $css . '</style></head><body>'
    . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">'
    . '<main id="main"><div class="row"><a href="/contact/" id="cta" class="cta button"><span class="label">Pre-order now</span></a></div>'
    . '<p>Body copy.</p></main></div></body></html>';

$result = (new ArtifactCompiler())->compile(array('files' => array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html))))->toArray();
$markup = (string) $result['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'];
$projected = '';
foreach ($result['assets'] as $asset) {
    if (str_starts_with((string) $asset['path'], 'inline/')) $projected .= (string) $asset['content'];
}

$assert(str_contains($markup, 'wp-block-buttons'), 'The link button becomes core/button. Got: ' . $markup);

$document = new DOMDocument();
@$document->loadHTML('<html><body><div data-be-d="desktop">' . $markup . '</div></body></html>');
$xpath = new DOMXPath($document);
$wrapper = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-buttons ")]')->item(0);
$assert($wrapper instanceof DOMElement, 'The core/buttons wrapper is rendered.');

$cascade = new StaticCssCascade($document, $projected);
$style = $cascade->resolve($wrapper, array('margin-left', 'justify-self', 'grid-area'), array());
$assert('80%' === ($style['margin-left'] ?? ''), 'The device rule places the core/buttons wrapper with margin-left:80%. Got: ' . json_encode($style) . "\nCSS: " . $projected);
$assert('start' === ($style['justify-self'] ?? ''), 'The device rule keeps justify-self on the core/buttons wrapper. Got: ' . json_encode($style));

// The link is the painted surface; the wrapper spacing never reaches it.
$link = $xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " wp-block-button__link ")]')->item(0);
$assert($link instanceof DOMElement, 'The core/button link is rendered.');
$linkStyle = $cascade->resolve($link, array('margin-left'), array());
$assert('80%' !== ($linkStyle['margin-left'] ?? ''), 'The wrapper margin is not repeated on the link. Got: ' . json_encode($linkStyle));

echo "device-gated control wrapper id target: ok\n";
