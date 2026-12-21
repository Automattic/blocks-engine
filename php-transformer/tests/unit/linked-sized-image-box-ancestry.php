<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// `a > box > img`: whether the link folds into core/image (`figure.box > a > img`)
// depends on what the inverted ancestry would change, not on the box's name.
//
// Issue #5109: `a.act > div.art > img` must keep its source ancestry. Folding
// the link into core/image as `figure.art > a.act > img` inverts it, so
// `.act .art` and `.act img` stop selecting the logo box.
// Issue #8821: a box sized by a rule that reads only the box (`.wrap`, `.mat`)
// folds into a plain linked core/image whatever the box is called, and a link
// that draws its own frame keeps that frame outside the box as a core/group.

$hasClass = static fn (string $class): string => 'contains(concat(" ",normalize-space(@class)," ")," ' . $class . ' ")';
$cases = array(
    'box sized through the link' => array(
        'html' => '<style>.grid{display:grid;grid-template-columns:repeat(2,1fr)}.act{display:flex;flex-direction:column}.act .art{height:90px;max-width:200px}.act img{max-height:100%}</style>'
            . '<ol class="grid"><li><a class="act" href="/a"><div class="art"><img src="https://example.com/a.png" alt="A"></div></a></li><li><a class="act" href="/b"><span>Band B</span></a></li></ol>',
        'present' => array(
            '//*[' . $hasClass('act') . ']//*[' . $hasClass('art') . ']//img[@src="https://example.com/a.png"]' => '.act .art still selects the logo box.',
            '//a[@href="/a"]//img[@src="https://example.com/a.png"]' => 'The logo stays linked to its href.',
        ),
        'core_image' => true,
    ),
    // The wrapper class names a layout role (`wrap`, `hero`, `card`), which
    // once made its own width read as sizing the box through the link.
    'box sized by its own rule' => array(
        'html' => '<!doctype html><html><head><style>.wrap{width:100%}</style></head><body><a class="x" href="/p/"><div class="wrap"><img src="a.png"></div></a></body></html>',
        'present' => array(
            '//figure[' . $hasClass('wp-block-image') . ' and ' . $hasClass('wrap') . ']/a[@href="/p/" and ' . $hasClass('x') . ']/img[@src="a.png"]' => 'The link folds into core/image, keeping its class, inside the box figure.',
        ),
        'css' => array( '.wrap{width:100%}' => 'The box figure keeps its width rule.' ),
        'core_image' => true,
        'no_shell' => true,
    ),
    'link framing the box' => array(
        'html' => '<!doctype html><html><head><style>.hero-art{display:block;max-width:15.7rem;background:#fffbf2;border:1px solid #c5a6a3;padding:.5rem;transform:rotate(8deg)}.hero-mat,.hero-mat img{width:100%}.hero-mat{display:grid;place-items:center;aspect-ratio:1/1.12;overflow:hidden}</style></head>'
            . '<body><a class="hero-art hero-art--type" href="/p/" aria-label="Project"><div class="hero-mat"><img src="a.png"></div></a></body></html>',
        'present' => array(
            '//div[' . $hasClass('wp-block-group') . ' and ' . $hasClass('hero-art') . ']/figure[' . $hasClass('hero-mat') . ']/a[@href="/p/"]/img[@src="a.png" and @alt="Project"]' => 'The frame stays a group around the box, and the unnamed image takes the link name.',
        ),
        'absent' => array(
            '//figure//*[' . $hasClass('hero-art') . ']' => 'The frame is not drawn again inside the box.',
        ),
        'css' => array( 'transform:rotate(8deg)' => 'The frame keeps its own styles.' ),
        'core_image' => true,
        'no_shell' => true,
    ),
);

$failures = array();
foreach ( $cases as $name => $case ) {
    $result = (new HtmlTransformer())->transform($case['html'])->toArray();
    $markup = $result['serialized_blocks'];
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8"?><div>' . $markup . '</div>');
    $xpath = new DOMXPath($document);
    foreach ( $case['present'] ?? array() as $query => $message ) {
        if ( 0 === $xpath->query($query)->length ) {
            $failures[] = "$name: $message";
        }
    }
    foreach ( $case['absent'] ?? array() as $query => $message ) {
        if ( 0 !== $xpath->query($query)->length ) {
            $failures[] = "$name: $message";
        }
    }
    foreach ( $case['css'] ?? array() as $needle => $message ) {
        if ( ! str_contains($css, $needle) ) {
            $failures[] = "$name: $message";
        }
    }
    if ( ( $case['core_image'] ?? false ) && 1 !== preg_match('/<!-- wp:image /', $markup) ) {
        $failures[] = "$name: the image remains a native core/image.";
    }
    if ( ( $case['no_shell'] ?? false ) && str_contains($markup, '/layout-shell') ) {
        $failures[] = "$name: no generated layout shell wraps the linked image.";
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo "Linked sized image box ancestry passed\n";
