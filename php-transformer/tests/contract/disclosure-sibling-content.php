<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A toggle and its panel often share a wrapper with other content. That
// content stays at its source position around the native disclosure.
$toggle = '<button type="button" aria-expanded="false" aria-controls="panel">Categories</button>';
$panel = '<div id="panel"><p>Panel copy</p></div>';
$cases = array(
    'after the panel'      => array( $toggle . $panel . '<ul><li>Desktop list</li></ul>', array( 'details', 'list' ) ),
    'before the toggle'    => array( '<h2>Topics</h2>' . $toggle . $panel, array( 'heading', 'details' ) ),
    'loose text'           => array( $toggle . $panel . 'Loose text', array( 'details', 'paragraph' ) ),
    'only the disclosure'  => array( $toggle . '<svg aria-hidden="true"></svg><div></div>' . $panel, array( 'details' ) ),
    'beside a boxed panel' => array( $toggle . '<div>' . $panel . '<p>Boxed copy</p></div>', array() ),
);
foreach ( $cases as $name => list($body, $expected) ) {
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files'      => array( 'index.html' => '<!doctype html><html><body><main><h1>Title</h1><div class="filters">' . $body . '</div></main></body></html>' ),
    ))->toArray();
    $markup = $result['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'];
    foreach ( array( 'Categories', 'Panel copy', 'Desktop list', 'Topics', 'Loose text', 'Boxed copy' ) as $copy ) {
        if ( str_contains($body, $copy) && ! str_contains($markup, $copy) ) {
            fwrite(STDERR, "FAIL {$name}: \"{$copy}\" was dropped\n");
            exit(1);
        }
    }
    preg_match_all('/<!-- wp:(details|list|heading|paragraph)(?= )/', (string) preg_replace('#(<details.*?)<!-- wp:paragraph.*?</details>#s', '$1', (string) preg_replace('#<!-- wp:heading \{"level":1.*?/wp:heading -->#s', '', $markup)), $blocks);
    if ( array() !== $expected && $expected !== $blocks[1] ) {
        fwrite(STDERR, "FAIL {$name}: expected " . json_encode($expected) . ', got ' . json_encode($blocks[1]) . "\n");
        exit(1);
    }
}

echo "Disclosure sibling content contract passed.\n";
