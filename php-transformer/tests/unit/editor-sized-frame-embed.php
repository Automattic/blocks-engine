<?php
declare(strict_types=1);

// The theme prints an embedded frame no oEmbed provider serves as the source's
// bare iframe. In the editor core previews it in a frame of its own inside a
// figure, which takes the size a rule or the container gives the source frame.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture;

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    ++$assertions;
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};
$url = 'https://tools.example.org/viewer/';
$convert = static function (string $attributes, string $css = '') use ($url): array {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><title>Tool</title><style>.stage{position:relative;height:600px}' . $css . '</style></head><body><main><h1>Tool</h1><div class="stage"><iframe class="tool" title="Viewer" src="' . $url . '" ' . $attributes . '></iframe></div></main></body></html>')->toArray();
    $css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $result['assets'] ?? array()));
    return array( (string) ($result['serialized_blocks'] ?? ''), $css );
};
$sized = array(
    'a frame that fills its container' => array( 'width="100%" height="100%"', '.tool{position:absolute;top:0;left:0}' ),
    'a frame a rule sizes' => array( '', '.tool{width:100%;height:480px}' ),
);
foreach ( $sized as $name => [ $attributes, $rules ] ) {
    [ $markup, $css ] = $convert($attributes, $rules);
    $assert(str_contains($markup, 'blocks-engine-sized-frame-embed'), "{$name}: the figure names it; got " . $markup);
    $assert(1 === preg_match('/\.editor-styles-wrapper figure\.blocks-engine-sized-frame-embed>\.wp-block-embed__wrapper>iframe\{[^}]*height:100%/', $css), "{$name}: the editor preview fills the figure");
    // Only the editor has the figure: no rule may reach the front.
    preg_match_all('/[^{}]*blocks-engine-sized-frame-embed[^{}]*\{/', $css, $selectors);
    $assert(array() === array_filter($selectors[0], static fn (string $selector): bool => ! str_contains($selector, '.editor-styles-wrapper')), "{$name}: the rules are the editor's alone");
    $front = IframeEmbedRendererFixture::render($markup);
    $assert(! str_contains($front, '<style') && ! str_contains($front, '<figure'), "{$name}: the front prints the bare frame; got " . $front);
    $assert(str_starts_with((string) IframeEmbedRendererFixture::handlerHtml($url), '<style>html,body,body>div{height:100%}'), "{$name}: the preview document has a height");
}

[ $markup, $css ] = $convert('width="701" height="408"');
$assert(! str_contains($markup . $css, 'blocks-engine-sized-frame-embed'), 'a frame with its own pixel height keeps it');
IframeEmbedRendererFixture::load($markup);
$assert(str_starts_with((string) IframeEmbedRendererFixture::handlerHtml($url), '<iframe'), 'and its preview is the frame alone');

echo "Editor sized frame embed tests passed ({$assertions} assertions)\n";
