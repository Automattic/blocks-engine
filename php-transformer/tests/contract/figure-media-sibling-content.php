<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A figure whose image has a sibling besides its figcaption (an absolutely
// positioned overlay card) is not that image's figure: lowering it to a lone
// core/image dropped the overlay's text. It keeps every child as a native
// block inside a group, and the author stylesheet still positions them.
$css = '.photo-figure{position:relative;margin:0;padding-bottom:26px}'
    . ' .photo-figure img{display:block;width:100%;aspect-ratio:1.4;object-fit:cover;border-radius:20px}'
    . ' .photo-note{position:absolute;bottom:60px;left:-24px;display:flex;align-items:center;gap:14px;background:#fffefa;border:1px solid #e8ece4;border-radius:14px;padding:18px 22px}'
    . ' .photo-figure figcaption{position:absolute;bottom:0;right:10px;font-size:11px}';
$image = '<img src="photo.jpg" alt="A sample photo" width="1400" height="1000">';
$note = '<div class="photo-note"><svg width="22" height="22" viewBox="0 0 24 24" aria-hidden="true"><rect width="20" height="14" x="2" y="3" rx="2"></rect></svg>'
    . '<div><strong>Overlay headline.<br>Second line.</strong><span>OVERLAY LABEL</span></div></div>';
$caption = '<figcaption>Sample caption</figcaption>';

$compile = static function (string $body) use ($css): array {
    return (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><meta charset="utf-8"><link rel="stylesheet" href="s.css"></head><body><main>' . $body . '</main></body></html>'),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
    )))->toArray();
};
$dropped = static function (array $result): array {
    $codes = array();
    array_walk_recursive($result, static function ($value, $key) use (&$codes): void {
        if ('code' === $key && in_array($value, array('html_content_dropped', 'content_loss_abort'), true)) {
            $codes[] = $value;
        }
    });
    return $codes;
};

foreach (array(
    'overlay before caption' => '<figure class="photo-figure">' . $image . $note . $caption . '</figure>',
    'overlay after caption' => '<figure class="photo-figure">' . $image . $caption . $note . '</figure>',
) as $case => $html) {
    $result = $compile($html);
    $markup = (string) $result['serialized_blocks'];
    if (array() !== $dropped($result)) {
        throw new RuntimeException($case . ': the figure must not drop content: ' . $markup);
    }
    if (!str_starts_with($markup, '<!-- wp:group {"className":"photo-figure blocks-engine-lowered-figure"')) {
        throw new RuntimeException($case . ': the figure must lower to a group carrying its class: ' . $markup);
    }
    foreach (array('Overlay headline.', 'Second line.', 'OVERLAY LABEL', 'Sample caption', 'alt="A sample photo"') as $text) {
        if (!str_contains($markup, $text)) {
            throw new RuntimeException($case . ': "' . $text . '" must survive as block content: ' . $markup);
        }
    }
    if (!preg_match('#<!-- wp:group \{"className":"photo-note[^"]*"#', $markup) || !str_contains($markup, '<!-- wp:paragraph')) {
        throw new RuntimeException($case . ': the overlay must stay a native group with a paragraph: ' . $markup);
    }
    if (str_contains($markup, 'wp:html')) {
        throw new RuntimeException($case . ': the figure must stay native blocks: ' . $markup);
    }
    $styles = json_encode($result, JSON_UNESCAPED_SLASHES) ?: '';
    if (!str_contains($styles, '.photo-note{position:absolute;bottom:60px;left:-24px') || !str_contains($styles, '.photo-figure{position:relative')) {
        throw new RuntimeException($case . ': the author stylesheet must keep positioning the overlay over the image.');
    }
}

// A figure holding only its image (directly or in one plain wrapper), with an
// optional caption, is still one core/image.
foreach (array(
    'image and caption' => '<figure class="photo-figure">' . $image . $caption . '</figure>',
    'wrapped image and caption' => '<figure class="photo-figure"><div>' . $image . '</div>' . $caption . '</figure>',
    'image with comment' => '<figure class="photo-figure"><!-- photo -->' . $image . '</figure>',
) as $case => $html) {
    $markup = (string) $compile($html)['serialized_blocks'];
    if (1 !== substr_count($markup, '<!-- wp:image ') || str_contains($markup, 'wp:group')) {
        throw new RuntimeException($case . ': the figure must stay a single core/image: ' . $markup);
    }
}

echo "figure-media-sibling-content: ok\n";
