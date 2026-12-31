<?php
declare(strict_types=1);

/**
 * An option of a captured list no script can open keeps its text, value and
 * state. The boxes that only draw it leave before any rule is matched to them.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) {
        fwrite(STDERR, 'unopened-option-lists: ' . $message . PHP_EOL);
        exit(1);
    }
};

$css = '.mark{display:flex}.mark .flag{width:20px}.row{display:flex;gap:8px}.name{color:#234}.code{position:absolute;top:0}.field{position:relative}.option{padding:4px}';
$compile = static function (int $count, string $head = '', string $css2 = '', bool $boxes = true) use ($css): array {
    $options = '';
    for ( $i = 0; $i < $count; ++$i ) {
        $options .= '<div role="option" id="option-' . $i . '" class="option" data-value="r' . $i . '" aria-selected="' . ( 1 === $i ? 'true' : 'false' ) . '">'
            . ( $boxes
                ? '<div class="row"><div class="mark"><img class="flag" src="/flag-' . $i . '.png" alt=""></div><span class="name">Region ' . $i . '</span><span class="code">+' . ( 100 + $i ) . '</span></div>'
                : 'Region ' . $i . '+' . ( 100 + $i ) ) . '</div>';
    }
    $html = '<!doctype html><html><head><style>' . $css . $css2 . '</style>' . $head . '</head><body><main><form method="post" action="/join"><div class="field"><span class="mark">'
        . '<button type="button" aria-haspopup="listbox" aria-label="Region" data-blocks-engine-capture-listbox-trigger="0">Pick</button>'
        . '<div hidden data-blocks-engine-capture-listbox-panel="0"><div role="listbox">' . $options . '</div></div>'
        . '</span><input type="tel" name="phone" aria-label="Phone"></div><button type="submit">Send</button></form></main></body></html>';
    $compiler = new ArtifactCompiler();
    $result = $compiler->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $work = $compiler->htmlAnalysisCacheMetrics()['source_selector_match_executions'];
    $form = current(array_filter($result['fallbacks'] ?? array(), static fn (array $fallback): bool => 'html_form_fallback' === ( $fallback['diagnostic_code'] ?? null )));
    $trigger = current(array_filter($form['controls'] ?? array(), static fn (array $control): bool => isset($control['options'])));
    return array( 'markup' => (string) $result['serialized_blocks'], 'options' => $trigger['options'] ?? array(), 'result' => $result, 'work' => $work );
};

$plain = $compile(3);
$expected = array(
    array( 'label' => 'Region 0+100', 'value' => 'r0' ),
    array( 'label' => 'Region 1+101', 'value' => 'r1', 'selected' => true ),
    array( 'label' => 'Region 2+102', 'value' => 'r2' ),
);
$assert($expected === $plain['options'], 'the control keeps its options: ' . json_encode($plain['options']));
$assert(3 === substr_count($plain['markup'], 'role="option"') && str_contains($plain['markup'], '>Region 2+102</div>'), 'each option keeps its row and text');
$assert(! str_contains($plain['markup'], 'flag-') && ! str_contains($plain['markup'], 'class="row'), 'the boxes of an option nothing shows are gone');
$assert(array() === array_filter($plain['result']['diagnostics'] ?? array(), static fn (array $finding): bool => str_contains((string) ( $finding['code'] ?? '' ), 'content_not_in_source')), 'the joined text is not reported as invented');

// Something may open the list, so its options stay as drawn.
$opened = array(
    'the recorded list script' => array( '<script data-blocks-engine-capture-listbox-runtime="true">(function(){document.querySelector("[data-blocks-engine-capture-listbox-panel]").hidden=false;})();</script>', '' ),
    'a source script' => array( '<script>document.querySelector("form").addEventListener("click",function(){});</script>', '' ),
    'an author display' => array( '', '.mark div{display:block}' ),
    'an author display on hover' => array( '', '.mark:hover>div{display:block}' ),
);
foreach ( $opened as $name => [$head, $css2] ) {
    $kept = $compile(3, $head, $css2);
    $assert(str_contains($kept['markup'], 'flag-2.png') && $expected === $kept['options'], $name . ' keeps the boxes of each option');
}

// The work follows the options, not the boxes in them.
$drawn = $compile(60)['work'];
$written = $compile(60, '', '', false)['work'];
$assert($written > 0 && $drawn <= $written + 10, "60 options with boxes take {$drawn} rule matches, without them {$written}");

echo "unopened-option-lists: ok, {$drawn} rule matches with boxes, {$written} without" . PHP_EOL;
