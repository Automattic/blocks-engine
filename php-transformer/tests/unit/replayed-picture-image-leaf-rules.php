<?php
declare(strict_types=1);

require __DIR__ . '/image-selection-renderer-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/**
 * core/image keeps an image's classes on its figure, so a source rule naming
 * the image reaches it as the figure's child. The theme puts an art-directed
 * `<picture>` back around that image at render: the rule must reach it there
 * too, linked or not, and a plain image must gain no selector for it.
 */
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$image = '<img class="pic" src="/media/a.jpg" alt="A" width="600" height="400">';
$picture = '<picture><source media="(max-width: 460px)" srcset="/media/small.jpg"><source media="(min-width: 461px)" srcset="/media/large.jpg">' . $image . '</picture>';
foreach (array(
    'plain image' => array($image, false),
    'picture' => array($picture, true),
    'linked picture' => array('<a href="/next">' . $picture . '</a>', true),
) as $label => list($source, $replayed)) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main><div class="slide">' . $source . '</div><p>After</p></main></body></html>',
        'site.css' => '.slide img.pic{display:block}',
    )))->toArray();
    $assert(1 === preg_match('~<!-- wp:image (\{.*?\}) -->(.*?)<!-- /wp:image -->~s', $result['serialized_blocks'], $block), "$label: the source image is a native image");
    $rendered = ($GLOBALS['imageSelectionRenderer'])($block[2], array('attrs' => json_decode($block[1], true)));
    $dom = new DOMDocument();
    // libxml nests what follows a `<source>` inside it.
    @$dom->loadHTML('<div class="slide">' . preg_replace('/<source\b[^>]*>/', '', $rendered) . '</div>');
    $rendered = $dom->getElementsByTagName('img')->item(0);
    $assert($replayed === ('picture' === $rendered->parentNode->nodeName), "$label: only an art-directed image renders in a picture");

    $css = '';
    foreach ($result['assets'] as $asset) if ('site.css' === ($asset['path'] ?? null)) $css .= $asset['content'];
    $reached = false;
    (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body) use ($rendered, &$reached): void {
        if (!str_contains($body, 'display:block')) return;
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
            $match = CssSelectorMatcher::matches($rendered, CssSelectorMatcher::parse(trim($arm)));
            $reached = $reached || ($match['matches'] ?? false);
        }
    });
    $assert($reached, "$label: the source display reaches the rendered image\n$css");
    $assert($replayed === (1 === preg_match('/> :where\(picture\) > img/', $css)), "$label: only a replayed picture adds its image path, at no specificity");
}
echo "PASS: source image rules reach an image inside its replayed picture\n";
