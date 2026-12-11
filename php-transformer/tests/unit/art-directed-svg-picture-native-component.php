<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A deep repeated layer collection whose items are art-directed pictures and
// text. One picture switches between two SVG renditions by viewport. SVG is a
// known image type, so its picture replays through core/image selection
// metadata like a raster one and the collection stays native instead of
// freezing into one raw-HTML generated gallery block.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 5" width="100" height="50"><path d="M0 0h10v5H0z"/></svg>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => file_get_contents(dirname(__DIR__) . '/fixtures/repeated-layers-art-directed-svg-picture.html'),
    'media/shape.svg' => $svg,
    'media/shape-mobile.svg' => $svg,
)))->toArray();
$markup = $result['serialized_blocks'];

$assert(!preg_match('~<!-- wp:[a-z0-9-]+/(?:gallery|collection)-~', $markup), 'repeated layers stay native instead of a raw-HTML generated component');
$assert(!str_contains($markup, '/responsive-media'), 'art-directed SVG picture lowers to core/image');
$assert(3 === preg_match_all('~<!-- wp:image ~', $markup), 'every picture becomes an editable image');
$assert(2 === preg_match_all('~<!-- wp:paragraph ~', $markup) && str_contains($markup, 'Contact me') && str_contains($markup, 'About the artist'), 'layer text stays editable paragraphs');

$svgImage = null;
foreach (preg_match_all('~<!-- wp:image (\{.*?\}) -->~', $markup, $matches) ? $matches[1] : array() as $json) {
    $attrs = json_decode($json, true);
    if (str_ends_with((string) ($attrs['metadata']['blocksEngineImageSelection']['src'] ?? ''), 'shape.svg')) $svgImage = $attrs;
}
$assert(null !== $svgImage, 'SVG picture keeps its fallback as the image selection');
$sources = $svgImage['metadata']['blocksEngineImageSelection']['sources'] ?? array();
$assert(1 === count($sources) && '(max-width:767px)' === $sources[0]['media'] && str_ends_with($sources[0]['srcset'], 'shape-mobile.svg'), 'SVG picture replays its viewport source');

echo "PASS: art-directed SVG picture keeps a repeated collection native\n";
