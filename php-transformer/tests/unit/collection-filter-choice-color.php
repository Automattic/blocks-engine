<?php
declare(strict_types=1);

// A captured filter button owns one text colour per state as an editable value,
// and the author's interaction-state colours still paint over it.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedCollectionProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$compile = static function (string $css, bool $pressed = true, string $buttonStyle = ''): array {
    $files = (static fn (): array => require __DIR__ . '/../fixtures/collection-component.php')();
    $members = array();
    foreach (array('a', 'b') as $key) $members[] = array('key' => $key, 'html' => '<article><h3>Item ' . $key . '</h3></article>');
    $state = static fn (string $id, array $keys): array => array('id' => 'control-' . $id, 'members' => $keys, 'trigger' => array('action' => 'click', 'selector' => '#' . $id));
    $report = json_decode($files[2]['content'], true);
    $report['pages'][0]['components'] = array(array('selector' => '#items', 'kind' => 'collection', 'status' => 'captured', 'initial' => 'initial', 'states' => array(), 'collection' => array(
        'coverage' => 'complete', 'controls' => array('#all', '#one'), 'members' => $members,
        'states' => array(array('id' => 'initial', 'members' => array('a', 'b')), $state('all', array('a', 'b')), $state('one', array('a'))),
    )));
    $files[2]['content'] = json_encode($report, JSON_THROW_ON_ERROR);
    $style = '' === $buttonStyle ? '' : ' style="' . $buttonStyle . '"';
    $files[0]['content'] = '<html><head><style>' . $css . '</style></head><body><main><section><div class="filters"><button type="button" id="all"' . $style . ' aria-pressed="' . ($pressed ? 'true' : 'false') . '">All</button><button type="button" id="one"' . $style . ' aria-pressed="false">One</button></div><div id="items">' . $members[0]['html'] . $members[1]['html'] . '</div></section></main></body></html>';
    $projected = (new CapturedCollectionProjector())->project($files);
    if (1 !== $projected['projected_count']) throw new RuntimeException('the collection materializes');
    $result = (new HtmlTransformer())->transform($projected['files'][0]['content'])->toArray();
    $choices = array();
    $walk = static function (array $blocks) use (&$walk, &$choices): void {
        foreach ($blocks as $block) {
            if (str_ends_with((string) ($block['blockName'] ?? ''), '/collection-filter-choice')) $choices[] = $block;
            $walk($block['innerBlocks'] ?? array());
        }
    };
    $walk($result['blocks']);
    $definitions = array_column($result['source_reports']['generated_blocks'], null, 'name');
    return array(
        'validity' => $result['source_reports']['wp_block_validity']['status'] ?? '',
        'markup' => $result['serialized_blocks'],
        'source' => $files[0]['content'],
        'css' => implode("\n", array_column($result['assets'], 'content')) . $definitions['collection-filter']['assets']['style.css'],
        'choices' => $choices,
        'editor' => $definitions['collection-filter-choice']['assets']['index.js'],
        'view' => $definitions['collection-filter']['view_js'],
    );
};

$author = '.filters button{color:#614b54;background:#fff}'
    . '.filters button:hover{color:#742b47;background:#f0c7d2}'
    . '.filters button:focus-visible{color:#0a5c36}'
    . '@media (max-width:600px){.filters button{color:#101112}}'
    . '.filters [aria-pressed="true"]{color:#fcf7ef;background:#742b47}';
// The selected colour outranks the hover colour in this sheet, so hovering the selected button keeps it.
$selectedWins = '.filters button{color:#614b54}.filters button:hover{color:#742b47}.filters button[aria-pressed="true"]{color:#fcf7ef}';
$functional = '.filters button{color:#614b54}.filters button:is(:hover,:focus-visible){color:#742b47}.filters [aria-pressed="true"]{color:#fcf7ef}';
// The control shows a token's colour, and the colour of the widest layout.
$token = ':root{--ink:#614b54}.filters button{color:#999}@media (min-width:900px){.filters button{color:var(--ink)}}.filters button:hover{color:#742b47}.filters [aria-pressed="true"]{color:#fcf7ef}';
$nested = '.filters button{color:#614b54;&:hover{color:#742b47}@media (max-width:600px){color:#101112}}.filters [aria-pressed="true"]{color:#fcf7ef}';
// One rule restates the selected colour for hover, so an edited selected colour holds on hover too.
$restated = '.filters button{color:#614b54}.filters button:hover{color:#742b47}.filters [aria-pressed="true"],.filters [aria-pressed="true"]:hover{color:#fcf7ef}';
$compiled = array('restated' => $compile($restated), 'nested' => $compile($nested), 'token' => $compile($token), 'author' => $compile($author), 'selectedWins' => $compile($selectedWins), 'functional' => $compile($functional), 'unselected' => $compile($author, false));
if (in_array('--browser', $argv, true)) {
    echo json_encode($compiled, JSON_THROW_ON_ERROR);
    return;
}

$owned = static fn (string $color): string => 'var(--blocks-engine-state-color, var(--blocks-engine-resting-color, ' . $color . '))';
$colors = static fn (array $choice): array => array($choice['attrs']['active']['style']['color'] ?? null, $choice['attrs']['inactive']['style']['color'] ?? null);
$failed = 0;
$check = static function (mixed $actual, mixed $expected, string $message) use (&$failed): void {
    if ($actual === $expected) return;
    ++$failed;
    fwrite(STDERR, "FAIL: $message: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
};
foreach ($compiled as $name => $case) {
    $check(count($case['choices']), 2, "$name has two choices");
    $check($case['validity'], 'pass', "$name stays valid");
    foreach ($case['choices'] as $choice) $check($colors($choice), array($owned('#fcf7ef'), $owned('#614b54')), "$name owns its selected and resting colour");
}
$check(str_contains($compiled['author']['choices'][0]['innerHTML'], 'style="color:' . $owned('#fcf7ef') . '"'), true, 'the selected button is painted by its own colour');
$check(str_contains($compiled['author']['choices'][1]['innerHTML'], 'style="color:' . $owned('#614b54') . '"'), true, 'a resting button is painted by its own colour');
// No single value to own: the design stays with the author's rules.
foreach (array('no colour' => '.filters button{background:#fff}', 'inherited' => '.filters button{color:inherit}', 'hover inherits' => '.filters button{color:#614b54}.filters button:hover{color:inherit}', 'important' => '.filters button{color:#614b54!important}') as $name => $css) {
    $check($colors($compile($css)['choices'][1]), array(null, null), "$name leaves the colour to the author's rule");
}
// An inline source colour already outranks its hover rule, so it stays a plain inline colour.
$check($colors($compile($author, true, 'color:#123456')['choices'][1]), array('#123456', '#123456'), 'an inline source colour is kept as written');
if ($failed) exit(1);
echo "PASS: a filter choice owns an editable colour per state\n";
