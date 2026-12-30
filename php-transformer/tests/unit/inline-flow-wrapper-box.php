<?php
declare(strict_types=1);
require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/*
 * An inline wrapper around flow content generates no box in the source, so a
 * child's `height:100%` resolves against the block beyond it. The group that
 * replaces the wrapper must stay out of that resolution; a wrapper the source
 * gives its own box (positioned, padded, blockified) keeps a real group. A
 * background colour alone covers the wrapper's text, never the blocks in it.
 */
$track = '<div class="track" style="overflow:hidden;height:100%"><div class="slide"><p>Slide</p></div></div>';
$cases = array(
    'plain inline wrapper' => array('<span id="wrap">' . $track . '</span>', true),
    'wrapper with a text background' => array('<span id="wrap" style="background:#eee">' . $track . '</span>', true),
    'wrapper with a background picture' => array('<span id="wrap" style="background:#eee url(data:image/gif;base64,R0lGODlhAQABAAAAACw=)">' . $track . '</span>', false),
    'positioned wrapper' => array('<span id="wrap" style="position:relative">' . $track . '</span>', false),
    'painted wrapper' => array('<span id="wrap" style="padding:4px;background:#eee">' . $track . '</span>', false),
    'author-blockified wrapper' => array('<span id="wrap" class="as-block">' . $track . '</span>', false),
    'flex item wrapper' => array('<div style="display:flex;height:100%"><span id="wrap">' . $track . '</span></div>', false),
);
foreach ($cases as $name => [$body, $transparent]) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><link rel="stylesheet" href="s.css"></head><body><div class="host">' . $body . '</div></body></html>'),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.host{width:300px;height:200px}.slide{position:absolute;inset:0;background:#2460a0}.as-block{display:block}'),
    )))->toArray();
    if (!preg_match('/<div id="wrap" class="([^"]*)"/', (string) $result['serialized_blocks'], $wrapper)) throw new RuntimeException("$name: the wrapper lowers to an addressable group.");
    $css = implode("\n", array_column($result['assets'], 'content'));
    $isTransparent = str_contains($wrapper[1], 'blocks-engine-inline-flow-wrapper') && str_contains($css, ':where(.blocks-engine-inline-flow-wrapper){display:contents}');
    if ($transparent !== $isTransparent) throw new RuntimeException("$name: " . ($transparent ? 'generates no box around its flow content' : 'keeps the box its source gives it') . " (classes: {$wrapper[1]}).");
}

// Around an image the colour shows on a strip of text height, so the wrapper stays an inline box.
$result = (new HtmlTransformer())->transform('<div><span style="background-color:#fff"><a href="b.html"><img src="a.png" width="40" height="20"></a></span></div>')->toArray();
$css = implode("\n", array_column($result['assets'], 'content'));
if (!preg_match('/<div class="[^"]*blocks-engine-inline-paint-wrapper[^"]*" style="background-color:#fff"/', (string) $result['serialized_blocks']) || !str_contains($css, ':where(.blocks-engine-inline-paint-wrapper){display:inline}')) throw new RuntimeException('A text background around an image keeps its inline box: ' . $result['serialized_blocks']);

// The wrapper's own text keeps the colour, on the container's line.
$html = '<div style="line-height:32px"><span style="background-color:#fff;line-height:15px"><div>Milk</div>Sugar</span></div>';
$markup = (string) (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
if (str_contains($markup, 'has-background') || !str_contains($markup, '<mark style="background-color:#fff;color:inherit;line-height:15px" role="none">Sugar</mark>') || !str_contains($markup, 'style="line-height:32px"><mark')) throw new RuntimeException('A text background stays on the text beside a block: ' . $markup);
echo "Inline flow wrapper box: plain wrappers transparent, boxed wrappers kept\n";
