<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A section whose only child states nothing but padding takes that padding:
// the section keeps its element and paint, the author's rules reach it
// through the child's classes.
$compile = static function (string $css, string $gutter = '<div class="gutter">', string $after = '', ?array $gutterBox = array(0, 100, 1440, 300), array $sectionBox = array(0, 100, 1440, 300), ?array $phoneBox = null): string {
    $source = '<!doctype html><html><head><style>*{box-sizing:border-box}' . $css . '</style></head><body><main><h1>Guide</h1><section class="tint" data-blocks-engine-node-id="s">' . str_replace('<div ', '<div data-blocks-engine-node-id="g" ', $gutter)
        . '<div class="columns"><h2>What it is</h2><p>One paragraph.</p></div></div>' . $after . '</section><section class="next"><h2>Next</h2><p>Two.</p></section></main></body></html>';

    $files = array(array('path' => 'index.html', 'kind' => 'html', 'content' => $source));
    if (null !== $gutterBox) $files[] = box_tree_fixture_sidecar('index.html', $source, array('s' => array('box' => $sectionBox), 'g' => array('box' => $gutterBox) + (null === $phoneBox ? array() : array('viewports' => array('mobile' => array('box' => $phoneBox))))));

    return (string) (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['serialized_blocks'];
};
$folds = static fn (string $markup): bool => 1 === preg_match('/<section class="(?=[^"]*\btint\b)(?=[^"]*\bgutter\b)[^"]*"/', $markup);
$failures = array();
$check = static function (string $name, bool $ok) use (&$failures): void {
    if (! $ok) $failures[] = $name;
};

$columns = '.columns{display:grid;grid-template-columns:1fr 1fr;max-width:1368px;margin:0 auto}';
$gutter = '.gutter{padding-left:60px;padding-right:60px}@media(max-width:767px){.gutter{padding-left:20px;padding-right:20px}}';
$check('a painted section takes its gutter\'s padding', $folds($compile($columns . $gutter . '.tint{background-color:#f5f5f5}')));
$check('an unpainted section takes it too', $folds($compile($columns . $gutter . '.tint{color:#111}')));

foreach (array(
    'a section with its own padding' => '.tint{padding:40px 5px}',
    'a section that lays its child out' => '.tint{display:flex}',
    'a section that sizes a background image' => '.tint{background-image:url(a.png);background-size:cover;padding:0 1px}',
) as $name => $css) {
    $check($name . ' keeps its group', ! $folds($compile($columns . $gutter . $css)));
}
$check('a section with its own height keeps its group', ! $folds($compile($columns . $gutter . '.tint{height:400px}', sectionBox: array(0, 100, 1440, 400))));
$check('a gutter with a cap keeps its group', ! $folds($compile($columns . $gutter . '.gutter{max-width:900px}', gutterBox: array(0, 100, 900, 300))));
$check('a gutter capped at one width keeps its group', ! $folds($compile($columns . $gutter . '@media(max-width:600px){.gutter{max-width:300px}}', phoneBox: array(0, 100, 300, 300))));
// On the section's own box, these render the same on the section.
foreach (array(
    'a gutter that paints' => '.gutter{background-color:#fff}',
    'a gutter reached through the section' => '.tint > .gutter{padding-top:10px}',
    'a gutter with generated content' => '.gutter::before{content:"";display:table}',
) as $name => $css) {
    $check($name . ' becomes the section', $folds($compile($columns . $gutter . $css)));
}
$check('a gutter with a sibling keeps its group', ! $folds($compile($columns . $gutter, '<div class="gutter">', '<p>Beside.</p>')));
$check('without captured boxes the gutter keeps its group', ! $folds($compile($columns . $gutter, gutterBox: null)));
$check('a gutter captured on another box keeps its group', ! $folds($compile($columns . $gutter, gutterBox: array(0, 100, 1200, 300))));
$check('a gutter with an id keeps its group', ! $folds($compile($columns . $gutter, '<div class="gutter" id="about">')));

if (array() !== $failures) {
    throw new RuntimeException("Padding-only child fold:\n- " . implode("\n- ", $failures));
}
echo "Padding-only child fold passed.\n";
