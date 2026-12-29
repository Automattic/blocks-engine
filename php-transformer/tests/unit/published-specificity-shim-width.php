<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// A specificity shim matches nothing and projected selectors repeat it in
// almost every arm, so its published width is paid hundreds of times by every
// route. Publishing uses short names regardless of the theme slug, while
// avoiding names that the page or its scripts already use.
$css = '*{box-sizing:border-box;margin:0;padding:0}a{color:inherit;text-decoration:none}button{padding:0;border:0}'
    . '.btn{display:inline-block;padding:12px 24px;background:#c00;color:#fff;border-radius:4px}.hero{padding:48px}h1{font-size:48px}';
$page = static fn (string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="site.css"></head><body>'
    . '<main><section class="hero"><h1>' . $title . '</h1><p class="x-c0">Hi</p><a class="btn" href="about.html">Go</a></section></main>'
    . '<script>document.createElement("X-T0");</script></body></html>';
$compile = static fn (array $extra): array => (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('site.css' => $css, 'index.html' => $page('Home'), 'about.html' => $page('About')),
) + $extra)->toWordPressSitePlanView()['wordpress_site_plan'];
$stylesheets = static fn (array $plan): string => implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? null) && is_string($asset['content'] ?? null) ? $asset['content'] : '', $plan['assets']));

$plan = $compile(array('class_namespace' => 'apex-atelier'));
$map = $plan[ClassPublisher::MAP_KEY] ?? array();
$shims = array_filter($map, static fn (string $engine): bool => 1 === preg_match('/^be-[tci]-\d+$/D', $engine), ARRAY_FILTER_USE_KEY);
$assert(array() !== $shims, 'Fixture must exercise specificity shims: ' . json_encode($map));
$css = $stylesheets($plan);
foreach ($shims as $engine => $published) {
    $base = 'x-' . str_replace('-', '', substr($engine, 3));
    $expected = in_array($base, array('x-c0', 'x-t0'), true) ? $base . '-2' : $base;
    $assert($expected === $published, 'Shim ' . $engine . ' publishes as ' . $expected . ', got ' . $published);
    $assert(str_contains($css, $published), 'The published shim ' . $published . ' is what stylesheets name.');
    $assert(!str_contains($css, $engine), 'No stylesheet keeps the internal shim ' . $engine . '.');
}
$assert(isset($shims['be-c-0'], $shims['be-t-0']), 'Fixture must exercise both collision cases.');

// Real stylesheets carry tens of thousands of selectors, few of which name a
// fold candidate. The fold proof must read the sheets once and weigh only the
// selectors naming folded classes, unless the fold changes specificity.
$unrelated = '';
for ($i = 0; $i < 5000; ++$i) $unrelated .= '.site-' . $i . ' :is(.a,.b) > p{margin:' . $i . 'px}';
$sheets = array($unrelated . '.be-a{color:red}.be-b{outline:0}');
$eligible = array('be-a' => 0, 'be-b' => 1);

$folds = new ReflectionMethod(ClassPublisher::class, 'folds');
$assert(
    array('be-a' => 'be-a', 'be-b' => 'be-a') === $folds->invoke(null, array('be-a' => array(0, 1), 'be-b' => array(0, 1)), $eligible, $sheets),
    'An equal-carrier pair amid unrelated selectors still folds.'
);

$cascadeIndex = new ReflectionMethod(ClassPublisher::class, 'cascadeIndex');
$index = $cascadeIndex->invoke(null, $sheets, $eligible);
$assert(5002 === count($index['selectors']), 'Every selector is read once: ' . count($index['selectors']));
$assert(array('be-a' => array(5000), 'be-b' => array(5001)) === $index['tokens'], 'Only eligible classes have token postings.');
$proof = new ReflectionMethod(ClassPublisher::class, 'foldPreservesCascade');
$assert($proof->invokeArgs(null, array(&$index, array('be-a' => 'x', 'be-b' => 'x'))), 'A weight-preserving fold is proven.');
$weighed = array_keys($index['weights']);
$assert(array(5000, 5001) === $weighed, 'Only the selectors naming folded classes are weighed: ' . count($weighed));

// A specificity-changing fold still compares against every selector.
$index = $cascadeIndex->invoke(null, array($unrelated . '.be-a.be-b{color:red}'), $eligible);
$assert($proof->invokeArgs(null, array(&$index, array('be-a' => 'x', 'be-b' => 'x'))), 'An uncontested compound can fold.');
$assert(count($index['selectors']) === count($index['weights']), 'A weight-changing fold keeps the full pairwise proof.');

echo "published-specificity-shim-width: ok\n";
