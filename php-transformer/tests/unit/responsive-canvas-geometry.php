<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n");
};
$css = static function (array $result): string {
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( 'author-css' === ($asset['source'] ?? '') ) {
            return (string) ($asset['content'] ?? '');
        }
    }
    return '';
};

$result = (new HtmlTransformer())->transform(
    '<style>#page-shell{min-width:980px;background:#fff}.page-strip{min-width:980px;padding:24px}.product-card{min-width:42rem;width:30rem}</style>'
    . '<div id="page-shell"><header class="page-strip"><p>Header</p></header><main class="page-strip"><section><p>Body</p></section><div class="product-card"><p>Card</p></div></main><footer class="page-strip"><p>Footer</p></footer></div>'
)->toArray();
$authorCss = $css($result);

$assert(! str_contains($authorCss, '#page-shell{min-width:980px') && ! str_contains($authorCss, '.page-strip{min-width:980px'), 'desktop canvas minimum widths are removed from page shell and section strips');
$assert(substr_count($authorCss, 'min-width:0') === 2 && substr_count($authorCss, 'max-width:100%') === 2, 'page shell and section strips receive bounded responsive geometry');
$assert(str_contains($authorCss, '#page-shell{background:#fff;min-width:0;max-width:100%}') && str_contains($authorCss, '.page-strip{padding:24px;min-width:0;max-width:100%}'), 'desktop paint and section spacing survive the responsive projection');
$assert(str_contains($authorCss, '.product-card{min-width:42rem;width:30rem}'), 'authored content minimum widths remain unchanged');

$unmatched = (new HtmlTransformer())->transform('<style>.desktop-shell{min-width:980px}</style><main><p>Content</p></main>')->toArray();
$assert(str_contains($css($unmatched), '.desktop-shell{min-width:980px}'), 'unmatched author selectors retain their minimum widths');

$ambiguous = (new HtmlTransformer())->transform(
    '<style>.wide{min-width:980px}</style><div class="wide"><section><p>Shell</p></section></div><div><p class="wide">Content</p></div>'
)->toArray();
$assert(str_contains($css($ambiguous), '.wide{min-width:980px}'), 'mixed shell and content selectors retain the authored minimum width');
$assert(
    in_array('responsive_geometry_ambiguous_min_width', array_column($ambiguous['diagnostics'] ?? array(), 'code'), true),
    'mixed shell and content minimum-width selectors remain intact and emit a diagnostic'
);

$variableWidth = (new HtmlTransformer())->transform(
    '<style>:root{--site-width:980px}body:not(.responsive) #site-root{min-width:var(--site-width)}</style><div class="document-variant"><div id="site-root"><main><p>Content</p></main></div></div>'
)->toArray();
$assert(
    str_contains($css($variableWidth), 'body:not(.responsive) #site-root{min-width:var(--site-width)}'),
    'document-state-gated minimum widths keep the authored predicate and source custom property'
);

$percentageHeight = (new HtmlTransformer())->transform(
    '<style>footer{height:auto}.footer-frame{height:100%!important}.footer-grid{display:grid;grid-template-rows:1fr min-content;height:100%}.footer-background{position:absolute;inset:0;height:100%}.background-grid{position:absolute;inset:0;display:grid;grid-template-rows:1fr}.definite-frame{height:320px}.definite-frame>.fill{height:100%}.media-fill{height:100%;object-fit:cover}.mixed-fill{height:100%}@media(max-width:600px){.mobile-footer-frame{height:100%}}</style>'
    . '<footer><div class="footer-frame"><div class="footer-grid"><nav>Links</nav><p>Copyright</p></div><div class="footer-background"></div><div class="background-grid"><img src="background.jpg" alt=""></div></div></footer>'
    . '<section><div class="mobile-footer-frame"><p>Mobile links</p><p>Mobile copyright</p></div></section>'
    . '<div class="definite-frame"><div class="fill">Card</div><img class="media-fill" src="card.jpg" alt=""></div>'
    . '<footer><div class="mixed-fill">Safe shell</div></footer><div class="definite-frame"><div class="mixed-fill">Definite fill</div></div>'
)->toArray();
$percentageHeightCss = $css($percentageHeight);
$assert(str_contains($percentageHeightCss, '.footer-frame{height:auto!important}') && str_contains($percentageHeightCss, '.footer-grid{display:grid;height:auto;grid-template-rows:minmax(auto,max-content) min-content}'), 'indefinite-height footer wrappers and fractional row tracks collapse without changing declaration priority');
$assert(str_contains($percentageHeightCss, '@media(max-width:600px){.mobile-footer-frame{height:auto}}'), 'responsive structural variants receive the same percentage-height projection');
$assert(str_contains($percentageHeightCss, '.footer-background{position:absolute;inset:0;height:100%}') && str_contains($percentageHeightCss, '.definite-frame>.fill{height:100%}') && str_contains($percentageHeightCss, '.media-fill{height:100%;object-fit:cover}'), 'positioned layers, definite-height components, and replaced media retain authored fill geometry');
$assert(str_contains($percentageHeightCss, '.background-grid{position:absolute;inset:0;display:grid;grid-template-rows:1fr}'), 'positioned fill grids retain fractional tracks sized by their containing block');
$assert(str_contains($percentageHeightCss, '.mixed-fill{height:100%}'), 'mixed structural and height-owning selectors retain their authored percentage height');
$assert(in_array('responsive_geometry_ambiguous_percentage_height', array_column($percentageHeight['diagnostics'] ?? array(), 'code'), true), 'mixed percentage-height selectors emit a bounded ambiguity diagnostic');

foreach ( array( 'absolute', 'fixed' ) as $position ) {
    foreach ( array( '@media(min-width:1080px)', '@supports(display:grid)', '@container(min-width:600px)' ) as $condition ) {
        $layerRule = '.paint-layer{height:100%!important;position:' . $position . ';top:0;left:0;width:100%}';
        $conditionalPaint = (new HtmlTransformer())->transform(
            '<style>.paint-host{position:relative}.paint-color{position:absolute;inset:0;background:#fbff4a}' . $condition . '{' . $layerRule . '.flow-frame{height:100%}}</style>'
            . '<section><div class="paint-host"><p>Visible flow content sizes the host.</p><div class="paint-layer" aria-hidden="true"><div class="paint-color"></div></div></div><div class="flow-frame"><p>Ordinary in-flow frame.</p></div></section>'
        )->toArray();
        $conditionalPaintCss = $css($conditionalPaint);
        $assert(str_contains($conditionalPaintCss, $layerRule), $condition . ' preserves the ' . $position . ' paint layer percentage height and priority');
        $assert(str_contains($conditionalPaintCss, '.flow-frame{height:auto}'), $condition . ' still projects genuinely auto-sized in-flow frames');
    }
}

$gridPercentageHeight = (new HtmlTransformer())->transform(
    '<style>.image-grid{display:grid;grid-template-rows:repeat(2,minmax(120px,auto))}.image-cell{grid-area:1/1/3/2}.image-frame,.image-inner{height:100%}.image-well{height:100%!important;position:relative}.image-well img{position:absolute;width:100%;height:100%;object-fit:cover}</style>'
    . '<section><div class="image-grid"><div class="image-cell"><div class="image-frame"><div class="image-inner"><div class="image-well"><img src="photo.jpg" alt="Photo"></div></div></div></div></div></section>'
)->toArray();
$gridPercentageHeightCss = $css($gridPercentageHeight);
$assert(str_contains($gridPercentageHeightCss, '.image-frame,.image-inner{height:100%}'), 'percentage-height wrapper chains retain the definite block size received from a stretched grid cell');
$assert(str_contains($gridPercentageHeightCss, '.image-well{height:100%!important;position:relative}'), 'positioned image wells retain their percentage height and declaration priority inside a definite grid');

// The same imported stylesheet is projected under a media-query list, while
// ancestor declarations retain their individual viewport condition stacks.
$stretchLayout = '.row{display:flex}.row>div{width:50%}.image{min-height:300px}.image .photo{height:100%;background:url(x.jpg) center/cover}';
$stretchBody = '<main><section class="row"><div><p>Content sizes the row.</p></div><div class="image"><div class="photo"></div></div></section></main>';
$rangeImports = '<style media="all">@import url("/s.css") (min-width:641px);</style>'
    . '<style media="all">@import url("/s.css") (min-width:481px) and (max-width:640px);</style>'
    . '<style media="all">@import url("/s.css") (max-width:480px);</style>';
foreach ( array(
    'unconditioned' => '<style>' . $stretchLayout . '</style>',
    'one media condition' => '<style>@media(min-width:641px){' . $stretchLayout . '}</style>',
    'imported per viewport range' => $rangeImports,
    'only one stretched disjunct' => $rangeImports . '<style>@media(min-width:641px){.row{flex-direction:column}}@media(min-width:481px) and (max-width:640px){.row{flex-direction:column}}</style>',
    'every disjunct auto-sized' => $rangeImports . '<style>.row{flex-direction:column}</style>',
) as $label => $head ) {
    $compiled = (new ArtifactCompiler())->compile(array( 'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head>' . $head . '</head><body>' . $stretchBody . '</body></html>' ),
        array( 'path' => 's.css', 'kind' => 'css', 'content' => $stretchLayout ),
    ) ))->toArray();
    $compiledCss = '';
    foreach ( $compiled['assets'] as $asset ) {
        if ( str_ends_with($asset['path'] ?? '', '.css') ) {
            $compiledCss .= $asset['content'] ?? '';
        }
    }
    $expectedHeight = 'every disjunct auto-sized' === $label ? 'auto' : '100%';
    $unexpectedHeight = 'auto' === $expectedHeight ? '100%' : 'auto';
    preg_match_all('/\.image \.photo\{([^}]+)\}/', $compiledCss, $photoRules);
    $photoDeclarations = implode(';', $photoRules[1]);
    $assert(
        str_contains($photoDeclarations, 'height:' . $expectedHeight)
        && ! str_contains($photoDeclarations, 'height:' . $unexpectedHeight),
        $label . ': percentage height is rewritten only when every condition domain is auto-sized'
    );
}

$viewportRoot = (new HtmlTransformer())->transform(
    '<style>html,body,#root{height:100%}.canvas{height:100%;overflow:hidden}.page{position:absolute;inset:0}</style>'
    . '<div class="data-blocks-engine-capture-desktop-document"><div id="root"><main class="canvas"><div class="page"><p>Hero</p></div></main></div></div>'
)->toArray();
$viewportRootMarkup = (string) ($viewportRoot['serialized_blocks'] ?? '');
$viewportRootCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $viewportRoot['assets'] ?? array()));
$assert(
    1 === preg_match('/id="root" class="wp-block-group blocks-engine-editor-anchor-root (be-inline-geometry-[a-f0-9-]+)"/', $viewportRootMarkup, $viewportRootCarrier)
    && str_contains($viewportRootCss, '.' . ($viewportRootCarrier[1] ?? '') . '{height:100vh!important}'),
    'a document-root percentage height gains a definite viewport canvas so absolutely layered pages retain a visible canvas after WordPress inserts content wrappers'
);

$ordinaryAnchor = (new HtmlTransformer())->transform(
    '<style>#panel{height:100%}</style><section><div id="panel"><p>Content</p></div></section>'
)->toArray();
$assert(
    ! str_contains(implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $ordinaryAnchor['assets'] ?? array())), 'height:100vh!important'),
    'nested percentage-height anchors retain their authored containing-block semantics without viewport geometry'
);

$functionalResponsiveMargin = (new HtmlTransformer())->transform(
    '<style>*{margin:0}:is(#main :where(.card),[id^="card__"]){margin-bottom:20px}@media(max-width:600px){:is(#main :where(.card),[id^="card__"]){margin-bottom:90px}}</style>'
    . '<main id="main"><div id="card" class="card">Card</div></main>'
)->toArray();
$assert(! str_contains((string) ($functionalResponsiveMargin['serialized_blocks'] ?? ''), 'margin-bottom:0'), 'functional conditional selectors keep responsive margins under stylesheet ownership');

if ( $failures > 0 ) {
    fwrite(STDERR, "Responsive canvas geometry unit tests: {$failures} failed, {$passes} passed\n");
    exit(1);
}
fwrite(STDOUT, "Responsive canvas geometry unit tests: {$passes} passed\n");
