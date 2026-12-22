<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// #7470: an absolutely positioned image resolves against its positioned link.
// core/image keeps that link inside its figure, so the image stays positioned
// in the link, and the link's box keeps its place above the text after it.
$ratio = '.ratio{display:block;position:relative;height:0;padding-bottom:50%;overflow:hidden}';
$fill = 'position:absolute;top:0;left:0;width:100%;height:100%;object-fit:cover';
// Each row: stylesheet, inline link style, inline image style, link height.
$cases = array(
    'inline' => array( '', 'display:block;position:relative;height:0;padding-bottom:50%;overflow:hidden', $fill, 200 ),
    'stylesheet' => array( $ratio . '.photo{' . $fill . '}', '', '', 200 ),
    'stylesheet, type subject' => array( $ratio . '.ratio img{' . $fill . '}', '', '', 200 ),
    'stylesheet link, inline image' => array( $ratio, '', $fill, 200 ),
    'inline image without offsets in a flex link' => array( str_replace('display:block', 'display:flex', $ratio), '', 'display:block;position:absolute;width:100%;height:100%', 200 ),
    'link with a percentage height' => array( '.thumb{height:120px}.ratio{display:block;position:relative;height:100%}.photo{' . $fill . '}', '', '', 120 ),
);
$chrome = HeadlessChrome::find();
if ( '' === $chrome ) {
    exit(0);
}

// The block library rules that size a linked image.
$core = '.wp-block-image>a{display:inline-block}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}';
$frames = array();
$expected = array();
foreach ( $cases as $name => [ $css, $linkStyle, $imageStyle, $height ] ) {
    $source = '<style>body{margin:0}.list{width:400px}' . $css . '</style><div class="list"><div class="thumb">'
        . '<a class="ratio" href="/post/" style="' . $linkStyle . '"><img class="photo" src="/photo.png" width="500" height="600" alt="" style="' . $imageStyle . '"></a>'
        . '</div><h2>Post title</h2></div>';
    $result = (new HtmlTransformer())->transform($source)->toArray();
    $markup = $result['serialized_blocks'];
    if ( ! str_contains($markup, '<!-- wp:image ') ) {
        throw new RuntimeException($name . ': expected a native image block.');
    }
    $styles = '<style>' . $core . '</style><style>'
        . implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content')) . '</style>';
    $views = array(
        'source' => $source,
        'front end' => $styles . $markup,
        // The editor's image block writes this style on its link.
        'editor' => $styles . '<div class="editor-styles-wrapper">' . str_replace('<a ', '<a style="display:inline" ', $markup) . '</div>',
    );
    foreach ( $views as $view => $html ) {
        $frames[] = '<iframe width="1000" height="800" srcdoc="' . htmlspecialchars('<!doctype html><style>h2{margin:0}</style>' . $html) . '"></iframe>';
        $expected[$name . ', ' . $view] = array( 'link' => array( 0, 0, 400, $height ), 'image' => array( 0, 0, 400, $height ), 'title' => array( 0, $height ) );
    }
}

$file = tempnam(HeadlessChrome::tempDirectory(), 'ratio-link-');
rename($file, $file .= '.html');
try {
    file_put_contents($file, '<!doctype html>' . implode('', $frames) . '<script>onload=()=>{document.body.dataset.boxes=JSON.stringify([...document.querySelectorAll("iframe")].map(frame=>{'
        . 'const box=s=>{const r=frame.contentDocument.querySelector(s).getBoundingClientRect();return [r.x,r.y,r.width,r.height].map(Math.round)};'
        . 'return {link:box(".list a"),image:box(".list img"),title:box("h2").slice(0,2)}}))}</script>');
    $dom = (string) shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
} finally {
    unlink($file);
}
if ( ! preg_match('/data-boxes="([^"]+)"/', $dom, $match) ) {
    throw new RuntimeException('Missing browser measurements.');
}
$failures = array();
foreach ( array_combine(array_keys($expected), json_decode(html_entity_decode($match[1]), true, 512, JSON_THROW_ON_ERROR)) as $label => $actual ) {
    if ( $expected[$label] !== $actual ) {
        $failures[] = $label . ': expected ' . json_encode($expected[$label]) . ', got ' . json_encode($actual);
    }
}
if ( array() !== $failures ) {
    throw new RuntimeException(implode("\n", $failures));
}

echo "Linked fill image ratio link passed\n";
