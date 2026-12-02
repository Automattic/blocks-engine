<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// Two routes share a header captured as desktop, middle and phone documents.
// In the middle and phone copies the link list's wrapper moves off-screen and
// a menu toggle shows beside a hidden drawer whose rows repeat the links as
// `li.nav-item`. Each of those rows is one entry, not a second menu, so the
// list keeps its toggle and becomes a responsive core/navigation in each
// copy. Core's open button renders inside that navigation, so the
// off-screen wrapper kept around it must not hide the button.

$header = static function (string $kind, bool $toggle): string {
    $links = '<li class="nav-item"><a class="nav-link" href="/#one">One</a></li><li class="nav-item"><a class="nav-link" href="/#two">Two</a></li>'
        . '<li class="nav-item"><a class="nav-link" href="/page-b/">Three</a></li>';

    return '<header class="site-header"><nav class="shell" aria-label="Main navigation"><div class="inner"><div class="bar"><a class="brand" href="/"><h3>Brand</h3></a>'
        . '<div class="end"><div class="cluster"><div class="links" style="min-width:0"><ul class="menu">' . $links . '</ul></div>'
        . ( $toggle
            ? '<div class="slot"><div class="toggle" role="button" tabindex="0" aria-label="Open menu"><svg width="20" height="20" viewBox="0 0 20 20"><path d="M1 3h18v2H1zm0 6h18v2H1zm0 6h18v2H1z" fill="currentColor"/></svg></div>'
                . '<div class="drawer"><div class="drawer-list">' . $links . '</div></div></div>'
            : '' )
        . '</div></div></div></div></nav></header>';
};
$offScreen = '{display:inline-block!important;position:fixed;top:0;left:-9999px;opacity:0;pointer-events:none;white-space:nowrap}';
$css = '.bar{display:flex;align-items:center;justify-content:space-between}.end,.cluster{display:flex;align-items:center}'
    . '.menu{display:flex;gap:16px;list-style:none;align-items:center}.toggle{display:flex;cursor:pointer;margin-left:16px}.drawer{display:none}'
    . '.data-blocks-engine-capture-middle-document,.data-blocks-engine-capture-mobile-document{display:none!important}'
    . '@media(min-width:576px) and (max-width:767px){.data-blocks-engine-capture-desktop-document{display:none!important}.data-blocks-engine-capture-middle-document{display:contents!important}}'
    . '@media(max-width:575px){.data-blocks-engine-capture-desktop-document{display:none!important}.data-blocks-engine-capture-mobile-document{display:contents!important}}'
    . ':where(.data-blocks-engine-capture-middle-document) .links' . $offScreen
    . ':where(.data-blocks-engine-capture-mobile-document) .links' . $offScreen;
$files = array();
foreach ( array( 'index.html' => 'Home', 'page-b/index.html' => 'Page B' ) as $path => $title ) {
    $body = '';
    foreach ( array( 'desktop' => false, 'middle' => true, 'mobile' => true ) as $kind => $toggle ) {
        $body .= '<div class="data-blocks-engine-capture-' . $kind . '-document" data-blocks-engine-capture-document-scope="">'
            . $header($kind, $toggle) . '<main><h1>' . $title . '</h1><p>' . $title . ' text.</p></main></div>';
    }
    $files[$path] = '<!doctype html><html><head><title>' . $title . '</title><style>' . $css . '</style></head><body>' . $body . '</body></html>';
}

$result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => $files ))->toArray();
$plan = ( new WordPressSitePlan() )->fromCompilerResult($result);
$part = (string) ( array_column($plan['template_parts'], 'canonical_block_markup', 'area')['header'] ?? '' );
$css = (string) json_encode($result, JSON_UNESCAPED_SLASHES);

$failures = array();
if ( '' === $part ) {
    $failures[] = 'The header becomes a shared part.';
}
preg_match_all('/<!-- wp:navigation (\{.*?\}) \/?-->/', $part, $matches);
$toggleMarkers = array();
foreach ( $matches[1] as $json ) {
    $classes = explode(' ', (string) ( json_decode($json, true)['className'] ?? '' ));
    if ( ! in_array('blocks-engine-native-responsive-navigation', $classes, true) ) {
        continue;
    }
    foreach ( $classes as $class ) {
        if ( str_starts_with($class, 'blocks-engine-native-navigation-toggle-') ) {
            $toggleMarkers[] = $class;
        }
    }
}
// Each copy that shows the toggle keeps it as Core's open button.
$toggleCopies = substr_count($part, '"className":"data-blocks-engine-capture-middle-document"') + substr_count($part, '"className":"data-blocks-engine-capture-mobile-document"');
if ( 0 === $toggleCopies || $toggleCopies !== count($toggleMarkers) ) {
    $failures[] = 'Each toggle copy (' . $toggleCopies . ') gets a responsive navigation in the header part, got ' . count($toggleMarkers);
}
foreach ( array_unique($toggleMarkers) as $marker ) {
    if ( 1 !== preg_match('/\.wp-block-group:has\(> [^{]*' . preg_quote($marker, '/') . '\):not\(:has\(> :not\([^{]*\)\)\)\{display:contents!important\}/', $css) ) {
        $failures[] = 'The off-screen list wrapper around ' . $marker . ' is dissolved, so Core\'s open button shows.';
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode(PHP_EOL . 'FAIL: ', $failures) . PHP_EOL);
    exit(1);
}
echo "Navigation toggle hidden list box wrapper passed\n";
