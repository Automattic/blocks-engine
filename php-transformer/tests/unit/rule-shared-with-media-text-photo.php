<?php
declare(strict_types=1);

/**
 * A rule that lists a Media & Text photo and other elements was kept for the
 * photo alone (#10423).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = '<!doctype html><html><head><style>#about{display:flex;justify-content:space-between}#about div{width:49%}.cover{width:36vw;background:orange}#about img{width:43%;height:29vw;object-fit:cover}'
    . '@media(max-width:760px){#about{display:block}.cover,#about div,#about img{width:100%}}</style></head><body><main><h1>Milo</h1><div class="cover">Night</div>'
    . '<section id="about"><img src="https://example.com/red.jpg" alt="red"><div><h2>About Milo</h2><p>I grew up above a record store.</p></div></section></main></body></html>';
$result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
$styles = implode("\n", array_map(static fn (array $asset): string => str_ends_with($asset['path'], '.css') ? (string) $asset['content'] : '', $result['assets']));
foreach ( array(
    'the photo keeps the phone rule'  => '/\.wp-block-media-text__media > img[^{}]*\{width:100%/',
    'the box beside it keeps it too'  => '/[{}]\.cover[^{}]*,#about [^{}]*\{width:100%\}/',
) as $case => $pattern ) {
    if ( 1 !== preg_match($pattern, $styles) ) {
        throw new RuntimeException($case . ': ' . $styles);
    }
}
echo "Rule shared with a Media & Text photo passed.\n";
