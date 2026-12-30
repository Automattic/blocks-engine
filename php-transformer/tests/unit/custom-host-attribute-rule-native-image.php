<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A stylesheet can place an image's custom host through one of the host's own
// attributes. The rule follows the host to whichever native box replaces it,
// so it is no reason to keep the photo as raw markup.
$style = '<style>media-frame{display:block}.band{position:relative;height:300px}'
    . '.band:not([data-canvas]) [data-part="photo one"]{position:absolute;top:0;width:100%;height:100%;overflow:hidden}</style>';
$page = static fn (string $position, string $extra = ''): string => $style
    . '<div class="band"><media-frame id="photo" data-image-info="{}" data-part="photo one"' . $extra . '>'
    . '<img src="photo.jpg" alt="Photo" style="width:100%;height:100%;object-fit:cover' . $position . '"></media-frame></div>';

foreach (array(
    'the image fills its host'                => $page(';object-position:50% 50%'),
    'the image keeps its own focus in a host' => $page(';object-position:0% 0%'),
    'copies captured per device'              => $page('', ' data-blocks-engine-capture-device-only="mobile"')
        . $page('', ' data-blocks-engine-capture-device-hide="mobile"'),
) as $case => $html) {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $markup = $result['serialized_blocks'];
    if (str_contains($markup, '/responsive-media') || substr_count($html, '<img ') !== substr_count($markup, '<!-- wp:image ')) {
        throw new RuntimeException("An image host matched by its own attribute must expose a core image: $case.");
    }
    // The rule still reaches the box that stands for the host, through its id
    // or the class that carries its attribute.
    $css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
    preg_match_all('/([^{}]*)\{position:absolute;top:0;width:100%;height:100%;overflow:hidden\}/', $css, $rules);
    preg_match_all('/#photo\b|\.(blocks-engine-attribute-[\w-]+)/', implode(' ', $rules[1]), $carriers);
    $document = new DOMDocument();
    @$document->loadHTML($markup);
    $xpath = new DOMXPath($document);
    $placed = 0;
    foreach ($xpath->query('//img') as $image) {
        foreach ($xpath->query('ancestor::*[not(contains(concat(" ", @class, " "), " band "))]', $image) as $box) {
            $names = array('#photo' => 'photo' === $box->getAttribute('id'));
            foreach (preg_split('/\s+/', $box->getAttribute('class')) as $class) {
                $names['.' . $class] = true;
            }
            if (array_intersect($carriers[0], array_keys(array_filter($names)))) {
                ++$placed;
                break;
            }
        }
    }
    if (substr_count($html, '<img ') !== $placed) {
        throw new RuntimeException("The host's attribute rule must place the box around the image: $case.");
    }
}

echo "Custom host attribute rule native image regression passed\n";
