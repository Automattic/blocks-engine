<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$collect = static function (array $blocks, string $name) use (&$collect): array {
    $matches = array();
    foreach ( $blocks as $block ) {
        if ( $name === ( $block['blockName'] ?? null ) ) {
            $matches[] = $block;
        }
        array_push($matches, ...$collect($block['innerBlocks'] ?? array(), $name));
    }

    return $matches;
};

$generatedStems = static function (array $result): array {
    $stems = array();
    foreach ( $result['source_reports']['generated_blocks'] ?? array() as $definition ) {
        $name = (string) ( $definition['name'] ?? '' );
        $stems[] = false !== strpos($name, '-') ? strstr($name, '-', true) : $name;
    }

    return $stems;
};

$tableSlideshow = static function (string $stageClass = 'slides'): string {
    return '<div>'
        . '<div style="height:20px;overflow:hidden"></div>'
        . '<div id="photo-slideshow" class="photo-slideshow">'
        . '<style>.photo-slideshow .stage{position:relative;z-index:2;overflow:hidden}.photo-slideshow .crop{position:absolute;z-index:1}</style>'
        . '<table class="stage-table"><tbody>'
        . '<tr><td><div class="picker" style="height:75px"><table><tbody><tr>'
        . '<td><a><div><img src="one-thumb.jpg" alt="" width="105" height="70"></div></a></td>'
        . '<td><a><div><img src="two-thumb.jpg" alt="" width="105" height="70"></div></a></td>'
        . '<td><a><div><img src="three-thumb.jpg" alt="" width="105" height="70"></div></a></td>'
        . '</tr></tbody></table></div></td></tr>'
        . '<tr><td><div class="stage"><div class="' . $stageClass . '">'
        . '<div class="slide"><div class="crop" style="width:736px;left:-368px;top:-246px"><img class="wp-image-41" src="one.jpg" alt="One" style="width:100%"></div></div>'
        . '<div class="slide" style="display:none"><div class="crop" style="width:736px;left:-368px;top:-246px"><img class="wp-image-42" src="two.jpg" alt="Two" style="width:736px"></div></div>'
        . '<div class="slide" style="display:none"><div class="crop" style="width:736px;left:-368px;top:-246px"><img class="wp-image-43" src="three.jpg" alt="Three" style="width:736px"></div></div>'
        . '</div>'
        . '<div class="overlay"><span>Play</span><span style="display:none">Pause</span></div>'
        . '</div></td></tr>'
        . '</tbody></table></div>'
        . '<div style="height:20px;overflow:hidden"></div>'
        . '</div>';
};

$result = ( new HtmlTransformer() )->transform($tableSlideshow())->toArray();
$galleries = $collect($result['blocks'] ?? array(), 'core/gallery');
$assert(1 === count($galleries), 'a host around an image-only stage and thumbnail pager becomes one core/gallery');
$assert(3 === count($galleries[0]['innerBlocks'] ?? array()), 'the gallery keeps one inner image per unique photo');
$assert(
    array( 'one.jpg', 'two.jpg', 'three.jpg' ) === array_map(
        static fn (array $image): string => (string) ( $image['attrs']['url'] ?? '' ),
        $galleries[0]['innerBlocks'] ?? array()
    ),
    'stage images keep source order and skip thumbnail duplicates'
);
$assert(
    array( 41, 42, 43 ) === array_map(
        static fn (array $image): int => (int) ( $image['attrs']['id'] ?? 0 ),
        $galleries[0]['innerBlocks'] ?? array()
    ),
    'Media Library attachment ids survive when the importer provided them'
);
$assert(
    'One' === ( $galleries[0]['innerBlocks'][0]['attrs']['alt'] ?? null )
        && ! str_contains((string) ( $result['serialized_blocks'] ?? '' ), 'one-thumb.jpg'),
    'alt text is preserved and thumbnail chrome is not emitted as gallery images'
);
$assert(3 === (int) ( $galleries[0]['attrs']['columns'] ?? 0 ), 'columns follow the thumbnail strip that fits the stage width');
$assert(true === ( $galleries[0]['attrs']['imageCrop'] ?? null ), 'the gallery crops to the thumbnail-strip cell');
$assert(
    ! isset($galleries[0]['innerBlocks'][0]['attrs']['width'])
        && ! isset($galleries[0]['innerBlocks'][0]['attrs']['height']),
    'stage crop pixel sizes are not copied onto gallery images'
);
$assert(
    str_contains((string) ( $result['serialized_blocks'] ?? '' ), 'columns-3')
        && str_contains((string) ( $result['serialized_blocks'] ?? '' ), 'is-cropped')
        && str_contains((string) ( $result['serialized_blocks'] ?? '' ), 'blocks-engine-slideshow-gallery')
        && ! str_contains((string) ( $result['serialized_blocks'] ?? '' ), '736px')
        && ! str_contains((string) ( $result['serialized_blocks'] ?? '' ), 'is-resized')
        && ! str_contains((string) ( $result['serialized_blocks'] ?? '' ), 'be-inline-geometry'),
    'serialized gallery uses a cropped multi-column grid instead of stacked full-size images'
);
$assert(! in_array('gallery', $generatedStems($result), true), 'the image-only slideshow is not a generated gallery companion');
$assert(array() === ( $result['fallbacks'] ?? array() ), 'image-only slideshow conversion emits no fallbacks');
$assert('pass' === ( $result['source_reports']['wp_block_validity']['status'] ?? null ), 'the gallery serialization is editor-valid');

$incompleteStage = str_replace(
    '<td><a><div><img src="three-thumb.jpg" alt="" width="105" height="70"></div></a></td>',
    '<td><a><div><img src="three-thumb.jpg" alt="" width="105" height="70"></div></a></td>'
    . '<td><a><div><img src="four-thumb.jpg" alt="Four" width="105" height="70"></div></a></td>'
    . '<td><a><div><img src="five-thumb.jpg" alt="Five" width="105" height="70"></div></a></td>',
    $tableSlideshow()
);
$incompleteResult = ( new HtmlTransformer() )->transform($incompleteStage)->toArray();
$incompleteGalleries = $collect($incompleteResult['blocks'] ?? array(), 'core/gallery');
$assert(1 === count($incompleteGalleries), 'an incomplete captured stage still becomes one core/gallery');
$assert(
    array( 'one.jpg', 'two.jpg', 'three.jpg', 'four-thumb.jpg', 'five-thumb.jpg' ) === array_map(
        static fn (array $image): string => (string) ( $image['attrs']['url'] ?? '' ),
        $incompleteGalleries[0]['innerBlocks'] ?? array()
    ),
    'photos that exist only in the thumbnail strip survive, preferring stage originals when identities match'
);
$assert(
    5 === (int) ( $incompleteGalleries[0]['attrs']['columns'] ?? 0 )
        && true === ( $incompleteGalleries[0]['attrs']['imageCrop'] ?? null ),
    'gallery columns stay within the thumbnail strip that fits the stage, bounding rendered height'
);
$assert(
    (int) ceil(count($incompleteGalleries[0]['innerBlocks'] ?? array()) / max(1, (int) ( $incompleteGalleries[0]['attrs']['columns'] ?? 1 ))) < count($incompleteGalleries[0]['innerBlocks'] ?? array()),
    'the gallery is not one full-size image per row'
);

$origIdentity = str_replace(
    array( 'one-thumb.jpg', 'two-thumb.jpg', 'three-thumb.jpg', 'one.jpg', 'two.jpg', 'three.jpg' ),
    array( 'img-2287-copy.jpg', 'img-2289-copy.jpg', 'img-2295-copy.jpg', 'img-2287-copy_orig.jpg', 'img-2289-copy_orig.jpg', 'img-2295-copy_orig.jpg' ),
    $tableSlideshow()
);
$origResult = ( new HtmlTransformer() )->transform($origIdentity)->toArray();
$origGalleries = $collect($origResult['blocks'] ?? array(), 'core/gallery');
$assert(
    array( 'img-2287-copy_orig.jpg', 'img-2289-copy_orig.jpg', 'img-2295-copy_orig.jpg' ) === array_map(
        static fn (array $image): string => (string) ( $image['attrs']['url'] ?? '' ),
        $origGalleries[0]['innerBlocks'] ?? array()
    ),
    'orig and thumb filename variants are the same photo'
);

$captioned = str_replace(
    '<div class="slide"><div class="crop" style="width:736px;left:-368px;top:-246px"><img class="wp-image-41" src="one.jpg" alt="One" style="width:100%"></div></div>',
    '<div class="slide"><div class="crop" style="width:736px;left:-368px;top:-246px"><img class="wp-image-41" src="one.jpg" alt="One" style="width:100%"><div class="caption">Place no. 1</div></div></div>',
    $tableSlideshow()
);
$captionedResult = ( new HtmlTransformer() )->transform($captioned)->toArray();
$captionedGalleries = $collect($captionedResult['blocks'] ?? array(), 'core/gallery');
$assert(
    'Place no. 1' === ( $captionedGalleries[0]['innerBlocks'][0]['attrs']['caption'] ?? null ),
    'slide captions survive on the gallery image'
);
foreach (array('&lt;sample&gt;', 'A &amp; B', '&amp;lt;sample&amp;gt;') as $caption) {
    $markup = (new HtmlTransformer())->transform(str_replace('Place no. 1', $caption, $captioned))->serializedBlocks;
    $assert(str_contains($markup, '<figcaption class="wp-element-caption">' . $caption . '</figcaption>'), 'Decoded slide text stays literal in the caption');
}

$deep = $tableSlideshow();
for ( $depth = 0; $depth < 16; $depth++ ) {
    $deep = '<div class="nest-' . $depth . '">' . $deep . '</div>';
}
$deepResult = ( new HtmlTransformer() )->transform($deep)->toArray();
$deepGalleries = $collect($deepResult['blocks'] ?? array(), 'core/gallery');
$assert(1 === count($deepGalleries) && 3 === count($deepGalleries[0]['innerBlocks'] ?? array()), 'a deeply nested image-only slideshow still becomes core/gallery');
$assert(! in_array('gallery', $generatedStems($deepResult), true), 'deep nesting does not fall back to a hashed gallery companion');

$videoSource = str_replace(
    '<div class="slide"><div class="crop" style="width:736px;left:-368px;top:-246px"><img class="wp-image-41" src="one.jpg" alt="One" style="width:100%"></div></div>',
    '<div class="slide"><video src="clip.mp4"></video></div>',
    $tableSlideshow()
);
$videoResult = ( new HtmlTransformer() )->transform($videoSource)->toArray();
$assert(
    array() === $collect($videoResult['blocks'] ?? array(), 'core/gallery'),
    'a slideshow that mixes video is not rewritten into core/gallery'
);

$mixed = ( new HtmlTransformer() )->transform(
    '<div class="hero-slideshow"><button aria-label="Previous">Previous</button><div role="list">'
    . '<article role="listitem"><h2>First</h2><p>First complete testimonial.</p><img src="first.jpg" alt="First"></article>'
    . '<article role="listitem"><h2>Second</h2><p>Second complete testimonial.</p><img src="second.jpg" alt="Second"></article>'
    . '</div><button aria-label="Next">Next</button></div>'
)->toArray();
$assert(
    'custom/authored-carousel' === ( $mixed['blocks'][0]['blockName'] ?? null ),
    'mixed-content slideshows keep the authored carousel primitive'
);

$collage = ( new HtmlTransformer() )->transform(
    '<div class="collage" style="position:relative;overflow:hidden;isolation:isolate;width:680px;height:560px">'
    . '<img style="position:absolute;left:0;top:0;z-index:1;width:470px;height:505px" src="https://example.com/primary.jpg" alt="Primary">'
    . '<img style="position:absolute;left:390px;top:225px;z-index:2;width:296px;height:340px" src="https://example.com/secondary.jpg" alt="Secondary">'
    . '</div>'
)->toArray();
$assert(
    array() === $collect($collage['blocks'] ?? array(), 'core/gallery'),
    'a positioned collage is not promoted to core/gallery'
);

// A scrolling row of tiles: an empty link and a text overlay sit beside each
// image's own wrapper, tiles are placed by offset, and the set repeats.
$tile = static fn (string $name, int $left, int $width, int $height = 300, int $margin = 5, string $file = ''): string => '<div class="slide-group" aria-hidden="false"><div class="tile-item" style="left:' . $left . 'px;margin:' . $margin . 'px;width:' . $width . 'px;height:' . $height . 'px">'
    . '<a class="hit" href="/' . $name . '/" aria-label="Open ' . $name . '"></a>'
    . '<div class="photo-item"><img src="' . $name . $file . '.jpg" alt="" style="width:' . $width . 'px;height:' . $height . 'px"></div>'
    . '<div class="overlay" style="width:' . $width . 'px;height:' . $height . 'px"><div class="label"><div class="title">' . ucfirst($name) . ' &amp; co</div><div>Region</div></div></div></div></div>';
$strip = static function (string $overflow, string $phone = '') use ($tile): string {
    $tiles = '';
    foreach ( array( 0, 890 ) as $cycle ) {
        $tiles .= $tile('forest', $cycle, 200) . $tile('harbour', $cycle + 210, 260) . $tile('island', $cycle + 480, 400);
    }

    return '<style>.strip{' . $overflow . ';white-space:nowrap;position:relative;height:310px}.strip-inner{position:relative}.tile-item{position:absolute;overflow:hidden}'
        . '.overlay{position:absolute;top:0;left:0;display:flex;align-items:flex-end}.label{color:#fff;font:700 17px/21px sans-serif;padding:20px 30px;text-align:left}.title{margin-bottom:6px}</style>'
        . '<main><div class="gallery">' . $phone . '<div class="gallery-scroll strip"><div class="strip-inner">' . $tiles . '</div></div><button aria-label="Next Item">&gt;</button></div></main>';
};
$stripResult = ( new HtmlTransformer() )->transform($strip('overflow-x:scroll;overflow-y:hidden'))->toArray();
$stripGalleries = $collect($stripResult['blocks'] ?? array(), 'core/gallery');
$stripImages = $stripGalleries[0]['innerBlocks'] ?? array();
$column = static fn (string $attribute): array => array_map(static fn (array $image): mixed => $image['attrs'][$attribute] ?? null, $stripImages);
$assert(1 === count($stripGalleries) && array( 'forest.jpg', 'harbour.jpg', 'island.jpg' ) === $column('url'), 'a repeating image strip becomes one core/gallery with each image once');
$assert(array( 'Forest &amp; co<br>Region', 'Harbour &amp; co<br>Region', 'Island &amp; co<br>Region' ) === $column('caption'), 'text beside a slide image wrapper becomes the image caption, one line per source block');
$assert(array( '/forest/', '/harbour/', '/island/' ) === $column('href'), 'a link laid over a slide becomes the image link');
$assert(array( '200px', '260px', '400px' ) === $column('width') && array( '300px', '300px', '300px' ) === $column('height'), 'a scrolling strip keeps its tile sizes');
$stripCss = '';
array_walk_recursive($stripResult, static function (mixed $value) use (&$stripCss): void {
    if ( is_string($value) && str_contains($value, '.blocks-engine-slideshow-strip.has-nested-images') ) {
        $stripCss .= $value;
    }
});
$assert(str_contains($stripCss, 'flex-wrap:nowrap') && str_contains($stripCss, 'overflow-x:auto') && str_contains($stripCss, '{gap:10px}'), 'the strip stays one scrolling row at the source spacing');
$assert(str_contains($stripCss, 'text-align:left') && str_contains($stripCss, 'line-height:27px') && str_contains($stripCss, 'padding:20px 30px;padding-top:17px;padding-bottom:17px'), 'the caption keeps the source type, box and line margin');
$assert('pass' === ( $stripResult['source_reports']['wp_block_validity']['status'] ?? null ), 'the strip serialization is editor-valid');

$phoneStrip = '<div class="gallery-scroll strip" data-blocks-engine-capture-device-only="mobile"><div class="strip-inner">' . $tile('forest', 0, 120, 180, 2, '-2') . $tile('harbour', 124, 156, 180, 2, '-2') . '</div></div>';
$phoneResult = ( new HtmlTransformer() )->transform($strip('overflow-x:scroll;overflow-y:hidden', $phoneStrip))->toArray();
$phoneGalleries = $collect($phoneResult['blocks'] ?? array(), 'core/gallery');
$phoneJson = (string) json_encode($phoneResult, JSON_UNESCAPED_SLASHES);
$assert(1 === count($phoneGalleries) && 3 === count($phoneGalleries[0]['innerBlocks'] ?? array()) && '200px' === ( $phoneGalleries[0]['innerBlocks'][0]['attrs']['width'] ?? null ), 'a phone-only copy of the strip adds no second set of images');
$assert(str_contains($phoneJson, 'width:120px!important;max-width:100%!important;height:auto!important;aspect-ratio:120/180!important') && str_contains($phoneJson, 'width:156px!important;') && str_contains($phoneJson, '{gap:4px!important}'), 'tiles take the phone copy\'s size and spacing on phones');

// One slide in view: later slides hold their offset, but their images are not
// sized yet, and the set starts over. Without links or captions, phone tiles pair by order.
$slider = static function (array $lefts, int $width, string $only = ''): string {
    $tiles = '';
    foreach ( $lefts as $index => $left ) {
        $size = 0 === $index ? 'width:' . $width . 'px;height:400px' : '';
        $tiles .= '<div class="slide-group"' . ( 0 === $index ? '' : ' aria-hidden="true"' ) . '><div class="tile-item" style="left:' . $left . 'px;' . $size . '"><div class="photo-item"><img src="photo-' . $index % 3 . '.jpg" alt="" style="' . $size . '"></div></div></div>';
    }

    return '<div class="gallery-scroll strip"' . $only . '><div class="strip-inner">' . $tiles . '</div></div>';
};
$lazy = static fn (array $lefts): array => ( new HtmlTransformer() )->transform('<style>.strip{overflow-x:scroll;position:relative;height:400px}.tile-item{position:absolute}.photo-item img{width:100%;height:100%}</style><main><p>Client</p><div class="gallery">'
    . $slider($lefts, 600) . $slider(array( 0, 324, 648, 972 ), 300, ' data-blocks-engine-capture-device-only="mobile"') . '</div></main>')->toArray();
$lazyResult = $lazy(array( 0, 624, 1248, 1872 ));
$lazyGallery = $collect($lazyResult['blocks'] ?? array(), 'core/gallery')[0] ?? array();
$assert(array( '600px', '600px', '600px' ) === array_map(static fn (array $image): mixed => $image['attrs']['width'] ?? null, $lazyGallery['innerBlocks'] ?? array()), 'slides not yet in view take the size of the first when they step evenly');
$assert(str_contains((string) json_encode($lazyResult, JSON_UNESCAPED_SLASHES), 'width:300px!important;max-width:100%!important'), 'unnamed phone tiles pair with the desktop ones by order');
$phoneSized = array_filter($lazyGallery['innerBlocks'] ?? array(), static fn (array $image): bool => str_contains((string) ($image['attrs']['className'] ?? ''), 'inline-geometry'));
$assert(3 === count($phoneSized), 'phone tiles not yet in view take the size of the first phone tile');
$lazyHost = $lazyResult['blocks'][0]['innerBlocks'][1] ?? $lazyResult['blocks'][1] ?? array();
$assert('core/group' === ($lazyHost['blockName'] ?? null) && str_contains((string) ($lazyHost['attrs']['className'] ?? ''), 'gallery') && 'core/gallery' === ($lazyHost['innerBlocks'][0]['blockName'] ?? null), 'the slider\'s own box stays around the strip, so the rules that place it still apply');
$assert(! str_contains((string) json_encode($lazy(array( 0, 624, 1000, 1624 ))['blocks']), 'slideshow-strip'), 'an unsized slide at an uneven offset has no known size');

$still = $collect(( new HtmlTransformer() )->transform($strip('overflow:hidden'))->toArray()['blocks'] ?? array(), 'core/gallery');
$assert(
    'blocks-engine-slideshow-gallery' === ( $still[0]['attrs']['className'] ?? null ) && '/forest/' === ( $still[0]['innerBlocks'][0]['attrs']['href'] ?? null ),
    'a slideshow that does not scroll keeps the thumbnail grid, with its links'
);

fwrite(STDOUT, "Image slideshow gallery tests passed\n");
