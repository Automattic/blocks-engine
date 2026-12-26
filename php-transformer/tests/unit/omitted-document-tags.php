<?php
/**
 * A page that leaves out `<html>`, `<head>` or `<body>` compiles like the page
 * a browser builds from it, one table row per shape.
 *
 * `written` rows compare the whole result with the same page with its tags
 * written. `kept` rows are sources no tag may be added to.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/** @param array<string,string> $pages @return array<string,mixed> The compiled result without its timings. */
$compile = static function (array $pages): array {
    $files = array();
    foreach ( $pages as $path => $content ) {
        $files[] = array('path' => $path, 'content' => $content, 'kind' => 'html');
    }
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    unset($result['metrics']['transform_duration_ms'], $result['metrics']['step_timings'], $result['source_reports']['conversion_report']['metrics']['transform_duration_ms']);

    return $result;
};

$head = '<meta charset="utf-8"><title>Blue Fern Bakery</title><style>body{margin:0;background:#fff6e5;color:#552610;font:17px/1.55 Arial,sans-serif;text-align:center}</style>';
$content = '<header><a href="index.html">Blue Fern</a></header><main><h1>Fresh bread</h1><p>Made to order every morning.</p></main>';
$page = '<!doctype html><html lang="en"><head>' . $head . '</head><body>' . $content;
$decoys = '<!-- <body class="draft"> --></1 <body><script>var sample = "<body class=\'demo\'>";</script>'
    . '<template><template><body></template><!-- </template> --><p title="</template>">Row</p></template>';
$icon = '<svg><title>Bread</title></svg>';
$late = '<div><template shadowrootmode="open"><body>Panel</body></template></div>';
$openers = array(
    'index.html' => '<noscript><p>Call us.</p></noscript>' . $content,
    'break.html' => '</br>' . $content,
    'soon.html'  => '</body></html>',
    'empty.html' => '</html>',
    'note.html'  => '<main><p>Closed</p></main><!-- <body> --!>',
);

$written = array(
    // The reported page: the `body` rule was pruned as naming an absent element.
    'no head and no body' => array(
        array('index.html' => '<!doctype html><html lang="en">' . $head . $content),
        array('index.html' => $page),
    ),
    // `</head>` is authored, so only the body tag may be added after it.
    'a written head and no body' => array(
        array('index.html' => '<!doctype html><html lang="en"><head>' . $head . '</head>' . $content),
        array('index.html' => $page),
    ),
    // Nothing closes the authored head, which alone makes the page a document.
    'an unclosed head and no html' => array(
        array('index.html' => '<HEAD>' . $head . $content),
        array('index.html' => '<html><HEAD>' . $head . '</head><body>' . $content),
    ),
    // Neither text that spells the tag nor a template's own markup is the tag,
    // before the body opens or after.
    'a body tag only in comments, scripts and templates' => array(
        array('index.html' => '<!doctype html><html lang="en">' . $head . $decoys . $content . $icon . $decoys . $late),
        array('index.html' => '<!doctype html><html lang="en"><head>' . $head . $decoys . '</head><body>' . $content . $icon . $decoys . $late),
    ),
    // Each piece after the head opens the body in a browser.
    'a noscript or an end tag after the head' => array(
        array_map(static fn (string $rest): string => '<!doctype html><html><head>' . $head . '</head>' . $rest, $openers),
        array_map(static fn (string $rest): string => '<!doctype html><html><head>' . $head . '</head><body>' . $rest, $openers),
    ),
    // Only an SVG closes a script in place, so a body tag further on leaves no doubt.
    'a script tag that ends in a slash' => array(
        array('index.html' => '<!doctype html><html lang="en"><script src="menu.js"/></script>' . $head . $content . $decoys),
        array('index.html' => '<!doctype html><html lang="en"><head><script src="menu.js"/></script>' . $head . '</head><body>' . $content . $decoys),
    ),
    // Each page is read on its own: a sibling's tag does not stand in for it.
    'two pages where only one has the tag' => array(
        array('index.html' => $page, 'menu.html' => '<!doctype html><html lang="en">' . $head . $content),
        array('index.html' => $page, 'menu.html' => $page),
    ),
    // The declared kind makes it a page; the path has no extension to go by.
    'a page whose path has no extension' => array(
        array('index.html' => $page, 'menu' => '<!doctype html><html lang="en">' . $head . $content),
        array('index.html' => $page, 'menu' => $page),
    ),
);

$kept = array(
    'an uppercase body tag' => '<!DOCTYPE HTML><HTML><HEAD>' . $head . '</HEAD><BODY CLASS="shop">' . $content . '</BODY></HTML>',
    'a body tag after a head left out' => '<!doctype html><html lang="en">' . $head . '<body>' . $content,
    'a body tag after content, which a browser merges' => '<!doctype html><html lang="en">' . $head . '<div>Notice</div><body class="shop">' . $content . '</body></html>',
    'a frameset, which a body tag would replace' => '<!doctype html><html><head><title>Menu</title></head><frameset cols="50%,*"><frame src="a.html"><frame src="b.html"></frameset></html>',
    'a body tag after an SVG title closed in place' => '<!doctype html><html lang="en">' . $head . '<svg><title/></svg><body class="shop">' . $content,
    'a body tag after an SVG template closed in place' => '<!doctype html><html lang="en">' . $head . '<svg><template/></svg><body class="shop">' . $content,
    'a body tag between an SVG title closed in place and a later title' => '<!doctype html><html lang="en">' . $head . '<svg><title/></svg><body class="shop"><svg><title>Logo</title></svg>' . $content,
    'a body tag after an SVG title closed in place and an end tag in a comment' => '<!doctype html><html lang="en">' . $head . '<svg><title/></svg><!-- </title><script> --><body class="shop">' . $content . '<script>1</script>',
    'a body tag after a template that never closes' => '<!doctype html><html lang="en">' . $head . '<div><template></div><body class="shop">' . $content,
    'a body tag between an SVG template closed in place and a stray end tag' => '<!doctype html><html lang="en">' . $head . '<svg><template/></svg><body class="shop"></template>' . $content,
    'a fragment' => '<style>body{background:#fff6e5}</style><template><!doctype html></template>' . $content,
);

$failures = array();
foreach ( $written as $name => [ $omitted, $expected ] ) {
    $result = $compile($omitted);
    if ( $compile($expected) !== $result ) {
        $failures[] = $name . ': must compile like the same page with its tags written.';
    }
    foreach ( $result['source_reports']['compiled_site']['pages'] as $compiled ) {
        $root = $compiled['design_usage']['root']['background'] ?? null;
        if ( '#fff6e5' !== $root ) {
            $failures[] = $name . ': ' . $compiled['source_path'] . ' must keep the background of the body rule, got ' . var_export($root, true) . '.';
        }
    }
}
foreach ( $kept as $name => $source ) {
    if ( $source !== $compile(array('index.html' => $source))['source_reports']['compiled_site']['pages'][0]['html'] ) {
        $failures[] = $name . ': must reach the compiler as authored.';
    }
}

// A direct conversion reads no artifact; an unclosed head swallowed its content.
$convert = static function (string $html): array {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    return array($result['serialized_blocks'], $result['assets'], $result['source_reports']['head_metadata'] ?? null);
};
if ( $convert('<!doctype html><html><head>' . $head . '</head><body>' . $content) !== $convert('<!doctype html><head>' . $head . $content) ) {
    $failures[] = 'a direct conversion: must convert like the same page with its tags written.';
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "omitted document tags passed\n";
