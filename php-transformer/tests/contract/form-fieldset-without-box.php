<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Contract scripts are discovered automatically by tests/run.php.
//
// A form builder wraps all fields in a fieldset and takes its border, margin
// and padding away. It names no group and has no box, and a Group is a div, so
// the readable form holds the fields' own layout instead. A fieldset with a
// legend, a name or a box of its own, at any time, keeps its group.
$compile = static function (string $css, string $attributes = '', string $legend = '', string $fields = '<div><label for="day">Day</label><input id="day" name="day" type="date"></div>'): array {
    $html = '<html><head><style>fieldset{vertical-align:baseline;background:0 0;border:0;margin:0;padding:0}.set{border-width:medium;border-style:none;border-color:currentcolor;border-image:none}'
        . '.rows{display:flex;flex-direction:column;gap:24px}' . $css . '</style></head><body>'
        . '<form id="order" method="post"><fieldset class="set"' . $attributes . '>' . $legend . '<div class="rows">' . $fields
        . '<div><label for="mail">Email</label><input id="mail" name="email" type="email"></div><div><button type="submit">Send</button></div></div></fieldset></form><script>if (innerWidth < 500) document.body.classList.add("phone");</script></body></html>';
    $readable = array();
    $find = static function (array $value) use (&$find, &$readable): void {
        if ('html_form_fallback' === ($value['diagnostic_code'] ?? null)) $readable = $value['readable_blocks'] ?? array();
        foreach ($value as $child) if (is_array($child)) $find($child);
    };
    $find((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray());
    return $readable;
};
$failures = 0;
$assert = static function (bool $ok, string $message) use (&$failures): void {
    if ($ok) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n");
};
$holds = static fn (array $blocks, string $class): bool => 1 === preg_match('/"className":"(?:[^"]* )?' . $class . '[ "]/', (string) json_encode($blocks));

$plain = $compile('');
$assert(array() !== $plain && ! $holds($plain, 'set') && $holds($plain, 'rows'), 'a fieldset without a box adds no group');
$assert(1 === count($plain[0]['innerBlocks'] ?? array()) && $holds(array(array('attrs' => $plain[0]['innerBlocks'][0]['attrs'])), 'rows'), 'the form holds the layout of the fields itself');
$assert(! $holds($compile('.set:focus{outline:none}'), 'set'), 'a rule that only takes the focus ring away keeps no group');
foreach (array(
    'a painted fieldset' => array('.set{background:#eee}'),
    'a padded fieldset' => array('.set{padding:4px}'),
    'a fieldset with a border on hover' => array('.set:hover{border:1px solid red}'),
    'a fieldset that sets text' => array('.set{color:red}'),
    'a fieldset laying out its content' => array('.set{display:grid}'),
    'a fieldset a rule reads for its content' => array('.set .rows{row-gap:4px}'),
    'a fieldset boxed by a class the page root has on one device' => array('.phone .set{padding:4px}'),
    'a fieldset every rule of its tag pads' => array('fieldset{padding:4px}'),
    'a fieldset with a name of its own' => array('', ' name="order"'),
    'a named fieldset' => array('', ' aria-label="Order"'),
    'a fieldset with an id' => array('', ' id="set"'),
    'a fieldset with a legend' => array('', '', '<legend>Order</legend>'),
) as $name => $arguments) {
    $assert($holds($compile(...$arguments), 'set'), $name . ' keeps its group');
}

if (0 !== $failures) exit(1);
echo "form-fieldset-without-box: ok\n";
