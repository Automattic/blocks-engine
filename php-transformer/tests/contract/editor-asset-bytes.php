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
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CopyToClipboardBlockGenerator;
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

// Pin the shipped scripts after PHP has inlined helpers and bound block data.
$cases = array(
    'accessible-link' => array(
        '9266b999e5d4449af4e7ebceb6682e6ba5460c48d84a1b191f715bd7f98f181b',
        (new AccessibleLinkBlockGenerator())->definition($namespace)['assets'],
    ),
    'author-layout' => array(
        'c8550beff36c9361b45d12b0dfc27258eeaedb7c5c9b950396e7fdcaca9648e0',
        (new AuthorLayoutBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-button' => array(
        'ec6104d2935d67e1836a74db0900e9185048dfe73788751052066f3ee7274004',
        (new AuthoredButtonBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-carousel' => array(
        '84cfe6d945b97f714310944e0a49eea1f1a345b511855834fa242b1c8c04e423',
        (new AuthoredCarouselBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-input' => array(
        '1029abfd01cb38f0011fe2911cba465fc872ce521d100b127c9d8824d14f328a',
        (new AuthoredInputBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-label' => array(
        '10d4c8586fee7bfcfae730e4979cc6dbb8e9366115f49f6307e2afce8b8c79f5',
        (new AuthoredLabelBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-marquee' => array(
        '198bc84aa43defcdb6c9851f12731e216e2dedb63d948d0a4b2e1f1bb861fb9b',
        (new AuthoredMarqueeBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-native-form' => array(
        '4858962938f43ae0961b788f3f4cf1e9b7c3a02f1d07ac08174cf4a63ac6bc18',
        (new AuthoredNativeFormBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-select' => array(
        'cb6861256fa3b95af6de9bba7a545f70d794f44059959a5d829e3116a9ff92b0',
        (new AuthoredSelectBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-textarea' => array(
        '6834232020a7fac36c345093910db4a9fe5a94486a9e33f665ef45aae5e8e41f',
        (new AuthoredTextareaBlockGenerator())->definition($namespace)['assets'],
    ),
    'canvas' => array(
        '5eb1e81e4e5fe193f33dc970323656bedb734e9886b462b829fe35e6608d9a0a',
        (new CanvasBlockGenerator($session, new ProbeBlockCreator()))->definition($namespace)['assets'],
    ),
    'captured-choice-group' => array(
        '0e2be740d58bf18249e9c0eca52a03df2ee1592730e9dc60708b14b3bd7bbca0',
        (new CapturedChoiceGroupBlockGenerator())->definition("{$namespace}/captured-choice-group")['assets'],
    ),
    'captured-dialog' => array(
        '7d7705c73bcc0a8a0d05230d3231f796a3e92400ee045f0c6978df82e2ad8faf',
        (new CapturedDialogBlockContract())->definition("{$namespace}/captured-dialog")['assets'],
    ),
    CollectionFilterBlockGenerator::CHOICE => array(
        '1c0bdf42902ca5426aa70ee2791230a909fefac4c8cc2d8084433b5162fb8075',
        $collection->definition($namespace, CollectionFilterBlockGenerator::CHOICE)['assets'],
    ),
    CollectionFilterBlockGenerator::CHOICES => array(
        '68aaef5f5c250cf9a25a30f51464aa8f7500b6dfa67c61916f954e2899e1a22a',
        $collection->definition($namespace, CollectionFilterBlockGenerator::CHOICES)['assets'],
    ),
    CollectionFilterBlockGenerator::EMPTY => array(
        'c78d9b2096ed4984fbcfecd11aa45ccc8e9b8fbb66fb6a7f3d39ee8646703f1e',
        $collection->definition($namespace, CollectionFilterBlockGenerator::EMPTY)['assets'],
    ),
    CollectionFilterBlockGenerator::FIELD => array(
        '5196f3d723cdbc3e3527b1de62f05a969a6e95e5257332614082d07db79739bc',
        $collection->definition($namespace, CollectionFilterBlockGenerator::FIELD)['assets'],
    ),
    CollectionFilterBlockGenerator::ROOT => array(
        '7b7fade9d13c199142be1be71a0c36d4767d39009aaabc38e0a55baddbc0c2a0',
        $collection->definition($namespace, CollectionFilterBlockGenerator::ROOT)['assets'],
    ),
    CollectionFilterBlockGenerator::STATUS => array(
        'd4ddfbe04f45974587291af616c3c2641c62f72784e2e63787a1251121cfe6ad',
        $collection->definition($namespace, CollectionFilterBlockGenerator::STATUS)['assets'],
    ),
    'copy-to-clipboard' => array(
        '0808a10841e65848cffd6ac22f37f51745e0a401251743dbc75795b3abb4c960',
        (new CopyToClipboardBlockGenerator())->definition('blocks-engine')['assets'],
    ),
    'custom' => array(
        '44f9c5c27885aa88318459706ac0c109a859c7ac1e2150c405bb8f702ac57262',
        (new CustomBlockGenerator())->assets("{$namespace}/custom"),
    ),
    'description-list' => array(
        '63cb9f9db3fa040e25577942ed5bf7b42ca87af716a0182082f2fe1f1bfa9d66',
        (new DescriptionListBlockGenerator())->definition($namespace)['assets'],
    ),
    'layout-shell' => array(
        '14a4d7c6c605afcdfea351377f4be8b62a59207e56458b375c011c728c610101',
        (new LayoutShellBlockGenerator())->definition("{$namespace}/layout-shell")['assets'],
    ),
    'linked-responsive-content' => array(
        'a7c8172ada56fa9b1d19d167ee305088229a37164f9eaa67aa067a349c2db9de',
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
        '6e02d7bdb537d1229e8e18a717b2736eccc0bf28876f4c2769b0f942aa8a19e0',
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
