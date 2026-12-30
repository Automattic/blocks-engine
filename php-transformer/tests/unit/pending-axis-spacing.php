<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A logical axis shorthand whose value is a variable cannot be read as sides.
// The reset it overrides must not be carried over it as the block's own zeros.
$convert = static function (string $css): array {
    $html = '<!doctype html><html><head><style>div,section{margin:0;padding:0}' . $css . '</style></head><body><div class="d"><section class="p"><h2>Title</h2><p>Text</p></section><p>After</p></div></body></html>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    if (1 !== preg_match('/<!-- wp:group (\{(?:(?!-->).)*"tagName":"section".*?\}) -->/', (string) $result['serialized_blocks'], $group)) throw new RuntimeException('Section group missing: ' . $result['serialized_blocks']);
    $attrs = json_decode($group[1], true, 512, JSON_THROW_ON_ERROR);
    $spacing = array();
    foreach (array('padding', 'margin') as $box) {
        $spacing[$box] = $attrs['style']['spacing'][$box] ?? array();
        // Zeros a global reset supplies are carried by a shared marker class.
        if (1 === preg_match('/blocks-engine-zero-core-group-' . $box . '(?:-([trbl]+))?(?=\s|$)/', (string) ($attrs['className'] ?? ''), $marker)) {
            foreach (str_split($marker[1] ?? 'trbl') as $side) $spacing[$box][array('t' => 'top', 'r' => 'right', 'b' => 'bottom', 'l' => 'left')[$side]] = '0';
        }
        ksort($spacing[$box]);
    }
    return $spacing;
};
$zero = array('bottom' => '0', 'left' => '0', 'right' => '0', 'top' => '0');
$cases = array(
    'both axes pending' => array('.p{--v:clamp(32px,8vmin,60px);padding-block-end:30px}.d .p{padding-block:var(--v);padding-inline:var(--v)}', array(), $zero),
    'one axis pending' => array('.d .p{padding-block:var(--v)}', array('left' => '0', 'right' => '0'), $zero),
    'pending margin' => array('.d .p{margin-block:var(--v)}', $zero, array('left' => '0', 'right' => '0')),
    'later side wins over the pending axis' => array('.p{padding-block:var(--v)}.d .p{padding-bottom:30px}', array('bottom' => '30px', 'left' => '0', 'right' => '0'), $zero),
    'literal axis is still read' => array('.d .p{padding-block:60px}', array('bottom' => '60px', 'left' => '0', 'right' => '0', 'top' => '60px'), $zero),
);
foreach ($cases as $name => [$css, $padding, $margin]) {
    $actual = $convert($css);
    // Core groups carry no inline margins of their own.
    foreach (array('left', 'right') as $side) unset($margin[$side], $actual['margin'][$side]);
    if ($actual !== array('padding' => $padding, 'margin' => $margin)) throw new RuntimeException($name . ': ' . json_encode($actual));
}
echo "pending axis spacing: passed\n";
