<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// An author-styled `<em>` holds a RichText marker carrier. Its marker rule
// carries `font-size:1.02em`; the rule must size the line once: on the carrier
// whatever its tag, and not on the kept `<em>` around it as well.
$html = <<<'HTML'
<!doctype html><html><head><style>
.hero h1{font:400 60px/1.1 Georgia,serif}
.hero h1 em{color:#244b3c;letter-spacing:-.043em;font-size:1.02em;display:block}
.hero h1 .headline{display:grid}
.headline-base,.headline-typed{grid-area:1/1;padding-right:.12em}
.headline-typed{visibility:hidden}
</style></head><body>
<main><section class="hero"><h1>Advertise on screens <em class="headline" data-active="true"><span class="headline-base">inside local businesses.</span><span class="headline-typed" aria-hidden="true">inside local gyms.</span></em></h1></section></main>
</body></html>
HTML;

$plan = (new ArtifactCompiler())->compile(array(
    'schema' => ArtifactCompiler::INPUT_SCHEMA,
    'entrypoint' => 'index.html',
    'files' => array(array('path' => 'index.html', 'content' => $html)),
))->toWordPressSitePlanView()['wordpress_site_plan'];

$markup = '';
foreach ($plan['template_parts'] ?? array() as $part) $markup .= $part['canonical_block_markup'] ?? '';
foreach ($plan['pages'] ?? array() as $page) $markup .= $page['canonical_block_markup'] ?? '';
$dom = new DOMDocument();
@$dom->loadHTML(StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($markup));
$xpath = new DOMXPath($dom);
$carrier = $xpath->query('//h1//*[contains(concat(" ", normalize-space(@class), " "), " headline ")]')->item(0);
$em = $xpath->query('//h1//em')->item(0);
$assert($carrier instanceof DOMElement && $em instanceof DOMElement, 'The heading and its emphasised line survive; got ' . $markup);

$enqueued = array();
foreach ($plan['assets'] ?? array() as $asset) {
    if ('css' !== ($asset['kind'] ?? null)) continue;
    foreach ($asset['stylesheet_instances'] ?? array() as $instance) {
        if ('index.html' === ($instance['source_path'] ?? null)) $enqueued[(int) $instance['order']] = $asset['content'];
    }
}
ksort($enqueued);
$cascade = new StaticCssCascade($dom, implode("\n", $enqueued));
$sizes = array();
for ($node = $carrier; $node instanceof DOMElement && 'h1' !== $node->tagName; $node = $node->parentNode) {
    $sizes[] = $cascade->resolve($node, array('font-size'), array())['font-size'] ?? '';
}
$assert(array('1.02em') === array_values(array_filter($sizes)), 'The line is sized 1.02em once; got ' . json_encode($sizes) . ' on ' . $dom->saveHTML($em));
echo "RichText marker carrier of any tag passed.\n";
