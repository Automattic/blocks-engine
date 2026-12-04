<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $label): void {
    if ( ! $condition ) {
        fwrite(STDERR, $label . PHP_EOL);
        exit(1);
    }
};

$factory = new BlockFactory();
foreach ( array(
    'core/image' => array( 'href', 'url' ),
    'core/button' => array( 'url' ),
    'core/media-text' => array( 'href', 'mediaUrl' ),
    'core/file' => array( 'href', 'textLinkHref' ),
) as $blockName => $keys ) {
    foreach ( $keys as $key ) {
        $value = 'unknown&amp;#58;//example.test/blocked.pdf';
        $block = $factory->create($blockName, array( 'text' => 'Open', 'fileName' => 'Open', $key => $value ));
        $assert(! str_contains(json_encode($block, JSON_THROW_ON_ERROR), 'blocked.pdf'), "$blockName $key drops an unsupported destination after decoding");
    }
}

// Cover images have the same passive data-image support as native image blocks.
$coverUrl = 'data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22/%3E';
$cover = $factory->create('core/cover', array( 'url' => $coverUrl ));
$assert($coverUrl === ($cover['attrs']['url'] ?? null) && str_contains($cover['innerHTML'], 'src="' . $coverUrl . '"'), 'cover retains a safe SVG image URL in attributes and markup');

$transformer = new HtmlTransformer();
$button = '<a class="btn" href="%s"%s>Open</a>';
$source = static fn (string $html): string => '<style>.btn,.button-shell{display:inline-block;background:#346;padding:10px 20px;color:white;border-radius:5px}.row{display:flex;gap:8px}</style>' . $html;
$mediaText = str_replace(
    array('justify-content: space-between; }', '.logo-link { display: inline-flex; }', 'href="/index.html"'),
    array('}', '.logo-link { display: inline-flex; flex: 1; } .cta { flex: 1; }', 'href="%s"'),
    (string) file_get_contents(__DIR__ . '/../fixtures/media-text-free-space-header-row/index.html')
);
foreach ( array(
    'linked image' => '<a href="%s"><img src="photo.jpg" alt="Photo"></a>',
    'file' => '<a href="%s.pdf" download>Download</a>',
    'media-text' => $mediaText,
    'single' => sprintf($button, '%s', ''),
    'wrapped' => '<div class="button-shell"><a href="%s">Open</a></div>',
    'row' => '<div class="row">' . sprintf($button, '%s', '') . sprintf($button, '/other', '') . '</div>',
    'aria-label' => sprintf($button, '%s', ' aria-label="Open the details"'),
    'SVG image' => '<p>Details <a href="%s"><svg viewBox="0 0 16 16"><path d="M0 0h16v16z"/></svg></a> here</p>',
    'GET form' => '<form method="get" action="%s"><label>Location <input name="location" value="north" placeholder="Choose a location" required></label><button type="submit">Apply filters</button></form>',
) as $shape => $html ) {
    $safe = $transformer->transform($source(sprintf($html, '/allowed')))->toArray();
    $marker = match ($shape) {
        'aria-label' => 'wp:custom/accessible-link',
        'linked image' => 'wp:image',
        'file' => 'wp:file',
        'media-text' => 'wp:media-text',
        'SVG image' => '<a href="/allowed"><img src="assets/materialized-svg/',
        'GET form' => 'action="/allowed"',
        default => 'wp:button ',
    };
    $assert(str_contains($safe['serialized_blocks'], '/allowed') && str_contains($safe['serialized_blocks'], $marker), "$shape retains an ordinary destination on the intended output path");
    if ( 'SVG image' === $shape ) {
        foreach ( array( 'https://example.test/help', '#details' ) as $destination ) {
            $linked = $transformer->transform($source(sprintf($html, $destination)))->toArray();
            $assert(str_contains($linked['serialized_blocks'], '<a href="' . $destination . '"><img src="assets/materialized-svg/'), 'SVG image retains absolute and fragment destinations');
        }
    }
    if ( 'GET form' === $shape ) {
        $mail = $transformer->transform($source(sprintf($html, 'mailto:team@example.test')))->toArray();
        $assert(! str_contains($mail['serialized_blocks'], 'wp:custom/authored-native-form'), 'native form actions do not accept mailto');
    }
    foreach ( array("\x01U\tN\nKNOWN://example.test/blocked", 'UN&amp;#9;KNOWN://example.test/blocked', 'data&amp;#58;blocked', 'FILE:/blocked') as $url ) {
        $result = $transformer->transform($source(sprintf($html, $url)))->toArray();
        $assert(! str_contains($result['serialized_blocks'], 'blocked'), "$shape drops an unsupported destination from saved markup");
        $assert(! str_contains(json_encode($result['blocks'], JSON_THROW_ON_ERROR), 'blocked'), "$shape drops an unsupported destination from block data");
    }
}

fwrite(STDOUT, "URL emission policy passed\n");
