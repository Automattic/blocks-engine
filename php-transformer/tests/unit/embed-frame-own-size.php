<?php
declare(strict_types=1);

// One document can hold two frames of the same address at different sizes, one
// for each device. The theme renders each at its own size.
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
$frame = static fn (int $height, string $title): string => '<iframe title="' . $title . '" width="100%" height="' . $height . '" src="https://maps.google.com/maps?q=34.05%2C-118.38&amp;output=embed"></iframe>';
$markup = (string) ((new HtmlTransformer())->transform('<!doctype html><html><head><title>Visit</title></head><body><main><h1>Visit</h1>' . $frame(240, 'Phone map') . '<p>Or</p>' . $frame(450, 'Wide map') . '</main></body></html>')->toArray()['serialized_blocks'] ?? '');
$frames = static function (string $markup): array {
    preg_match_all('/<iframe[^>]*title="([^"]*)"[^>]*height="(\d+)"/', IframeEmbedRendererFixture::render($markup), $found, PREG_SET_ORDER);
    return array_map(static fn (array $match): array => array( $match[1], $match[2] ), $found);
};
$assert(array( array( 'Phone map', '240' ), array( 'Wide map', '450' ) ) === $frames($markup), 'each frame keeps its own size and title; got ' . json_encode($frames($markup)));

// Only what the import recorded is rendered: an edited size falls back to a recorded frame.
IframeEmbedRendererFixture::load($markup);
$edited = array( 'blockName' => 'core/embed', 'attrs' => array( 'url' => 'https://maps.google.com/maps?q=34.05%2C-118.38&output=embed', 'metadata' => array( 'blocksEngineIframe' => array( 'height' => '9999' ) ) ) );
$html = (IframeEmbedRendererFixture::$filters['render_block_core/embed'])('', $edited);
$assert(str_contains($html, 'height="240"') && ! str_contains($html, '9999'), 'an unrecorded size is not rendered; got ' . $html);

echo "Embed frame own size tests passed ({$assertions} assertions)\n";
