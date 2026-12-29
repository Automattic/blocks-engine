<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// core/tabs hides its unselected panels, so a tab list its source hides until
// a script runs has to show (#10378). One hidden at some width only stays so.
$display = 'blocks-engine-tab-list-shown-display';
$visibility = 'blocks-engine-tab-list-shown-visibility';
$failures = 0;
foreach (array(
    'hidden by a rule' => array('[role=tablist]{display:none}.ready [role=tablist]{display:block}', '', $display),
    'hidden by an important rule' => array('.list{display:none!important}', '', $display),
    'hidden inline' => array('', ' style="display:none"', $display),
    'hidden by visibility' => array('.list{visibility:hidden}', '', $visibility),
    'hidden by the attribute' => array('', ' hidden', ''),
    'hidden by the attribute and its rule' => array('[hidden]{display:none!important}', ' hidden', ''),
    'hidden on phones' => array('@media(max-width:600px){.list{display:none}}', '', ''),
    'shown on wide screens' => array('.list{display:none}@media(min-width:600px){.list{display:flex}}', '', ''),
    'visible' => array('.list{display:flex}', '', ''),
) as $case => [ $css, $attribute, $expected ]) {
    $html = "<!doctype html><html><head><title>T</title><style>{$css}</style></head><body><main><div><div role=\"tablist\" class=\"list\"{$attribute}>"
        . '<button role="tab" aria-controls="a" aria-selected="true">One</button><button role="tab" aria-controls="b">Two</button></div>'
        . '<div role="tabpanel" id="a">First panel</div><div role="tabpanel" id="b" hidden>Second panel</div></div></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    preg_match('/<!-- wp:tab-list (\{.*?\}) -->/', $result['serialized_blocks'], $list);
    $attributes = json_decode($list[1] ?? 'null', true);
    preg_match('/blocks-engine-tab-list-shown-\S+/', (string) ($attributes['className'] ?? ''), $class);
    $styles = implode('', array_column($result['assets'] ?? array(), 'content'));
    if (! is_array($attributes) || $expected !== ($class[0] ?? '') || str_contains($list[1], '"hidden"')
        || ('' !== $expected && ! str_contains($styles, '.' . $expected . '{'))) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$case}: " . ($list[1] ?? 'no tab list') . "\n");
    }
}
if (0 < $failures) {
    exit(1);
}
echo "Tabs hidden tab list passed.\n";
