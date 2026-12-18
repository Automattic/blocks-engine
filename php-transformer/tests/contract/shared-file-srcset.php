<?php
declare(strict_types=1);

require dirname(__DIR__) . '/unit/image-selection-renderer-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$descriptors = array('120w', '240w', '480w', '640w', '800w');
$logoPath = '/media/388028-10.png';
$srcset = implode(', ', array_map(static fn(string $width): string => $logoPath . '?srcset=' . $width . ' ' . $width, $descriptors));
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
// SSI's receipt-backed intake maps all candidates for the verified original
// through the image's src before handing the document to the compiler.
$srcset = SrcsetParser::rewrite($srcset, static fn(): string => $logoPath);
$html = '<header data-blocks-engine-node-id="n58"><a class="header-image-wrapper" href="/index.html" data-blocks-engine-node-id="n59">'
    . '<img alt="Logo" data-original-height="224" data-original-width="224" src="' . $logoPath . '" srcset="' . $srcset . '" data-blocks-engine-node-id="n60"></a></header>'
    . '<main><h1>Home</h1><img alt="Hero" src="/media/hero.png" srcset="/media/hero.png 1x, /media/hero-large.png 2x"></main>';
// The captured boxes predate the export's distinct candidate URLs. They can
// size the editor placeholder, but should not replace frontend selection.
$tree = array(
    'schema' => 'blocks-engine/box-tree/v2',
    'source_path' => 'website/index.html',
    'source_hash' => hash('sha256', $html),
    'viewports' => array('mobile' => array('width' => 402, 'height' => 681), 'desktop' => array('width' => 1440, 'height' => 900)),
    'styles' => array(array('display' => 'inline', 'width' => '112.5625px'), array('display' => 'inline', 'width' => '403.203125px')),
    'nodes' => array(
        'n58' => array('children' => array('n59')),
        'n59' => array('children' => array('n60')),
        'n60' => array('children' => array(), 'viewports' => array(
            'mobile' => array('border_box' => array('x' => 16, 'y' => 72, 'width' => 112.5625, 'height' => 112.5625), 'used_styles' => 0),
            'desktop' => array('border_box' => array('x' => 417, 'y' => 110, 'width' => 403.203125, 'height' => 403.203125), 'used_styles' => 1),
        )),
    ),
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    'website/index.html' => $html,
    'website/box-tree/index.json' => json_encode($tree, JSON_THROW_ON_ERROR),
    'website' . $logoPath => $png,
    'website/media/hero.png' => $png,
    'website/media/hero-large.png' => $png,
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$asset = array_column($plan['assets'], null, 'source_path')['website' . $logoPath];
$token = WordPressSitePlan::TOKEN_PREFIX . $asset['token'] . '}}';
$headerWrite = array_column($plan['writes'], null, 'target_path')['parts/header.html']['payload']['data'] ?? '';
$expectedSelection = implode(', ', array_map(static fn(string $width): string => $token . '?srcset=' . $width . ' ' . $width, $descriptors));
$assert(str_contains($headerWrite, '"blocksEngineImageSelection":{"src":"' . $token . '","srcset":"' . $expectedSelection . '"'), 'The portable header write keeps every query on the same asset token.');
$attachment = 'https://example.test/uploads/logo.png';
$resolved = (new WordPressSitePlanResolver())->resolve($plan, array(
    'theme_uri' => 'https://example.test/wp-content/themes/import',
    'attachment_resolutions' => array($asset['token'] => array('id' => 42, 'url' => $attachment)),
));
$header = array_column($resolved['template_parts'], 'resolved_block_markup', 'slug')['header'] ?? '';
$assert(1 === preg_match('~<!-- wp:image (\{.*?\}) -->(.*?)<!-- /wp:image -->~s', $header, $block), 'The public plan resolves a native header image: ' . $header);
$assert(str_contains($block[2], 'blocks-engine-synthetic-image-figure') && str_contains($block[2], 'blocks-engine-linked-image-figure') && str_contains($block[2], 'header-image-wrapper'), 'The header uses the native linked-image figure: ' . $block[2]);
$attrs = json_decode($block[1], true, 512, JSON_THROW_ON_ERROR);
$rendered = ($GLOBALS['imageSelectionRenderer'])($block[2], array('blockName' => 'core/image', 'attrs' => $attrs));
$tag = new WP_HTML_Tag_Processor($rendered);
$assert($tag->next_tag('IMG') && $attachment === $tag->get_attribute('src') && null === $tag->get_attribute('sizes'), 'The rendered fallback uses the attachment and does not invent sizes: ' . $rendered);
$candidates = SrcsetParser::parse($tag->get_attribute('srcset') ?? '');
$assert($descriptors === array_column($candidates, 'descriptor'), 'Candidate order and descriptors survive render: ' . $rendered);
$assert(array_map(static fn(string $width): string => $attachment . '?srcset=' . $width, $descriptors) === array_column($candidates, 'url'), 'Each candidate retains its distinct query on the same attachment: ' . $rendered);

$page = $resolved['pages'][0]['resolved_block_markup'];
$assert(1 === preg_match('~<!-- wp:image (\{.*?\}) -->(.*?)<!-- /wp:image -->~s', $page, $hero), 'The distinct-file family still resolves as a native image: ' . $page);
$heroAttrs = json_decode($hero[1], true, 512, JSON_THROW_ON_ERROR);
$heroHtml = ($GLOBALS['imageSelectionRenderer'])($hero[2], array('blockName' => 'core/image', 'attrs' => $heroAttrs));
$tag = new WP_HTML_Tag_Processor($heroHtml);
$expectedHero = 'https://example.test/wp-content/themes/import/assets/website/media/hero.png 1x, https://example.test/wp-content/themes/import/assets/website/media/hero-large.png 2x';
$assert($tag->next_tag('IMG') && $expectedHero === $tag->get_attribute('srcset'), 'Candidates for distinct files keep their ordinary resolved URLs: ' . $heroHtml);

echo "Shared-file srcset contract passed.\n";
