<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// Follow-up to #4421 and #4671. Device-document routes share a header and
// footer hoisted out of `#masterPage`, and most of them are landing routes
// (`#masterPage.landingPage`). A copy of a rule that reaches the detached part
// re-anchors `#masterPage.landingPage` onto the template part wrapper
// (`:where(:has(> #SITE_FOOTER))`). That arm cannot test the route state, so
// it must stay on the landing routes that load the rule's stylesheet, or it
// hides the chrome on every route:
// - `state.css`, loaded everywhere, hides the footer and supplies inherited
//   wrapper text styles on landing routes only;
// - `local-state.css` supplies inherited text styles only on the landing
//   route that loads it, not on the other landing route or the index;
// - a non-landing route's own `#masterPage.landingPage #SITE_HEADER` never
//   matched in the source, so it hides the header nowhere.
$device = static fn(string $state, string $path): string => implode('', array_map(
    static function (string $device) use ($state, $path): string {
        $suffix = 'mobile' === $device ? '--data-blocks-engine-capture-mobile' : '';
        return '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope="" data-blocks-engine-capture-device-document="' . $device . '"><div id="SITE_CONTAINER' . $suffix . '"><div id="masterPage' . $suffix . '" class="mesh-layout ' . $state . '"><header id="SITE_HEADER' . $suffix . '"><nav><a href="/index.html">Home</a><a href="/landing.html">Landing</a></nav></header><main><h1>' . $path . '</h1><p>Page content</p></main><footer id="SITE_FOOTER' . $suffix . '"><p>Footer</p></footer></div></div></div>';
    },
    array('desktop', 'mobile')
));
$files = array(
    'capture.css' => ':where([data-blocks-engine-capture-device-document="desktop"]) :is(#masterPage,#masterPage--data-blocks-engine-capture-mobile).landingPage :is(#SITE_HEADER,#SITE_HEADER--data-blocks-engine-capture-mobile){display:none}',
    'state.css' => '#masterPage.landingPage #SITE_FOOTER{display:none}#masterPage.landingPage{line-height:37px}',
    'local-state.css' => '#masterPage.landingPage{line-height:41px}',
    'member.html' => '<!doctype html><html><head><link rel="stylesheet" href="/state.css"><style>#masterPage.landingPage #SITE_HEADER{display:none}#masterPage.landingPage #SITE_FOOTER{display:none}</style></head><body><div id="SITE_CONTAINER"><div id="masterPage" class="mesh-layout"><header id="SITE_HEADER"><nav><a href="/index.html">Home</a><a href="/landing.html">Landing</a></nav></header><main><h1>member.html</h1><p>Member content</p></main><footer id="SITE_FOOTER"><p>Footer</p></footer></div></div></body></html>',
);
$landing = array('landing.html' => true, 'landing-2.html' => true);
foreach (array('index.html' => '', 'landing.html' => 'landingPage', 'landing-2.html' => 'landingPage') as $path => $state) {
    $local = 'landing-2.html' === $path ? '' : '<link rel="stylesheet" href="/local-state.css">';
    $files[$path] = '<!doctype html><html><head><link rel="stylesheet" href="/capture.css"><link rel="stylesheet" href="/state.css">' . $local . '</head><body>' . $device($state, $path) . '</body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$routeClasses = array();
foreach ($plan['pages'] as $page) {
    foreach (explode(' ', (string) ($page['document_metadata']['root_attributes']['class'] ?? '')) as $class) {
        if (str_starts_with($class, 'be-r-')) $routeClasses[$page['source_path']] = $class;
    }
}
if (4 !== count($routeClasses)) throw new RuntimeException('Every route needs a stamped route class.');

$reanchored = 0;
$inheritedTargets = array();
$landingClasses = array_intersect_key($routeClasses, $landing);
foreach ($plan['assets'] as $asset) {
    if ('css' !== ($asset['kind'] ?? null) || 1 !== preg_match('/:has\(> (?::is\()?#SITE_/', (string) $asset['content'])) continue;
    preg_match_all('/([^{}]+)\\{([^{}]*(?:display:\\s*none|line-height:\\s*(?:37|41)px)[^{}]*)\\}/', (string) $asset['content'], $rules, PREG_SET_ORDER);
    foreach ($rules as $rule) {
        foreach (CssStylesheetTransformer::splitSelectorList($rule[1]) ?? array() as $arm) {
            if (1 !== preg_match('/:has\(> (?::is\()?#SITE_/', $arm)) continue;
            // The wrapper arm matches only on routes every route gate in the
            // selector admits.
            $routes = $routeClasses;
            preg_match_all('/:root:is\(([^()]*)\)/', $arm, $gates);
            foreach ($gates[1] as $gate) $routes = array_intersect($routes, explode(',', str_replace('.', '', $gate)));
            if (array() === $gates[1] || array() !== array_diff_key($routes, $landing)) throw new RuntimeException('Re-anchored route-state arm reaches a non-landing route (' . implode(', ', array_keys(array_diff_key($routes, $landing))) . '): ' . $arm);
            if (array() === $routes) continue;
            if (str_contains($rule[2], 'line-height:')) {
                $height = str_contains($rule[2], '41px') ? 41 : 37;
                $target = $asset['stylesheet_target'] ?? 'both';
                $inheritedTargets[$height][$target] = ($inheritedTargets[$height][$target] ?? array()) + $routes;
                continue;
            }
            if (preg_match('/#SITE_HEADER\)*$/', $arm)) throw new RuntimeException('A non-landing route\'s own route-state rule must not hide the shared header: ' . $arm);
            if ($routes !== $landingClasses) throw new RuntimeException('Re-anchored footer rule must reach every landing route: ' . $arm);
            ++$reanchored;
        }
    }
}
if (0 === $reanchored) throw new RuntimeException('The fixture must exercise the re-anchored shared chrome copy.');
foreach (array('frontend', 'editor') as $target) {
    foreach (array(37 => $landingClasses, 41 => array('landing.html' => $routeClasses['landing.html'])) as $height => $expectedRoutes) {
        $routes = ($inheritedTargets[$height][$target] ?? array()) + ($inheritedTargets[$height]['both'] ?? array());
        if (array_diff_key($expectedRoutes, $routes) || array_diff_key($routes, $expectedRoutes)) throw new RuntimeException('Inherited ' . $height . 'px line-height must reach exactly the landing routes loading its stylesheet in ' . $target . '.');
    }
}
fwrite(STDOUT, "route-state ancestor reanchor contract passed\n");
