<?php
declare(strict_types=1);

/**
 * A large form list is read once: its markup is sanitized once however many
 * other fragments are, and its options are not searched for help text.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormControlMetadataBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;

$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) {
        fwrite(STDERR, 'page-compile-repeated-reads: ' . $message . PHP_EOL);
        exit(1);
    }
};

// Nested wrappers around large markup: each fragment is over a megabyte.
$list = '<ul>' . str_repeat('<li class="choice">Choice</li>', 40000) . '</ul>';
$fragments = array( $list, '<div>' . $list . '</div>', '<section><div>' . $list . '</div></section>' );
foreach ( array( 1, 2 ) as $round ) {
    SourceDom::$fragmentsSanitized = 0;
    foreach ( $fragments as $fragment ) {
        $assert($fragment === SourceDom::safeFallbackHtmlString($fragment), 'safe markup should not change');
    }
    $assert(( 1 === $round ? 3 : 0 ) === SourceDom::$fragmentsSanitized, "round {$round} sanitized " . SourceDom::$fragmentsSanitized . ' large fragments');
}
$unsafe = '<p onclick="go()">Text</p>';
foreach ( array( 1, 2 ) as $round ) {
    $assert('<p>Text</p>' === SourceDom::safeFallbackHtmlString($unsafe), "round {$round} should return the sanitized markup");
}

$counting = new class('div') extends DOMElement {
    public static int $liveRegionReads = 0;

    public function hasAttribute(string $qualifiedName): bool
    {
        self::$liveRegionReads += (int) ( 'aria-live' === $qualifiedName );
        return parent::hasAttribute($qualifiedName);
    }
};
$reads = array();
foreach ( array( 20, 200 ) as $options ) {
    $document = new DOMDocument();
    $document->registerNodeClass(DOMElement::class, $counting::class);
    $document->loadHTML('<form><div class="field"><label for="region">Region</label>'
        . '<button type="button" id="region" role="combobox" aria-haspopup="listbox" aria-controls="regions">Choose</button>'
        . '<div id="regions" role="listbox">' . str_repeat('<div role="option"><span>Choice</span></div>', $options) . '</div>'
        . '<p>Pick the closest one.</p></div></form>', LIBXML_NOERROR);
    $control = $document->getElementById('region');
    $counting::$liveRegionReads = 0;
    $metadata = ( new FormControlMetadataBuilder() )->control($control, true);
    $assert('Pick the closest one.' === ( $metadata['description'] ?? null ), 'the help text should be found: ' . json_encode($metadata));
    $reads[$options] = $counting::$liveRegionReads;
}
$assert($reads[20] === $reads[200], 'options should not be read as help text: ' . json_encode($reads));

echo 'page-compile-repeated-reads: ok ' . json_encode($reads) . PHP_EOL;
