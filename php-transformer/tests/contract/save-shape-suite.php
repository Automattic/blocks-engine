<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CanonicalSaveShapeValidator;

$customStateFindings = ( new CanonicalSaveShapeValidator() )->findings(array(array(
    'blockName'    => 'core/group',
    'attrs'        => array(),
    'innerBlocks'  => array(),
    'innerHTML'    => '<div class="wp-block-group is-custom-state"></div>',
    'innerContent' => array('<div class="wp-block-group is-custom-state"></div>'),
)));
$assert('unexpected_wrapper_class' === ($customStateFindings[0]['details']['reason'] ?? ''), 'validator rejects arbitrary is-* wrapper classes that are not sourced from className');

$customStateClassNameFindings = ( new CanonicalSaveShapeValidator() )->findings(array(array(
    'blockName'    => 'core/group',
    'attrs'        => array( 'className' => 'is-custom-state' ),
    'innerBlocks'  => array(),
    'innerHTML'    => '<div class="wp-block-group is-custom-state"></div>',
    'innerContent' => array('<div class="wp-block-group is-custom-state"></div>'),
)));
$assert(array() === $customStateClassNameFindings, 'validator accepts arbitrary is-* wrapper classes only when reproduced from className');

$invalidButtonBlocks = array(
    array(
        'blockName'    => 'core/button',
        'attrs'        => array('text' => 'Book now', 'url' => '/book'),
        'innerBlocks'  => array(),
        'innerHTML'    => '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/contact">Contact us</a></div>',
        'innerContent' => array('<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/contact">Contact us</a></div>'),
    ),
);
$invalidButtonReport = ( new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime() )->validateBlockSerialization($invalidButtonBlocks);
$invalidButtonCodes = array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $invalidButtonReport['findings'] ?? array());
$assert('blocks-engine/php-transformer/wp-block-validity-report/v1' === ($invalidButtonReport['schema'] ?? ''), 'runtime exposes WordPress block validity report schema');
$assert('warning' === ($invalidButtonReport['status'] ?? ''), 'runtime warns on button attribute/markup mismatches');
$assert(in_array('button_text_markup_mismatch', $invalidButtonCodes, true), 'runtime reports invalid button text serialization');
$assert(in_array('button_url_markup_mismatch', $invalidButtonCodes, true), 'runtime reports invalid button URL serialization');

$invalidBlockLevelButtonBlocks = array(
    array(
        'blockName'    => 'core/button',
        'attrs'        => array('text' => 'Book now', 'url' => '/book'),
        'innerBlocks'  => array(),
        'innerHTML'    => '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/book"><h3>Book now</h3></a></div>',
        'innerContent' => array('<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/book"><h3>Book now</h3></a></div>'),
    ),
);
$invalidBlockLevelButtonReport = ( new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime() )->validateBlockSerialization($invalidBlockLevelButtonBlocks);
$invalidBlockLevelButtonCodes = array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $invalidBlockLevelButtonReport['findings'] ?? array());
$assert(in_array('button_block_level_link_markup', $invalidBlockLevelButtonCodes, true), 'runtime reports invalid block-level button link markup');

// A doubled structural class token on the inner element (the historic core/button
// leak that merged wp-element-button on top of a source className already carrying
// it) makes the stored markup diverge from save(). The canonical save()-shape
// validator must flag it as duplicate_class_token in the pure-PHP loop so the
// regression is caught off the editor gate, even though the duplicate sits on a
// structural child the wrapper shape assertions never inspect.
$duplicateClassTokenButtonBlocks = array(
    array(
        'blockName'    => 'core/button',
        'attrs'        => array('text' => 'Book now', 'url' => '/book'),
        'innerBlocks'  => array(),
        'innerHTML'    => '<div class="wp-block-button"><a class="wp-element-button wp-block-button__link has-text-color has-background wp-element-button" href="/book">Book now</a></div>',
        'innerContent' => array('<div class="wp-block-button"><a class="wp-element-button wp-block-button__link has-text-color has-background wp-element-button" href="/book">Book now</a></div>'),
    ),
);
$duplicateClassTokenReport = ( new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime() )->validateBlockSerialization($duplicateClassTokenButtonBlocks);
$duplicateClassTokenCodes = array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $duplicateClassTokenReport['findings'] ?? array());
$assert('warning' === ($duplicateClassTokenReport['status'] ?? ''), 'runtime warns on a button carrying a doubled class token');
$assert(in_array('duplicate_class_token', $duplicateClassTokenCodes, true), 'canonical save()-shape validator flags a duplicate class token on the inner button element');
$duplicateClassTokenFinding = null;
foreach ( $duplicateClassTokenReport['findings'] ?? array() as $finding ) {
    if ( 'duplicate_class_token' === ($finding['code'] ?? '') ) {
        $duplicateClassTokenFinding = $finding;
        break;
    }
}
$assert(is_array($duplicateClassTokenFinding) && in_array('wp-element-button', $duplicateClassTokenFinding['details']['duplicate_tokens'] ?? array(), true), 'duplicate_class_token finding names the doubled wp-element-button token');

// A canonical button (each class emitted once) must not be false-flagged.
$canonicalButtonValidity = (array) ($buttonResult['source_reports']['wp_block_validity'] ?? array());
$canonicalButtonCodes = array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $canonicalButtonValidity['findings'] ?? array());
$assert(! in_array('duplicate_class_token', $canonicalButtonCodes, true), 'canonical generated buttons are not flagged for duplicate class tokens');

$factory = new BlockFactory();

$listBlock = $factory->create(
    'core/list',
    array('style' => array('spacing' => array('blockGap' => '1.25rem'))),
    array($factory->create('core/list-item', array('content' => 'One')))
);
$listSerialized = serialize_blocks(array($listBlock));
$assert(! isset($listBlock['attrs']['style']['spacing']['blockGap']), 'core/list drops unsupported blockGap before serialization');
$assert('<ul class="wp-block-list"></ul>' === $listBlock['innerHTML'], 'core/list innerHTML carries the generated wp-block-list wrapper and no gap style');
$assert(! str_contains($listSerialized, 'blockGap'), 'core/list serialized attrs do not contain unsupported blockGap');
$assert(! str_contains($listSerialized, 'gap:'), 'core/list serialized markup does not contain unsupported gap style');
$assert(str_contains($listSerialized, '<ul class="wp-block-list"><!-- wp:list-item'), 'core/list serialized markup preserves child placeholders inside the generated wrapper');

$sizedListItem = $factory->create('core/list-item', array(
    'content' => 'Sized item',
    'style' => array('dimensions' => array('maxWidth' => '538.299px'), 'spacing' => array('padding' => array('bottom' => '43.646px'))),
));
$assert(! isset($sizedListItem['attrs']['style']['dimensions']['maxWidth']), 'core/list-item drops maxWidth that core save cannot reproduce');
$assert(! str_contains($sizedListItem['innerHTML'], 'max-width:'), 'core/list-item saved markup omits unsupported max-width');
$assert(str_contains($sizedListItem['innerHTML'], 'padding-bottom:43.646px'), 'core/list-item retains supported spacing styles');

$galleryImages = array(
    $factory->create('core/image', array('url' => '/one.jpg', 'alt' => 'One')),
    $factory->create('core/image', array('url' => '/two.jpg', 'alt' => 'Two')),
);
$defaultGallery = $factory->create('core/gallery', array('className' => 'source-gallery'), $galleryImages);
$assert(str_contains($defaultGallery['innerHTML'], 'class="wp-block-gallery has-nested-images columns-default is-cropped source-gallery"'), 'core/gallery emits core default structural classes');

$uncroppedGallery = $factory->create('core/gallery', array('columns' => 3, 'imageCrop' => false), $galleryImages);
$assert(str_contains($uncroppedGallery['innerHTML'], 'columns-3'), 'core/gallery emits its explicit column class');
$assert(! str_contains($uncroppedGallery['innerHTML'], 'is-cropped'), 'core/gallery respects disabled image cropping');

$borderedImage = $factory->create('core/image', array(
    'url' => '/bordered.jpg',
    'alt' => 'Bordered',
    'className' => 'source-image',
    'style' => array('border' => array('color' => '#ffffff', 'style' => 'solid')),
));
$assert(str_contains($borderedImage['innerHTML'], '<figure class="wp-block-image source-image blocks-engine-image"><img'), 'core/image omits metadata-skipped border classes from its canonical markup');
$assert(! str_contains($borderedImage['innerHTML'], 'has-border-color') && ! str_contains($borderedImage['innerHTML'], 'border-color:#ffffff'), 'core/image does not serialize metadata-skipped border styles without a source carrier');

$defaultTable = $factory->create(
    'core/table',
    array('body' => array(array('cells' => array(array('content' => 'A')))))
);
$assert(str_contains($defaultTable['innerHTML'], '<table class="has-fixed-layout">'), 'core/table defaults to has-fixed-layout in saved markup');

$nonFixedTable = $factory->create(
    'core/table',
    array('hasFixedLayout' => false, 'body' => array(array('cells' => array(array('content' => 'A')))))
);
$assert(str_contains($nonFixedTable['innerHTML'], '<table>'), 'core/table supports explicit non-fixed layout markup');
$assert(! str_contains($nonFixedTable['innerHTML'], 'has-fixed-layout'), 'core/table explicit non-fixed layout omits has-fixed-layout');

$separator = $factory->create('core/separator');
$assert('<hr class="wp-block-separator has-alpha-channel-opacity has-css-opacity" />' === $separator['innerHTML'], 'core/separator emits generated base and opacity classes exactly');

$search = $factory->create('core/search', array('label' => 'Find', 'placeholder' => 'Docs'));
$assert('' === $search['innerHTML'], 'core/search factory output is dynamic-save empty and cannot emit static form markup');
$assert(array('') === $search['innerContent'], 'core/search innerContent is empty static content for dynamic-save validity');
$assert('<!-- wp:search {"label":"Find","placeholder":"Docs"} --><!-- /wp:search -->' === serialize_blocks(array($search)), 'core/search serialization carries only block comments and attrs');

$placedCover = $factory->create('core/cover', array('url' => '/hero.jpg', 'contentPosition' => 'bottom left'));
$assert(array() === ( new CanonicalSaveShapeValidator() )->findings(array($placedCover)), 'core/cover save() emits the position class of its contentPosition');
$placedCover['attrs']['contentPosition'] = 'top right';
$assert(array() !== ( new CanonicalSaveShapeValidator() )->findings(array($placedCover)), 'a core/cover position class its contentPosition does not name is a divergence');

fwrite(STDOUT, "save-shape contract passed.\n");
