<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AccessibleLinkBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthorLayoutBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredCarouselBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredInputBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredLabelBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredMarqueeBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredNativeFormBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredSelectBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredTextareaBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CanvasBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CapturedChoiceGroupBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CollectionFilterBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CustomBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\DescriptionListBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LayoutShellBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LinkedResponsiveContentBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LiveClockBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\MotionSequenceBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\ResponsiveLayoutBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\ResponsiveMediaBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\SvgArtworkBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\ThemeToggleBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ProbeBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$namespace = 'example';
$session = new HtmlTransformerSession(new Runtime(), new SourceElementDescription(new SourceElementClassifier(), new CommerceStructureRecognizer()));
$collection = new CollectionFilterBlockGenerator();

// These pins were captured from the bound assets before extracting the nowdocs.
$cases = array(
    'accessible-link' => array(
        'f8015a7b4881389a54333b3e3b138aaec633bd9ddeb3a4f91f937b1acfdb005b',
        (new AccessibleLinkBlockGenerator())->definition($namespace)['assets'],
    ),
    'author-layout' => array(
        'c8550beff36c9361b45d12b0dfc27258eeaedb7c5c9b950396e7fdcaca9648e0',
        (new AuthorLayoutBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-button' => array(
        '07fd4e6b1592beac73ee63caca002b8fdbccb7b11c845698877c67ec34151c74',
        (new AuthoredButtonBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-carousel' => array(
        'a38541aa2fad8bf82d337c46ddcba95eafe226c353b922d150563b3cf03a001c',
        (new AuthoredCarouselBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-input' => array(
        '0b983d9f3a032e8819cf43ef11ceeaf6b711c6221b1c1c2fb6becce4007600b8',
        (new AuthoredInputBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-label' => array(
        '712d84562c7efd80eb988be18dc8fa4333028e3a8f0606547f3888fa1be8d402',
        (new AuthoredLabelBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-marquee' => array(
        '198bc84aa43defcdb6c9851f12731e216e2dedb63d948d0a4b2e1f1bb861fb9b',
        (new AuthoredMarqueeBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-native-form' => array(
        'e6185e040baa4cf89e13177a551a6c774f2b8272ff6e3dbedcab50c5fd29ac07',
        (new AuthoredNativeFormBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-select' => array(
        '81378d45f63766393a63c6ce2d66a0f2b709747ad721f85c846c8b7fd9b3b6ed',
        (new AuthoredSelectBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-textarea' => array(
        'db609ed6cbe3770683c55bffaffb7a3b0b47faaa3651e7ded09c8c0cec133ef2',
        (new AuthoredTextareaBlockGenerator())->definition($namespace)['assets'],
    ),
    'canvas' => array(
        '5eb1e81e4e5fe193f33dc970323656bedb734e9886b462b829fe35e6608d9a0a',
        (new CanvasBlockGenerator($session, new ProbeBlockCreator()))->definition($namespace)['assets'],
    ),
    'captured-choice-group' => array(
        '692786875eaa4f6499fe764ef986d0e9866ce4c2f311f5ca60f0bca07f710f32',
        (new CapturedChoiceGroupBlockGenerator())->definition("{$namespace}/captured-choice-group")['assets'],
    ),
    'captured-dialog' => array(
        'be374695df692e3473ae57696f89618b707622bdc25bcfcc4ee4f525c5b3c388',
        (new CapturedDialogBlockContract())->definition("{$namespace}/captured-dialog")['assets'],
    ),
    CollectionFilterBlockGenerator::CHOICE => array(
        '70be19df710a728e3160be94e1221c25f0301ebbf6736720f03d20efee08d8ba',
        $collection->definition($namespace, CollectionFilterBlockGenerator::CHOICE)['assets'],
    ),
    CollectionFilterBlockGenerator::CHOICES => array(
        '44684e8693876e41ef4e16bf48b43cf9817f6a7e21eb8bb9a5a8330d3666345a',
        $collection->definition($namespace, CollectionFilterBlockGenerator::CHOICES)['assets'],
    ),
    CollectionFilterBlockGenerator::EMPTY => array(
        'd6897aed1759a3c12b95bb9fd731abafcb4b31a29226eba114c94021b6ac3ab9',
        $collection->definition($namespace, CollectionFilterBlockGenerator::EMPTY)['assets'],
    ),
    CollectionFilterBlockGenerator::FIELD => array(
        '0d1c1fa28860612f360a744753cb8061a50e91a82f26794e478d251cacd7d9a8',
        $collection->definition($namespace, CollectionFilterBlockGenerator::FIELD)['assets'],
    ),
    CollectionFilterBlockGenerator::ROOT => array(
        'e26ad1638d1d4ce966cbf31eb6d3384025836045a84475aab1609b11dd85ffb3',
        $collection->definition($namespace, CollectionFilterBlockGenerator::ROOT)['assets'],
    ),
    CollectionFilterBlockGenerator::STATUS => array(
        'c7915abb04d60a33f6252a60a24fa4d50d70d7783bd186d33957f55d0375f6ae',
        $collection->definition($namespace, CollectionFilterBlockGenerator::STATUS)['assets'],
    ),
    'custom' => array(
        '44f9c5c27885aa88318459706ac0c109a859c7ac1e2150c405bb8f702ac57262',
        (new CustomBlockGenerator())->assets("{$namespace}/custom"),
    ),
    'description-list' => array(
        '58b84c6752b30e80ac808497006112840cc21407e40735f7bc49259c5ba1b297',
        (new DescriptionListBlockGenerator())->definition($namespace)['assets'],
    ),
    'layout-shell' => array(
        '14a4d7c6c605afcdfea351377f4be8b62a59207e56458b375c011c728c610101',
        (new LayoutShellBlockGenerator())->definition("{$namespace}/layout-shell")['assets'],
    ),
    'linked-responsive-content' => array(
        '2058bfa19b16307f61c0bb15d6bfaded754ae6087d647a8e8956dd811c65c030',
        (new LinkedResponsiveContentBlockGenerator())->definition($namespace)['assets'],
    ),
    'live-clock' => array(
        '54d9988aa5a8dd33811229624689aaf6f8dcb923928e57a106b5b67fe86c75d2',
        (new LiveClockBlockGenerator())->definition("{$namespace}/live-clock")['assets'],
    ),
    'motion-sequence' => array(
        'f9e3c9b852caf745d4e374ee0de0f88ee10b13e64a89b1f32254ae1b3e761ba2',
        (new MotionSequenceBlockGenerator())->definition("{$namespace}/motion-sequence")['assets'],
    ),
    'responsive-layout' => array(
        'b8d9c613f4ba286d80914a26adeb9929b6dc3e1ea431ddb3ae5616380144c4e6',
        (new ResponsiveLayoutBlockGenerator())->assets("{$namespace}/responsive-layout"),
    ),
    'responsive-media' => array(
        '45dbf4d5faf85b96bdef2bb5c76e20b388d37912aff369fb8a003bd410633590',
        (new ResponsiveMediaBlockGenerator())->assets("{$namespace}/responsive-media"),
    ),
    'svg-artwork' => array(
        '27d19ce8c76cbec7718b5aff3aa571c735fc084734bc162ac9f2932e05d07448',
        (new SvgArtworkBlockGenerator())->assets("{$namespace}/svg-artwork"),
    ),
    'theme-toggle' => array(
        '9043ef1b8201b6730a82f34174716c77d28fae03ab98abccfb4b18ce9b84ff4e',
        (new ThemeToggleBlockGenerator())->definition($namespace)['assets'],
    ),
);

foreach ( $cases as $block => [$expected, $assets] ) {
    $actual = hash('sha256', $assets['index.js']);
    if ( $expected !== $actual ) {
        fwrite(STDERR, "Bound editor asset for {$block} changed: expected {$expected}, got {$actual}.\n");
        exit(1);
    }
}

foreach ( glob(dirname(__DIR__, 2) . '/resources/editor/*/index.js') ?: array() as $path ) {
    if ( 1 !== preg_match("/registerBlockType\\(\\s*'__BLOCK_NAME__'\\s*,/", (string) file_get_contents($path)) ) {
        fwrite(STDERR, "Editor template {$path} must register with the single-quoted block name placeholder.\n");
        exit(1);
    }
}

fwrite(STDOUT, "Editor template placeholders and bound asset SHA-256 pins passed.\n");
