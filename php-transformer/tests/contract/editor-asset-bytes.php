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
        '0696d1c8e599e87594332d4d1007afa2cb2374e30366d5896014de304141768f',
        (new AuthoredButtonBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-carousel' => array(
        'a38541aa2fad8bf82d337c46ddcba95eafe226c353b922d150563b3cf03a001c',
        (new AuthoredCarouselBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-input' => array(
        '3981fab517081ba80a40bc21f96f8f749ce8bbd14232bbdeef4cd09a48672b18',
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
        'c72c4d739cb6f7ef332c71768f224006c261546d781b0b8994ca9dbe6b5de3df',
        (new AuthoredNativeFormBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-select' => array(
        'ae6f3dc2f30746e80ba2214eba9641f72a668ebf0569467b251cd2f8aa2ed3b7',
        (new AuthoredSelectBlockGenerator())->definition($namespace)['assets'],
    ),
    'authored-textarea' => array(
        '0eaf4d5922e8109f172518acbe30e7b6fc4724a7b2894fab1e0888d547e5d544',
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
        '7d7705c73bcc0a8a0d05230d3231f796a3e92400ee045f0c6978df82e2ad8faf',
        (new CapturedDialogBlockContract())->definition("{$namespace}/captured-dialog")['assets'],
    ),
    CollectionFilterBlockGenerator::CHOICE => array(
        '6999ac5bb175e5bfe35f9d0fec12b8a969cc5a2ea1673d29a8e09ab79436f156',
        $collection->definition($namespace, CollectionFilterBlockGenerator::CHOICE)['assets'],
    ),
    CollectionFilterBlockGenerator::CHOICES => array(
        '99e303b214ffd9b115e793a18cd60c69ee14c6f760d25ade0695372f5eea01a8',
        $collection->definition($namespace, CollectionFilterBlockGenerator::CHOICES)['assets'],
    ),
    CollectionFilterBlockGenerator::EMPTY => array(
        '742e0a93b48a4777c5be8bba0dec42d4d2aca62eceb3c26e7b937d0a633d0f10',
        $collection->definition($namespace, CollectionFilterBlockGenerator::EMPTY)['assets'],
    ),
    CollectionFilterBlockGenerator::FIELD => array(
        '9e460764141c5b71dce08598f9a25e0c9b98d6bc59ea6b3ec9a034d6983c3111',
        $collection->definition($namespace, CollectionFilterBlockGenerator::FIELD)['assets'],
    ),
    CollectionFilterBlockGenerator::ROOT => array(
        '56ba8e799f1e290e7699400b5009dc5107afcd98e2140c3e754d76ca19e67295',
        $collection->definition($namespace, CollectionFilterBlockGenerator::ROOT)['assets'],
    ),
    CollectionFilterBlockGenerator::STATUS => array(
        'a953ab557aa3adf977576410c1f2cf7dc0a8a592416e8c3477d4d45c513ef60b',
        $collection->definition($namespace, CollectionFilterBlockGenerator::STATUS)['assets'],
    ),
    'copy-to-clipboard' => array(
        '211618aff3afd90f97990e686f193b2e04ed99b9eff9d70e08d61792b245a075',
        (new CopyToClipboardBlockGenerator())->definition('blocks-engine')['assets'],
    ),
    'custom' => array(
        '44f9c5c27885aa88318459706ac0c109a859c7ac1e2150c405bb8f702ac57262',
        (new CustomBlockGenerator())->assets("{$namespace}/custom"),
    ),
    'description-list' => array(
        'c95160137e8914bd04884df066824526aa221149b91882eb68c2a0b5bb5dc224',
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
        'a572ddb8b02ea7eabb2f9b90dac39b961457f2bbbfda24690f33d24646d66a61',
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
