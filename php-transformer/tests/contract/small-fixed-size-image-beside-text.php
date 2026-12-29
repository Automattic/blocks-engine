<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * Contract coverage for issue #3228.
 *
 * A small image whose used size is fixed -- by numeric width/height
 * attributes, by attributes written as `42px` (read with the HTML rules for
 * parsing dimension values), or by author CSS on wrappers the image fills at
 * 100%, including when the image also declares an inline aspect-ratio and
 * object-fit -- beside text is an icon/avatar lockup, not a media-and-text layout.
 * It stays a sized core/image instead of an unsized core/media-text whose
 * image then renders at the uploaded file's natural size.
 *
 * The same holds for a larger icon when the row is content-sized and the text
 * is one heading or paragraph: media-text would enlarge the icon to its column.
 */

$assert = static function (bool $condition, string $message, string $detail = ''): void {
    if (! $condition) {
        throw new RuntimeException($message . ('' === $detail ? '' : "\n" . substr($detail, 0, 3000)));
    }
};

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
$assert(is_string($png), 'The 1x1 PNG fixture decodes.');

$fixtures = array(
    'numeric width/height attributes' => array(
        'css' => '',
        'html' => '<div style="display:flex"><div style="margin-right:12px"><img src="media/a.png" width="42" height="42" alt="App"></div><div><p>Call</p></div></div>',
        'size' => '42px',
    ),
    'px width/height attribute values' => array(
        'css' => '',
        'html' => '<div class="bar" style="display:flex"><div style="margin-right:12px"><img src="media/a.png" width="42px" height="42px" alt="App"></div><div><p>Call</p></div></div>',
        'size' => '42px',
    ),
    'author CSS on sizing wrappers' => array(
        'css' => '.av{display:inline-block;width:36px;height:36px}.av img{display:block;width:100%;height:100%;border-radius:50%}.row{display:flex;padding:24px}',
        'html' => '<div class="row"><div class="av"><div class="core"><img src="media/a.png" alt="P u"></div></div><div><p>Great app.</p><p>Reviewer name</p></div></div>',
        'size' => '36px',
    ),
    // A grid item's percentages are shares of its grid area. An auto row grows
    // to a portrait photo, so the photo is taller than the wrapper's 36px.
    'image filling the grid area of a fixed-size wrapper' => array(
        'css' => '.av{display:grid;place-items:center;overflow:hidden;width:36px;height:36px}.av img{display:block;width:100%;height:100%;object-fit:cover;object-position:center 30%}.row{display:flex;padding:24px}',
        'html' => '<div class="row"><div class="av"><img src="media/a.png" alt="P u"></div><div><p>Great app.</p><p>Reviewer name</p></div></div>',
        'size' => '100%',
    ),
    'px attributes with an inline aspect-ratio style (42px)' => array(
        'css' => '',
        'html' => '<div style="display:flex"><div style="margin-right:12px"><img width="42px" height="42px" class="wds-image" src="media/a.png" alt="" style="object-fit: cover; object-position: center center; aspect-ratio: 42 / 42;"></div><div><p>Call</p></div></div>',
        'size' => '42px',
    ),
    'px attributes with an inline aspect-ratio style (54px)' => array(
        'css' => '',
        'html' => '<div style="display:flex"><div style="margin-right:12px"><img width="54px" height="54px" class="wds-image" src="media/a.png" alt="" style="object-fit: cover; object-position: center center; aspect-ratio: 54 / 54;"></div><div><p>Call</p></div></div>',
        'size' => '54px',
    ),
    'image inheriting width/height from a fixed-size wrapper' => array(
        'css' => '.row{display:flex;padding:24px}.core{width:36px;height:36px}.core img{width:inherit;height:inherit}',
        'html' => '<div class="row"><div class="ctr"><div class="core"><img src="media/a.png" alt="P u"></div></div><div><p>Great app, does exactly what it says.</p><p>Reviewer name</p></div></div>',
        'size' => '36px',
    ),
    'image inheriting width/height and radius from a descendant-sized wrapper' => array(
        'css' => '.row{display:flex;padding:24px}.s36 .core{border-radius:21px;height:36px;width:36px}.core.img .c{border-radius:inherit;height:inherit;width:inherit}',
        'html' => '<div class="row"><div class="s36"><div class="core img"><img class="c" src="media/a.png" alt="P u"></div></div><div><p>Great app, does exactly what it says.</p><p>Reviewer name</p></div></div>',
        'size' => '36px',
    ),
    'larger icon beside a heading' => array(
        'css' => '',
        'html' => '<div style="display:flex;align-items:center;gap:10px;"><img src="media/a.png" alt="Icon" width="70" height="70"><h2 style="margin:0;"><span>Services</span></h2></div>',
        'size' => '70px',
        'text' => 'heading',
    ),
    'larger icon after a heading' => array(
        'css' => '.row{display:flex;align-items:center}',
        'html' => '<div class="row"><h3>Services</h3><img src="media/a.png" alt="Icon" width="120" height="120"></div>',
        'size' => '120px',
        'text' => 'heading',
    ),
    'larger icon whose height follows its width' => array(
        'css' => 'img{height:auto}.row{display:flex;gap:10px}',
        'html' => '<div class="row"><img src="media/a.png" alt="Icon" width="96" height="96"><h2>Services</h2></div>',
        'size' => '96px',
        'height' => null,
        'text' => 'heading',
    ),
);

$compile = static function (string $css, string $body) use ($png): string {
    $html = '<!doctype html><html><head><title>t</title><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>';
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => $html, 'media/a.png' => $png ),
    ))->toArray();
    return (string) ($result['serialized_blocks'] ?? '');
};

foreach ($fixtures as $name => $fixture) {
    $markup = $compile($fixture['css'], $fixture['html']);

    $assert('' !== $markup, $name . ': the page compiles to serialized blocks.');
    $assert(! str_contains($markup, 'wp:media-text'), $name . ': a small fixed-size image beside text is not lowered to core/media-text.', $markup);

    $assert(1 === preg_match('/<!-- wp:image (\{.*?\}) -->(.*?)<!-- \/wp:image -->/s', $markup, $match), $name . ': the image is emitted as a core/image block.', $markup);
    $attrs = json_decode($match[1], true);
    $assert(is_array($attrs), $name . ': the core/image block attributes decode.', $match[1]);
    $size = $fixture['size'];
    if (isset($fixture['text'])) {
        $assert(str_contains($markup, '<!-- wp:' . $fixture['text']) && ! str_contains($markup, '<!-- wp:html'), $name . ': the text stays an editable block.', $markup);
    }
    if (array_key_exists('height', $fixture)) {
        $assert($size === ($attrs['width'] ?? null), $name . ': the emitted image keeps its ' . $size . ' source width.', $markup);
        continue;
    }
    $sizedByAttributes = $size === ($attrs['width'] ?? null) && $size === ($attrs['height'] ?? null);
    $sizedInline = 1 === preg_match('/<img\b[^>]*\bstyle="[^"]*\bwidth:\s*' . preg_quote($size, '/') . '[^"]*"/', $match[2])
        && 1 === preg_match('/<img\b[^>]*\bstyle="[^"]*\bheight:\s*' . preg_quote($size, '/') . '[^"]*"/', $match[2]);
    $assert($sizedByAttributes || $sizedInline, $name . ': the emitted image keeps its ' . $size . ' x ' . $size . ' source size.', $markup);
}

// Rows that split their width between the panes stay core/media-text.
$image = '<img src="media/a.png" alt="Feature" width="70" height="70">';
$splits = array(
    'panes that grow together' => '<div style="display:flex"><div style="flex:1">' . $image . '</div><div style="flex:1"><h2>Services</h2></div></div>',
    'a percentage media pane' => '<div style="display:flex"><div style="width:40%">' . $image . '</div><h2>Services</h2></div>',
    'percentage grid tracks' => '<div style="display:grid;grid-template-columns:40% 60%">' . $image . '<h2>Services</h2></div>',
    'text in its own box' => '<div style="display:flex">' . $image . '<div><h2>Services</h2><p>What we offer.</p></div></div>',
    'a pane-sized image' => '<div style="display:flex"><img src="media/a.png" alt="Feature" width="640" height="360"><h2>Services</h2></div>',
    'an image without a fixed width' => '<div style="display:flex"><img src="media/a.png" alt="Feature"><h2>Services</h2></div>',
);
foreach ($splits as $name => $html) {
    $markup = $compile('', $html);
    $assert(str_contains($markup, '<!-- wp:media-text'), $name . ': a two-pane split stays core/media-text.', $markup);
}

echo "small fixed-size image beside text ok\n";
