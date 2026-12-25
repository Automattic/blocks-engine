<?php
declare(strict_types=1);

// #6455: a source iframe no oEmbed provider serves (a Google Maps embed) was
// imported as the generated `<namespace>/visual-iframe` block, which an editor
// can only change through the importer's own block. It is a core/embed of its
// URL, and the generated theme renders the source's own bare iframe from it.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture;
use Automattic\BlocksEngine\PhpTransformer\WordPress\EmbedFrameMetadata;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    ++$assertions;
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};

$url = 'https://maps.google.com/maps?ll=40.720896%2C-74.001037&z=12&t=m&hl=en&output=embed';
$source = '<!DOCTYPE html><html><head></head><body><iframe src="https://maps.google.com/maps?ll=40.720896%2C-74.001037&amp;z=12&amp;t=m&amp;hl=en&amp;output=embed" width="701" height="408"></iframe></body></html>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
$block = $result['blocks'][0] ?? array();

$assert(array() === ($result['source_reports']['generated_blocks'] ?? array()) && ! str_contains($markup, 'visual-iframe'), 'a non-provider iframe registers no generated block');
$assert('core/embed' === ($block['blockName'] ?? null) && $url === ($block['attrs']['url'] ?? null), 'the frame is a core/embed of its source URL');
$assert(array( 'width' => '701', 'height' => '408' ) === IframeEmbedRendererFixture::frame($block), 'the frame attributes travel in core/embed metadata');
$assert(array() === ($result['fallbacks'] ?? array()) && ! str_contains($markup, '<!-- wp:html') && 'pass' === ($result['source_reports']['wp_block_validity']['status'] ?? null), 'the core/embed has a valid save shape and no fallback');

// The theme renders the source frame itself, not Core's figure, for recorded URLs.
$assert(
    '<iframe src="https://maps.google.com/maps?ll=40.720896%2C-74.001037&amp;z=12&amp;t=m&amp;hl=en&amp;output=embed" width="701" height="408" style="max-width:100%"></iframe>' === IframeEmbedRendererFixture::render($markup),
    'the frontend renders the bare source iframe'
);
IframeEmbedRendererFixture::load($markup);
$render = IframeEmbedRendererFixture::$filters['render_block_core/embed'];
foreach (array('https://www.openstreetmap.org/export/embed.html', '/unrecorded/', 'http://example.test/frame') as $unrecorded) {
    $edited = $block;
    $edited['attrs']['url'] = $unrecorded;
    $assert('Core embed' === $render('Core embed', $edited), 'unrecorded URLs leave the Core embed unchanged');
}
$edited = $block;
$edited['attrs']['metadata'][EmbedFrameMetadata::KEY]['allow'] = 'fullscreen';
$assert(!str_contains($render('Core embed', $edited), 'allow='), 'frontend permissions come from the recorded frame');
$sandboxed = (new HtmlTransformer())->transform(str_replace('<iframe ', '<iframe sandbox="" ', $source))->toArray();
$assert(str_contains(IframeEmbedRendererFixture::render($sandboxed['serialized_blocks']), 'sandbox=""'), 'an explicitly empty sandbox survives the import');
IframeEmbedRendererFixture::load($markup);

// The editor previews the imported URL through the theme's embed handler.
// Its preview is the recorded source frame, not WordPress's default embed box.
$assert(
    '<iframe src="https://maps.google.com/maps?ll=40.720896%2C-74.001037&amp;z=12&amp;t=m&amp;hl=en&amp;output=embed" width="701" height="408" style="max-width:100%"></iframe>' === IframeEmbedRendererFixture::handlerHtml($url, array( 'width' => 500, 'height' => 750 )),
    'the embed handler previews the imported URL as its recorded source frame'
);
$assert(null === IframeEmbedRendererFixture::handlerHtml('https://example.test/other'), 'the embed handler is limited to imported frame URLs');

// The site plan bootstrap ships the runtime only for documents that carry a frame.
$page = static fn (string $content): array => array( 'source_path' => 'contact.html', 'post_type' => 'page', 'route' => array( 'path' => '/contact' ), 'reconciliation_identity' => 'contact', 'canonical_block_markup' => $content, 'metadata' => array() );
$assert(str_contains(ThemeBootstrap::functionsPhp(array(), array(), array(), array(), array(), array( $page($markup) )), "render_block_core/embed"), 'the generated theme bootstraps the frame renderer');
$assert(! str_contains(ThemeBootstrap::functionsPhp(array(), array(), array(), array(), array(), array( $page('<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->') )), "render_block_core/embed"), 'a theme without frames ships no frame renderer');

// #7606: a same-site iframe whose src is another captured page lowers to a
// frame embed of that page's route. The route is a link like a button URL: it
// is validated and resolved to the materialized page instead of failing as an
// unresolved local reference. #9812: a relative src names the same page, so it
// lowers to the same frame embed.
$tool = '<html><head><title>Tool</title></head><body><main><h1>Tool</h1><p>Assessment</p></main></body></html>';
foreach (array(
    array('https://example.com/tool/en.html', 'tool/en.html'),
    array('https://example.com/tool/en.html?lang=en', 'tool/en.html'),
    array('/tool/en.html', 'tool/en.html'),
    array('/tool/en.html?lang=en', 'tool/en.html'),
    array('tool/en.html', 'tool/en.html'),
    array('./other/../tool/en.html', 'tool/en.html'),
    array('//example.com/tool/en.html', 'tool/en.html'),
    array('/tool/', 'tool/index.html'),
) as [$src, $toolPath]) {
    $compiled = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'provenance' => array('source_url' => 'https://example.com/'),
        'files' => array(
            'index.html' => '<html><head><title>Home</title></head><body><main><h1>Home</h1><iframe src="' . $src . '" title="Tool" width="600" height="400"></iframe></main></body></html>',
            $toolPath => $tool,
        ),
    ))->toArray();
    $plan = (new WordPressSitePlan())->fromCompilerResult($compiled);
    WordPressSitePlan::assertValid($plan);
    $pages = array_column($plan['pages'], null, 'source_path');
    $assert(isset($pages['index.html'], $pages[$toolPath]), 'both captured pages are planned');
    $assert(1 === preg_match('~<!-- wp:embed (\{.*?\}) -->~s', $pages['index.html']['canonical_block_markup'], $match), 'the same-site iframe lowers to a core embed: ' . $src);
    $embed = json_decode($match[1], true);
    $assert(isset($embed['metadata'][EmbedFrameMetadata::KEY]), 'the embed is a frame embed');
    $route = (string) ($embed['url'] ?? '');
    $assert($pages[$toolPath]['route']['path'] . (string) strstr($src, '?') === $route || str_starts_with($route, WordPressSitePlan::TOKEN_PREFIX), 'the embed url resolves to the tool page route, got ' . $route);
    $assert(str_contains(IframeEmbedRendererFixture::render($match[0] . '<!-- /wp:embed -->'), '<iframe src="' . $route . '"'), 'the theme frames the imported page');
}
// The framing page's own URL is the base: its place in the site, the URL its
// capture receipt records, or the `<base href>` it declares.
$embeds = static function (array $files, string $framing, bool $staged = false): array {
    $artifact = array('entrypoint' => 'index.html', 'provenance' => array('source_url' => 'https://example.com/'), 'files' => $files);
    $compiler = new ArtifactCompiler();
    if ($staged) {
        $shared = $compiler->prepareShared($artifact);
        $plans = array_map(static fn (string $page): array => $compiler->preparePage($artifact, $shared, $page), $shared['analysis']['page_ids']);
        $compiled = $compiler->compose($shared, $plans)->toArray();
    } else {
        $compiled = $compiler->compile($artifact)->toArray();
    }
    $pages = array_column((new WordPressSitePlan())->fromCompilerResult($compiled)['pages'], 'canonical_block_markup', 'source_path');
    preg_match_all('~<!-- wp:embed (\{.*?\}) -->~s', $pages[$framing], $matches);
    return array(array_map(static fn (string $json): string => (string) (json_decode($json, true)['url'] ?? ''), $matches[1]), array_column($compiled['diagnostics'], 'code'));
};
$framing = static fn (string $attributes, string $head = ''): string => '<html><head><title>Framing</title>' . $head . '</head><body><main><h1>Framing</h1><iframe ' . $attributes . ' title="Tool" width="600" height="400"></iframe></main></body></html>';
$site = array('index.html' => $tool, 'tool/en.html' => $tool);
$receipt = json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'websiteRoot' => 'website', 'routes' => array(array('url' => 'https://example.com/about', 'path' => 'website/about/index.html'))));
foreach (array(
    'a sibling of a nested page' => array(array('tool/start.html' => $framing('src="en.html"')), 'tool/start.html'),
    'a parent path from a directory page' => array(array('about/index.html' => $framing('src="../tool/en.html"')), 'about/index.html'),
    'a page captured without a trailing slash' => array(array('about/index.html' => $framing('src="tool/en.html"'), 'capture-receipt.json' => $receipt), 'about/index.html'),
    'a declared base' => array(array('about/index.html' => $framing('src="en.html"', '<base href="/tool/">')), 'about/index.html'),
) as $case => [$files, $path]) {
    foreach (array(false, true) as $staged) {
        [$urls] = $embeds($files + $site, $path, $staged);
        $assert(array('/tool/en') === $urls, $case . ' resolves to the framed page' . ($staged ? ' in staged compilation' : '') . ', got ' . json_encode($urls));
    }
}
// An address that names no captured page, or is not a relative address, keeps
// the fallback it had.
foreach (array(
    'src="/missing.html"',
    'src="missing/"',
    'src="//other.example/tool/en.html"',
    'src="#tool"',
    'src="javascript:location=\'/tool/en.html\'"',
    'src="java&#10;script:/tool/en.html"',
    'src="data:text/html,/tool/en.html"',
    'src="/tool/en.html" srcdoc="&lt;p&gt;Inline&lt;/p&gt;"',
) as $attributes) {
    [$urls, $codes] = $embeds(array('about/index.html' => $framing($attributes)) + $site, 'about/index.html');
    $assert(array() === $urls && in_array('html_iframe_embed_fallback', $codes, true), 'the frame keeps its fallback: ' . $attributes . ' ' . json_encode($urls));
}
[$urls] = $embeds(array('about/index.html' => $framing('src="en.html"', '<base href="https://other.example/tool/">')) + $site, 'about/index.html');
$assert(array() === $urls, 'a base on another site names no captured page');
// A provider embed keeps its absolute URL untouched by the route treatment.
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<html><head><title>Video</title></head><body><main><h1>Video</h1><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" width="560" height="315"></iframe></main></body></html>',
)))->toArray();
$plan = (new WordPressSitePlan())->fromCompilerResult($compiled);
WordPressSitePlan::assertValid($plan);
$assert(str_contains($plan['pages'][0]['canonical_block_markup'], '"url":"https://www.youtube.com/watch?v=dQw4w9WgXcQ"'), 'an oEmbed URL is left as authored');

echo "Non-provider iframe core/embed tests passed ({$assertions} assertions)\n";
