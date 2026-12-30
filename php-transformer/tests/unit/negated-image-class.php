<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// core/image saves an image's classes and id on its figure. A rule that names
// images by what they lack (`img:not(.loaded){opacity:0}`, a lazy-loading
// gallery) must still tell the images apart by the names they had.
$image = static fn (string $attributes, string $alt): string => '<div class="slide"><img ' . $attributes . ' alt="' . $alt . '" width="40" height="40" src="data:image/gif;base64,R0lGODlhAQABAAAAACwAAAAAAQABAAA="></div>';
$source = '<!doctype html><html><head><style>.grid img:not(.loaded){opacity:0}.grid img:not(#lead,.wide){outline:2px solid red}</style></head><body><main><h1>Partners</h1><div class="grid">'
    . $image('class="loaded"', 'loaded') . $image('class="pending"', 'pending') . $image('', 'plain')
    . $image('class="loaded" id="lead"', 'lead') . '<div class="slide"><a href="/a">' . substr($image('class="loaded wide"', 'linked'), 19, -6) . '</a></div>'
    . '</div></main></body></html>';
$expected = array( 'loaded' => '1 solid', 'pending' => '0 solid', 'plain' => '0 solid', 'lead' => '1 none', 'linked' => '1 none' );

$result = (new HtmlTransformer())->transform($source)->toArray();
$css = '';
foreach ( $result['assets'] as $asset ) {
    if ( 'css' === ($asset['kind'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? null) ) {
        $css .= $asset['content'] . "\n";
    }
}
$chrome = HeadlessChrome::find();
if ( '' === $chrome ) {
    exit(0);
}
$probe = '<script>addEventListener("load",()=>{document.body.id="measured";document.body.dataset.images=JSON.stringify(Object.fromEntries([...document.querySelectorAll("main img")].map(i=>[i.alt,getComputedStyle(i).opacity+" "+getComputedStyle(i).outlineStyle])))})</script>';
$directory = HeadlessChrome::tempDirectory() . '/negated-image-class-' . bin2hex(random_bytes(6));
mkdir($directory);
$measure = static function (string $name, string $html) use ($chrome, $directory, $probe): array {
    $file = $directory . '/' . $name . '.html';
    file_put_contents($file, $html . $probe);
    $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, '#measured');
    preg_match('/data-images="([^"]*)"/', $dom, $match);
    return (array) json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
};
$failed = false;
foreach ( array( 'source' => $source, 'import' => '<!doctype html><style>' . $css . '</style><body>' . $result['serialized_blocks'] ) as $name => $html ) {
    $actual = $measure($name, $html);
    if ( $expected !== $actual ) {
        $failed = true;
        fwrite(STDERR, 'FAIL: ' . $name . ' images: ' . json_encode($actual) . PHP_EOL);
    }
}
array_map('unlink', array( $directory . '/source.html', $directory . '/import.html' ));
rmdir($directory);
exit($failed ? 1 : 0);
