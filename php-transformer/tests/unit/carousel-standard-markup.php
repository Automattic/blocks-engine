<?php
/** A carousel marked only with ARIA, or paged by bare arrow buttons, becomes the carousel block. */
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$quotes   = '<div class="slides"><p>One</p><p hidden>Two</p><p hidden>Three</p></div>';
$groups   = '<div><div role="group" aria-roledescription="slide"><p>One</p></div><div role="group" aria-roledescription="slide" hidden><p>Two</p></div><div role="group" aria-roledescription="slide" hidden><p>Three</p></div></div>';
$labelled = '<button aria-label="Previous">&larr;</button><button aria-label="Next">&rarr;</button>';
$arrows   = '<button>&larr;</button><button>&rarr;</button>';

// Root attributes, slides, controls, and whether it is a carousel.
$cases = array(
    'ARIA root'                => array('aria-roledescription="carousel"', $quotes, $labelled, true),
    'ARIA root and slides'     => array('role="region" aria-roledescription="carousel"', $groups, $labelled, true),
    'bare arrows'              => array('class="slideshow"', $quotes, $arrows, true),
    'bare arrows in a wrapper' => array('class="slideshow"', $quotes, '<div class="controls">' . $arrows . '</div>', true),
    'arrows beside plain text' => array('class="posts"', '<div class="slides"><p>One</p><p>Two</p></div>', $arrows, false),
);

$failures = 0;
foreach ( $cases as $name => [ $root, $slides, $controls, $carousel ] ) {
    $html   = '<!doctype html><html><body><section ' . $root . '>' . $slides . $controls . '</section></body></html>';
    $blocks = ( new ArtifactCompiler() )->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['serialized_blocks'];
    preg_match_all('/<button[^>]* data-carousel-(previous|next)=/', $blocks, $buttons);
    if ( $carousel !== str_contains($blocks, '"presentation":"slideshow","slideCount":3')
        || $buttons[1] !== ( $carousel ? array('previous', 'next') : array() )
    ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $name . "\n");
    }
}

echo 'Carousel standard markup: ' . $failures . " failure(s)\n";
exit($failures > 0 ? 1 : 0);
