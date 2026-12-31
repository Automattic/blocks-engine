<?php
declare(strict_types=1);

require __DIR__ . '/image-selection-renderer-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetReferenceCanonicalizer;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\ReferenceAnalyzer;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$picture = '<picture class="c1-4 c1-81" style="width:100%">';
$sources = array();
foreach (array('(max-width: 450px)', '(min-width: 451px) and (max-width: 767px)', '(min-width: 768px) and (max-width: 1023px)', '(min-width: 1024px) and (max-width: 1279px)', '(min-width: 1280px) and (max-width: 1535px)', '(min-width: 1536px)') as $i => $media) {
    $srcset = 0 === $i ? '/media/62215-8.webp, /media/62215.jpg 2x, /media/62215.jpg 3x' : '/media/62215-' . ($i + 8) . '.webp, /media/62215-' . ($i + 8) . '.webp 3x';
    $sources[] = array('media' => $media, 'srcset' => $srcset);
    $picture .= '<source media="' . $media . '" srcset="' . $srcset . '">';
}
$picture .= '<img data-ux="Image" src="/media/62215-7.jpg" class="photo" style="aspect-ratio: 3 / 4"></picture>';
foreach (array($picture, '<a class="photo-link" href="/photo">' . $picture . '</a>', '<div class="frame">' . $picture . '</div>', '<figure class="outer"><a href="/photo">' . $picture . '</a></figure>') as $source) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>' . $source . '</main>')))->toArray();
    $markup = $result['serialized_blocks'];
    $assert(!str_contains($markup, '/responsive-media'), 'issue picture stays native');
    $assert(1 === preg_match('~<!-- wp:image (\{.*?\}) -->(.*?)<!-- /wp:image -->~s', $markup, $match), 'issue picture compiles to core/image');
    $attrs = json_decode($match[1], true);
    $selection = $attrs['metadata']['blocksEngineImageSelection'];
    $assert($sources === $selection['sources'], 'ordered sources retain media and exact descriptors');
    // Without a source figure or link, core's figure stands in for the
    // picture and carries its classes; the restored picture adds only sources.
    $standIn = !str_contains($source, '<a') && !str_contains($source, '<figure');
    $pictureClass = $standIn ? '' : 'c1-4 c1-81';
    $assert($pictureClass === ($selection['picture']['class'] ?? ''), 'picture box retains classes unless its figure carries them');
    $assert($standIn === (1 === preg_match('/<figure class="wp-block-image c1-4 c1-81 /', $match[2])), 'stand-in figure carries picture classes');
    $rendered = ($GLOBALS['imageSelectionRenderer'])($match[2], array('attrs' => $attrs));
    $dom = new DOMDocument();
    @$dom->loadHTML($rendered);
    $box = $dom->getElementsByTagName('picture')->item(0);
    $assert($box instanceof DOMElement && $pictureClass === $box->getAttribute('class'), 'renderer restores picture box');
    $assert(6 === $box->getElementsByTagName('source')->length, 'renderer restores all source children');
    foreach ($sources as $i => $attributes) foreach ($attributes as $name => $value) {
        $assert($value === $box->getElementsByTagName('source')->item($i)->getAttribute($name), 'renderer retains source selection');
    }
    $assert('photo' === $box->getElementsByTagName('img')->item(0)->getAttribute('class'), 'image class stays on image');
    if (str_contains($source, '<a')) $assert('a' === $box->parentNode->nodeName, 'picture stays inside link');
    $replacement = str_replace('/media/62215-7.jpg', '/replacement.jpg', $match[2]);
    $assert($replacement === ($GLOBALS['imageSelectionRenderer'])($replacement, array('attrs' => $attrs)), 'replacement retires old picture family');

    // The existing recursive JSON srcset contract must bind every picture URL.
    $tokens = array();
    foreach (array_unique(array_merge(array('/media/62215-7.jpg'), ...array_map(static fn(array $row): array => Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser::urls($row['srcset']), $sources))) as $i => $url) {
        $tokens[] = array('source_path' => ltrim($url, '/'), 'token' => 'image-' . $i);
    }
    $bound = (new AssetReferenceCanonicalizer($tokens))->content($markup, 'index.html');
    $assert(!str_contains($bound, '/media/62215'), 'every selection candidate binds to an asset token');
    $references = (new ReferenceAnalyzer())->htmlReferenceCandidates($source, 'index.html');
    $assert(14 === count($references) - (str_contains($source, '<a') ? 1 : 0), 'asset analysis sees all source candidates and fallback');
}
// A custom element's own picture stays with its runtime. The capture's picture
// offers each device the file it was served, so it is one native image.
foreach (array('' => false, ' data-blocks-engine-capture-device-sources=""' => true) as $mark => $native) {
    $source = '<photo-grid><div class="frame"><picture style="display:contents"' . $mark . '><source media="(max-width:320px)" srcset="/media/cake-phone.webp 1x, /media/cake-phone-2.webp 2x"><img src="/media/cake.webp" srcset="/media/cake.webp 1x, /media/cake-2.webp 2x" class="photo" alt="Cake"></picture></div></photo-grid>';
    $markup = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>' . $source . '</main>')))->toArray()['serialized_blocks'];
    $assert($native === (1 === preg_match('~<!-- wp:image (\{.*?\}) -->(.*?)<!-- /wp:image -->~s', $markup, $match)), 'custom element picture is ' . ($native ? 'one native image: ' : 'left to its runtime: ') . $markup);
    if (!$native) continue;
    $attrs = json_decode($match[1], true);
    $assert(array(array('media' => '(max-width:320px)', 'srcset' => '/media/cake-phone.webp 1x, /media/cake-phone-2.webp 2x')) === $attrs['metadata']['blocksEngineImageSelection']['sources'], 'the phone keeps its own files');
    $rendered = ($GLOBALS['imageSelectionRenderer'])($match[2], array('attrs' => $attrs));
    $assert(1 === substr_count($rendered, '<img') && str_contains($rendered, '<source media="(max-width:320px)" srcset="/media/cake-phone.webp 1x, /media/cake-phone-2.webp 2x">'), 'one image offers the phone its files');
    $assert(!str_contains($markup . $rendered, 'capture-device-sources'), 'the mark is consumed');
}
// Its figure is that of a plain image: a figure without a box, which stands in
// for a picture without one, could not be clicked in the editor.
$figure = static function (string $before, string $after): array {
    $html = '<style>.frame{width:90px;height:90px}.photo{width:100%;height:100%;object-fit:cover}</style><main><div class="frame">' . $before . '<img src="/media/cake.webp" srcset="/media/cake.webp 1x, /media/cake-2.webp 2x" class="photo" id="cake" alt="Cake">' . $after . '</div></main>';
    $markup = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['serialized_blocks'];
    preg_match('~<!-- wp:image (\{.*?\}) -->(.*?)<!-- /wp:image -->~s', $markup, $match);
    return array(json_decode($match[1] ?? '{}', true), $match[2] ?? '');
};
[$plain, $plainMarkup] = $figure('', '');
[$offered, $offeredMarkup] = $figure('<picture style="display:contents" data-blocks-engine-capture-device-sources=""><source media="(max-width:320px)" srcset="/media/cake-phone.webp 1x, /media/cake-phone-2.webp 2x">', '</picture>');
$assert($plainMarkup === $offeredMarkup && ($plain['className'] ?? '') === ($offered['className'] ?? ''), 'the figure is the plain image\'s: ' . $plainMarkup . ' against ' . $offeredMarkup);
$assert(!str_contains($offeredMarkup . json_encode($offered), 'device-image-sources'), 'no note of the compiler ships');
// Markup that ships as it is keeps the picture.
$image = Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization::parseDocument('<body><p><picture data-blocks-engine-capture-device-sources=""><source media="(max-width:320px)" srcset="/a-1.webp 1x"><img src="/a.webp" alt=""></picture></p></body>')->getElementsByTagName('body')->item(0);
Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DeviceImageSources::fold($image);
foreach (array($image->getElementsByTagName('p')->item(0), $image->getElementsByTagName('img')->item(0)) as $shipped) {
    $html = Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom::safeFallbackHtml($shipped);
    $assert(str_contains($html, '<source media="(max-width:320px)" srcset="/a-1.webp 1x">') && 1 === substr_count($html, '</picture>') && !str_contains($html, 'device-image-sources'), 'shipped markup offers the files: ' . $html);
}
$assert(1 === substr_count(($GLOBALS['imageSelectionRenderer'])($offeredMarkup, array('attrs' => $offered)), 'id="cake"'), 'one element has the id');
echo "PASS: native picture selection replay and replacement\n";
