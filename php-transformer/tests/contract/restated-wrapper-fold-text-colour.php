<?php
declare(strict_types=1);

/**
 * A box whose class paints its text names that colour in block support, so
 * the editor's colour control reaches the text inside it. The site plan finds
 * the colour by the block's class list. Folding a wrapper into the box adds
 * the wrapper's classes to that list, and elsewhere on the page the same
 * merged list can paint another colour: no one colour then describes it.
 * The folded block must still name the colour it renders.
 *
 * A colour a state or media rule changes stays with the stylesheet.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

function rwftc_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-text-colour: {$message}\n");
        exit(1);
    }
}

$css = 'body{margin:0;color:#212121}.light{--ink:#212121}.dark{--ink:#ffffff;position:relative}.layer{position:absolute;inset:0;background:#212121}'
    . '.rel{margin:0}.copy{color:var(--ink)}section>.copy h3{font-size:28px}.links a{color:rgba(255,255,255,.75)}';
/** The site plan's page markup for a dark section whose `.rel.copy` wrapper folds into its `.copy` child. */
$compile = static function (string $css, string $childAttributes = 'class="copy"'): string {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m">'
        . '<section class="light"><h2>Top</h2><div class="rel copy"><h2>Title</h2><p>Body copy here.</p></div></section>'
        . '<section class="dark" data-blocks-engine-node-id="s"><div class="layer"></div><div class="rel copy" data-blocks-engine-node-id="w"><div ' . $childAttributes . ' data-blocks-engine-node-id="c">'
        . '<h3 data-blocks-engine-node-id="p1">Name</h3><div class="links" data-blocks-engine-node-id="p2"><p>Write to <a href="/a">us now</a></p></div>'
        . '</div></div></section></main></body></html>';
    $box = array('box' => array(0, 300, 1440, 200));
    $nodes = array('m' => array('box' => array(0, 0, 1440, 500)), 's' => array('box' => array(0, 260, 1440, 240)), 'w' => $box, 'c' => $box, 'p1' => array(), 'p2' => array());
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    )))->toArray()['source_reports']['wordpress_site_plan'];
    return (string) $plan['pages'][0]['canonical_block_markup'];
};
/** Attributes of the groups carrying `copy`, in document order: the light one, then the dark one. */
$groups = static function (string $markup): array {
    preg_match_all('/<!-- wp:group (\{.*?\}) -->/', $markup, $matches);
    return array_values(array_filter(
        array_map(static fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $matches[1]),
        static fn (array $attrs): bool => in_array('copy', explode(' ', (string) ($attrs['className'] ?? '')), true)
    ));
};

foreach (array('a plain child' => 'class="copy"', 'a child recording script-added classes' => 'class="copy" ' . CaptureEvidence::RUNTIME_STATE_CLASSES . '="copy"') as $case => $attributes) {
    $markup = $compile($css, $attributes);
    $found = $groups($markup);
    rwftc_assert(2 === count($found), "$case: the wrapper should fold: $markup");
    rwftc_assert('base' === ($found[1]['textColor'] ?? null), "$case: the folded block should name the colour its text renders: $markup");
}

foreach (array(
    'a hover colour' => '.copy:hover{color:#0000ff}',
    'a responsive colour' => '@media(max-width:600px){.copy{color:#0000ff}}',
    'a responsive token' => '@media(max-width:600px){.dark{--ink:#0000ff}}',
) as $case => $rule) {
    foreach ($groups($compile($css . $rule)) as $attrs) {
        rwftc_assert(! isset($attrs['textColor']) && ! isset($attrs['style']['color']['text']), "$case should stay in the stylesheet: " . json_encode($attrs));
    }
}

// A wrapper that colours a paragraph only by inheritance hands that colour to
// the paragraph it folds into: the wrapper's group would have named it.
$inherited = static function (string $rule = '', string $child = 'class="lead"'): array {
    $css = 'body{margin:0;color:#212121}h2{color:#212121}.copy{color:#614b54;max-width:59ch}.lead{margin:0}' . $rule;
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main data-blocks-engine-node-id="m"><section class="card" data-blocks-engine-node-id="s">'
        . '<h2 data-blocks-engine-node-id="h">Title</h2><div class="copy" data-blocks-engine-node-id="w"><p ' . $child . ' data-blocks-engine-node-id="c">Body copy here.</p></div></section></main></body></html>';
    $box = array('box' => array(0, 60, 520, 24));
    $nodes = array('m' => array('box' => array(0, 0, 1440, 100)), 's' => array('box' => array(0, 0, 1440, 100)), 'h' => array('box' => array(0, 0, 1440, 40)), 'w' => $box, 'c' => $box);
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    )))->toArray()['source_reports']['wordpress_site_plan'];
    $markup = (string) $plan['pages'][0]['canonical_block_markup'];
    rwftc_assert(1 === preg_match('/<!-- wp:paragraph (\{.*?\}) -->/', $markup, $match) && ! str_contains($markup, '<div class="wp-block-group copy'), "the wrapper should fold into its paragraph: $markup");
    $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    $slug = $attrs['textColor'] ?? '';
    foreach ($plan['theme']['design_system']['palette'] ?? array() as $entry) if ($slug === $entry['slug']) return array(strtolower($entry['color']), $attrs);
    return array($attrs['style']['color']['text'] ?? $slug, $attrs);
};
foreach (array('a classed paragraph' => 'class="lead"', 'a bare paragraph' => '') as $case => $child) {
    [$color, $attrs] = $inherited('', $child);
    rwftc_assert('#614b54' === $color, "$case should name the colour it inherited from its folded wrapper: " . json_encode($attrs));
}
[$color, $attrs] = $inherited('p{color:#0a7d33}');
rwftc_assert('#614b54' !== $color, "the paragraph's own colour should win over its wrapper's: " . json_encode($attrs));
foreach (array(
    'a hover colour on the wrapper' => '.copy:hover{color:#0000ff}',
    'a responsive colour on the wrapper' => '@media(max-width:600px){.copy{color:#0000ff}}',
    'a responsive colour on the paragraph' => '@media(max-width:600px){.lead{color:#0000ff}}',
) as $case => $rule) {
    [$color, $attrs] = $inherited($rule);
    rwftc_assert('' === $color, "$case should stay in the stylesheet: " . json_encode($attrs));
}

// So does a wrapper that only hands its text styles down, folded without
// box evidence: every fold ends with the block naming its colour.
$handedDown = static function (string $rule = ''): array {
    $html = '<!doctype html><html><head><style>body{margin:0;color:#222}.tone{color:#614b54;text-align:center}.lead{font-weight:500}' . $rule . '</style></head><body><main><h1>Steps</h1>'
        . '<section class="band"><div class="tone"><p class="lead">Some words here</p></div><p>More.</p></section></main></body></html>';
    $markup = (string) (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'];
    rwftc_assert(1 === preg_match('/<!-- wp:paragraph (\{[^\n]*?\}) --><p [^>]*>Some words here/', $markup, $match) && ! str_contains($markup, 'wp-block-group tone'), "the text wrapper should fold: $markup");
    return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
};
$attrs = $handedDown();
rwftc_assert(isset($attrs['textColor']) || isset($attrs['style']['color']['text']), 'a folded text wrapper should leave its colour on the paragraph: ' . json_encode($attrs));

echo "restated-wrapper-fold-text-colour: ok\n";
