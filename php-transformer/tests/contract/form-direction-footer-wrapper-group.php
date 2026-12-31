<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Contract scripts are discovered automatically by tests/run.php.
//
// A field wrapper with a `dir` and a form's `<footer>` with logical paddings
// are ordinary containers, so both become core/group. A `dir` that restates
// left-to-right text is dropped, a real direction is rendered by the Group,
// and logical paddings land on the side the writing direction gives them.
$css = '.field{margin:0 0 12px}.actions{border-top:1px solid #123;display:flex;flex-direction:column}';
$readable = static function (string $pageDir, string $fieldDir, string $css, string $outer = '<div>') : array {
    $field = static fn (string $id, string $type): string => '<div class="field" dir="' . $fieldDir . '"><label for="' . $id . '">' . $id . '</label>'
        . '<div class="control"><input id="' . $id . '" name="' . $id . '" type="' . $type . '"></div></div>';
    $html = '<html dir="' . $pageDir . '"><head><style>' . $css . '</style></head><body><main><h1>Contact</h1>' . $outer . '<form id="contact" method="post">'
        . '<div class="area">' . $field('name', 'text') . $field('email', 'email') . '</div>'
        . '<footer class="actions" style="padding-inline:12px 30px;padding-block-end:6px"><button type="submit">Send</button><div class="note"><p>We never share it.</p></div></footer>'
        . '</form></div></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $found = array();
    $find = static function (array $value) use (&$find, &$found): void {
        if ('html_form_fallback' === ($value['diagnostic_code'] ?? null)) $found = $value['readable_blocks'] ?? $found;
        foreach ($value as $child) if (is_array($child)) $find($child);
    };
    $find($result);
    return $found;
};
$holders = static function (array $blocks, string $class) use (&$holders): array {
    $found = array();
    foreach ($blocks as $block) {
        $names = (string) ($block['attrs']['className'] ?? '');
        foreach ($block['attrs']['wrappers'] ?? array() as $wrapper) $names .= ' ' . ($wrapper['attributes']['class'] ?? '');
        if (in_array($class, explode(' ', $names), true)) $found[] = $block;
        array_push($found, ...$holders($block['innerBlocks'] ?? array(), $class));
    }
    return $found;
};
$assert = static function (bool $ok, string $message): void {
    if (! $ok) throw new RuntimeException($message);
};

$cases = array(
    'left-to-right field on a left-to-right page' => array('ltr', 'ltr', $css, '<div>', null, array('12px', '30px')),
    'left-to-right field a stylesheet selects' => array('ltr', 'ltr', $css . '.field[dir=ltr]{color:#123}', '<div>', 'ltr', array('12px', '30px')),
    'right-to-left field on a left-to-right page' => array('ltr', 'rtl', $css, '<div>', 'rtl', array('12px', '30px')),
    'left-to-right field on a right-to-left page' => array('rtl', 'ltr', $css, '<div>', 'ltr', array('30px', '12px')),
    'right-to-left field on a right-to-left page' => array('rtl', 'rtl', $css, '<div>', 'rtl', array('30px', '12px')),
    'left-to-right field where CSS sets right to left' => array('ltr', 'ltr', $css . '.outer{direction:rtl}', '<div class="outer">', 'ltr', array('30px', '12px')),
);
foreach ($cases as $case => [$pageDir, $fieldDir, $styles, $outer, $renderedDir, $inline]) {
    $blocks = $readable($pageDir, $fieldDir, $styles, $outer);
    $fields = $holders($blocks, 'field');
    $assert(2 === count($fields), $case . ': both field wrappers are kept.');
    foreach ($fields as $field) {
        $assert('core/group' === $field['blockName'], $case . ': the field wrapper is ' . $field['blockName']);
        $assert($renderedDir === ($field['attrs']['metadata']['blocksEngineRuntimeAttributes']['dir'] ?? null), $case . ': wrong field direction ' . json_encode($field['attrs']));
    }

    $footers = $holders($blocks, 'actions');
    $assert(1 === count($footers) && 'core/group' === $footers[0]['blockName'], $case . ': the form footer is not one core/group.');
    $assert('footer' === ($footers[0]['attrs']['tagName'] ?? null) && str_starts_with(ltrim($footers[0]['innerContent'][0] ?? ''), '<footer'), $case . ': the form footer lost its tag.');
    $padding = $footers[0]['attrs']['style']['spacing']['padding'] ?? array();
    $assert($inline === array($padding['left'] ?? null, $padding['right'] ?? null) && '6px' === ($padding['bottom'] ?? null), $case . ': wrong footer padding ' . json_encode($padding));
}

echo "Form direction and footer wrapper group contract passed.\n";
