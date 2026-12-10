<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\StylesheetScopes;

$sheet = static fn (string $name, string $css, string $source = 'engine-support'): array => array(
    'kind' => 'css',
    'source' => $source,
    'target_path' => 'assets/css/' . $name . '.css',
    'content' => $css,
    'scopes' => array(array('kind' => 'global')),
    'stylesheet_placement' => 'after-author',
);
$assets = array(
    $sheet('engine-support-first', '.panel{color:red}'),
    $sheet('author', 'main{color:green}', 'author'),
    $sheet('engine-support-last', '.panel:has(.signal){color:blue}'),
);
$shared = '<nav>';
for ($i = 0; $i < 24; ++$i) {
    $shared .= '<div class="panel" data-slot="' . $i . '">' . str_repeat('<span></span>', 8) . '<span class="signal"></span></div>';
}
$shared .= '</nav>';

$run = static function (int $routes, array $assets) use ($shared): array {
    $documents = array();
    for ($i = 0; $i < $routes; ++$i) {
        // Distinct route-local panels require their own checks, and move the
        // shared panels to different document ordinals.
        $documents['page-' . $i . '.html'] = array('canonical_block_markup' => '<main>' . str_repeat('<p></p>', $i % 3) . '<div class="panel"><span class="signal" data-route="' . $i . '"></span></div></main>');
    }
    $checks = 0;
    $result = StylesheetScopes::foldSupport($assets, $documents, array_keys($documents), $shared, static function (int $count) use (&$checks): void {
        $checks = $count;
    });
    return array($result, $checks);
};

[$small, $smallChecks] = $run(4, $assets);
[$large, $largeChecks] = $run(32, $assets);
if ($small !== $large || hash('sha256', serialize($large)) !== 'd68e641f86036f2e77028fa7fcd771421025373a9ff47138747e36c38f54edaa') {
    throw new RuntimeException('The support fold must keep its trunk output: ' . hash('sha256', serialize($large)));
}
// 24 shared panels with nine candidates each, plus one route-local candidate
// per route. The extra routes must not revisit the shared descendant sets.
if (220 !== $smallChecks || 248 !== $largeChecks) {
    throw new RuntimeException("Expected one shared scan plus linear route work; got $smallChecks and $largeChecks relative checks.");
}
// A shared-chrome target is still a cascade barrier, even at different
// ordinals on different routes. A false negative would fold across it.
$assets[1]['content'] = '.panel[data-slot="23"]{color:green}';
[$blocked] = $run(32, $assets);
if ($assets !== $blocked) {
    throw new RuntimeException('The fold crossed an author rule styling the same shared panel.');
}
// A dynamic block makes its class selector opaque to the static index.
// That opacity does not block moving a rule whose own footprint is empty.
$dynamic = array('index.html' => array('canonical_block_markup' => '<!-- wp:navigation {"className":"dynamic-menu"} /--><main>Content</main>'));
$assets = array(
    $sheet('engine-support-first', 'main{color:red}'),
    $sheet('shared-chrome', '.dynamic-menu{color:green}'),
    $sheet('engine-support-last', '.absent{color:blue}'),
);
$folded = StylesheetScopes::foldSupport($assets, $dynamic, array_keys($dynamic));
if (2 !== count($folded) || 'main{color:red}.absent{color:blue}' !== $folded[0]['content'] || $assets[1] !== $folded[1]) {
    throw new RuntimeException('An empty footprint should not split support around opaque shared chrome.');
}
$assets[2]['content'] = 'main{color:blue}';
if ($assets !== StylesheetScopes::foldSupport($assets, $dynamic, array_keys($dynamic))) {
    throw new RuntimeException('A nonempty footprint still cannot cross opaque shared chrome.');
}
// Identical parser inputs share a batch. A blocked first owner prevents the
// fold from preparing even a distinct second document. An opposite bucket,
// a different layer order and an instance row are not footprint candidates.
$assets = array(
    array_replace($sheet('opposite', 'main{color:green}', 'author'), array('stylesheet_placement' => 'before-author')),
    $sheet('layer', '@layer other; main{color:green}', 'author'),
    array_replace($sheet('instance', 'main{color:green}', 'author'), array('stylesheet_instances' => array('instance'))),
    $sheet('engine-support-first', 'main{color:red}'),
    $sheet('author', 'main{display:block}', 'author'),
    $sheet('engine-support-last', 'main{color:blue}'),
);
$documents = array_fill_keys(array('first.html', 'duplicate.html'), array('canonical_block_markup' => '<main>Text</main>'));
$observe = static function (array $counts) use (&$work): void { $work = $counts; };
StylesheetScopes::foldSupport($assets, $documents, array_keys($documents), observeFootprints: $observe);
if (array('parses' => 1, 'structures' => 1, 'computed' => 3, 'requested' => 4, 'packed_bytes' => 60) !== $work) {
    throw new RuntimeException('Expected one compact batch without impossible pairs: ' . json_encode($work));
}
$assets[4]['content'] = 'main{color:green}';
$documents['unused.html'] = array('canonical_block_markup' => '<main><p>Other</p></main>');
if ($assets !== StylesheetScopes::foldSupport($assets, $documents, array_keys($documents), observeFootprints: $observe)
    || 1 !== $work['parses'] || 2 !== $work['requested']) {
    throw new RuntimeException('An overlap on the first owner should stop the fold: ' . json_encode($work));
}

// Matching and storage can be reused after parsing nonidentical source
// bytes, but only if selector-visible inputs, including metadata, agree.
$assets[4]['content'] = 'main{display:block}';
$documents = array(
    'a.html' => array('canonical_block_markup' => '<main>A</main>'),
    'b.html' => array('canonical_block_markup' => '<main>B</main>'),
    'c.html' => array('canonical_block_markup' => '<main>B</main>', 'document_metadata' => array('body_attributes' => array('class' => 'different'))),
);
StylesheetScopes::foldSupport($assets, $documents, array_keys($documents), observeFootprints: $observe);
if (3 !== $work['parses'] || 2 !== $work['structures'] || 6 !== $work['computed'] || 120 !== $work['packed_bytes']) {
    throw new RuntimeException('Expected structurally equivalent routes to reuse packed footprints: ' . json_encode($work));
}

// Property families past the first 32 bits still compare exactly. A wildcard
// overlaps any family on the same target, but not a different pseudo-element.
$properties = '';
for ($i = 0; $i < 40; ++$i) $properties .= '--property-' . $i . ':red;';
$documents = array('a.html' => array('canonical_block_markup' => '<main>A</main>'));
foreach (array(
    array('main::before{--property-39:blue}', false),
    array('main::before{--other:blue}', true),
    array('main::before{all:unset}', false),
    array('main::after{all:unset}', true),
) as [$barrier, $canFold]) {
    $assets = array(
        $sheet('engine-support-first', 'main{color:red}'),
        $sheet('author', $barrier, 'author'),
        $sheet('engine-support-last', 'main::before{' . $properties . '}'),
    );
    $result = StylesheetScopes::foldSupport($assets, $documents, array_keys($documents));
    if ($canFold ? 2 !== count($result) : $result !== $assets) {
        throw new RuntimeException('Packed footprint changed cascade ordering across ' . $barrier);
    }
}

echo "Support fold shared chrome passed\n";
